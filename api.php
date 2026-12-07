<?php
/**
 * JSON API endpoint for AJAX verification, history refresh, and Gemini API key configuration.
 */

define('APP_INIT', true);
session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/verifier.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (($_GET['action'] ?? '') === 'history') {
        try {
            $pdo = get_db_connection();
            $checks = get_recent_checks($pdo, 15);
            echo json_encode(['ok' => true, 'checks' => $checks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$data = json_decode((string)$rawBody, true);
if (!is_array($data)) {
    $data = $_POST;
}

$csrfSession = $_SESSION['csrf_token'] ?? '';
$csrfRequest = (string)($data['csrf_token'] ?? '');
if ($csrfSession === '' || !hash_equals($csrfSession, $csrfRequest)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid session token. Please refresh the page.']);
    exit;
}

$action = (string)($data['action'] ?? 'verify');

if ($action === 'save_key') {
    $newKey = trim((string)($data['gemini_api_key'] ?? ''));
    $localPath = __DIR__ . DIRECTORY_SEPARATOR . 'config.local.php';

    if ($newKey === '') {
        if (is_file($localPath)) {
            @unlink($localPath);
        }
        echo json_encode(['ok' => true, 'configured' => false, 'message' => 'Gemini API key cleared. Using Python Live Search Verifier.']);
        exit;
    }

    if (!preg_match('/^[A-Za-z0-9_.\-]{20,180}$/', $newKey)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'The API key format looks invalid. Please check and try again.']);
        exit;
    }

    $phpContent = "<?php\n"
        . "if (!defined('APP_INIT')) { http_response_code(403); exit('Direct access not permitted.'); }\n"
        . "define('GEMINI_API_KEY', " . var_export($newKey, true) . ");\n";

    if (file_put_contents($localPath, $phpContent) === false) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not write config.local.php.']);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'configured' => true,
        'message' => 'Gemini API key saved. Search Grounding verification is active.',
    ]);
    exit;
}

// Default action: verify
$input = (string)($data['content'] ?? '');
$inputType = (string)($data['input_type'] ?? 'auto');

$response = perform_verification($input, $inputType);

if (!empty($response['ok']) && !empty($response['in_scope'])) {
    try {
        $pdo = get_db_connection();
        $response['checks'] = get_recent_checks($pdo, 15);
    } catch (Throwable $e) {
        $response['checks'] = [];
    }
}

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
