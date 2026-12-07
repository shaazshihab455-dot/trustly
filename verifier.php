<?php
/**
 * Verification orchestrator: combines Python URL/live-search preprocessing,
 * Gemini Search Grounding (when API key is set), Python verification fallback,
 * and MySQL `checks` persistence.
 */

if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Direct access not permitted.');
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gemini.php';

/**
 * Invoke verify.py via proc_open using stdin/stdout JSON.
 */
function run_python_verifier(string $input, string $inputType, string $mode = 'full'): array
{
    $scriptPath = __DIR__ . DIRECTORY_SEPARATOR . 'verify.py';
    if (!is_file($scriptPath)) {
        return ['ok' => false, 'error' => 'Verification script verify.py not found.'];
    }

    $pythonBin = is_file(PYTHON_EXECUTABLE) ? PYTHON_EXECUTABLE : 'python3';
    $cmd = escapeshellarg($pythonBin) . ' ' . escapeshellarg($scriptPath);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $env = [
        'PYTHONIOENCODING' => 'utf-8',
        'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
        'PATH' => getenv('PATH') ?: '',
    ];

    $process = proc_open($cmd, $descriptors, $pipes, __DIR__, $env);
    if (!is_resource($process)) {
        return ['ok' => false, 'error' => 'Failed to start Python verification process.'];
    }

    $payload = json_encode([
        'input' => $input,
        'input_type' => $inputType,
        'mode' => $mode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    fwrite($pipes[0], (string)$payload);
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    if (!is_string($stdout) || trim($stdout) === '') {
        return [
            'ok' => false,
            'error' => 'Python verifier returned empty output' . ($stderr ? ': ' . trim($stderr) : '.'),
        ];
    }

    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'error' => 'Invalid JSON returned by Python verifier (exit ' . $exitCode . ').',
        ];
    }

    return $decoded;
}

/**
 * Execute full verification workflow and save valid evaluations to `checks`.
 */
function perform_verification(string $rawInput, string $requestedType = 'auto'): array
{
    $trimmed = trim($rawInput);
    if ($trimmed === '') {
        return [
            'ok' => true,
            'in_scope' => false,
            'message' => OUT_OF_SCOPE_MESSAGE,
        ];
    }

    $hasGeminiKey = defined('GEMINI_API_KEY') && trim((string)GEMINI_API_KEY) !== '';
    $pythonMode = $hasGeminiKey ? 'prepare' : 'full';

    $pyResult = run_python_verifier($trimmed, $requestedType, $pythonMode);
    if (empty($pyResult['ok'])) {
        return [
            'ok' => false,
            'error' => $pyResult['error'] ?? 'Verification engine error.',
        ];
    }

    // Immediate out-of-scope rejection (do NOT persist to checks table)
    if (isset($pyResult['in_scope']) && $pyResult['in_scope'] === false) {
        return [
            'ok' => true,
            'in_scope' => false,
            'message' => (string)($pyResult['message'] ?? OUT_OF_SCOPE_MESSAGE),
        ];
    }

    $finalResult = null;
    $geminiNotice = '';

    if ($hasGeminiKey) {
        $geminiResp = verify_with_gemini(
            $trimmed,
            (string)($pyResult['input_type'] ?? 'claim'),
            $pyResult
        );

        if (!empty($geminiResp['ok']) && is_array($geminiResp['result'] ?? null)) {
            $finalResult = $geminiResp['result'];
            // Check if Gemini flagged it as out-of-scope
            if (isset($finalResult['in_scope']) && $finalResult['in_scope'] === false) {
                return [
                    'ok' => true,
                    'in_scope' => false,
                    'message' => OUT_OF_SCOPE_MESSAGE,
                ];
            }
        } else {
            // Graceful fallback to Python live-search verifier if Gemini fails
            $geminiNotice = 'Gemini API unavailable (' . ($geminiResp['error'] ?? 'unknown error') . '); used Python Live Search Verifier instead.';
            $fallback = run_python_verifier($trimmed, $requestedType, 'full');
            if (!empty($fallback['ok'])) {
                $finalResult = $fallback;
            }
        }
    } else {
        $finalResult = $pyResult;
    }

    if (!is_array($finalResult)) {
        return ['ok' => false, 'error' => 'Verification could not be completed.'];
    }

    if ($geminiNotice !== '') {
        $finalResult['notice'] = $geminiNotice;
    }

    // Save valid verification to MySQL `checks` table
    $savedId = null;
    $dbWarning = '';
    try {
        $pdo = get_db_connection();
        $savedId = save_check(
            $pdo,
            (string)($finalResult['input_type'] ?? 'claim'),
            $trimmed,
            (int)($finalResult['accuracy_percent'] ?? 50),
            [
                'verdict' => (string)($finalResult['verdict'] ?? ''),
                'explanation' => (string)($finalResult['explanation'] ?? ''),
                'logic_checks' => $finalResult['logic_checks'] ?? [],
                'fact_check_suggestions' => $finalResult['fact_check_suggestions'] ?? [],
                'credible_sources' => $finalResult['credible_sources'] ?? [],
                'engine' => (string)($finalResult['engine'] ?? ''),
                'extracted_title' => (string)($finalResult['extracted_title'] ?? ''),
            ]
        );
    } catch (Throwable $e) {
        $dbWarning = 'Verified successfully, but could not save to database: ' . $e->getMessage();
    }

    $finalResult['id'] = $savedId;
    if ($dbWarning !== '') {
        $finalResult['db_warning'] = $dbWarning;
    }

    return [
        'ok' => true,
        'in_scope' => true,
        'result' => $finalResult,
    ];
}
