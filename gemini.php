<?php
/**
 * Gemini API integration with Google Search Grounding (and automatic fallback
 * to Python-fetched live search context if Search Grounding quota is unavailable).
 */

if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Direct access not permitted.');
}

/**
 * Verify a news claim, article, URL, or podcast using Gemini AI.
 *
 * @param string $rawInput        User-submitted text or URL.
 * @param string $inputType       Normalized type: claim|article|url|podcast.
 * @param array  $preparedContext Output from verify.py (extracted URL text + live snippets).
 * @return array{ok:bool, error?:string, result?:array}
 */
function verify_with_gemini(string $rawInput, string $inputType, array $preparedContext): array
{
    $apiKey = defined('GEMINI_API_KEY') ? trim((string)GEMINI_API_KEY) : '';
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Gemini API key is not configured.'];
    }

    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is not enabled.'];
    }

    $systemInstruction = <<<PROMPT
You are a strict, neutral Fact-Checking & News Verification Assistant.

CRITICAL SCOPE RULE:
- You must ONLY evaluate news claims, news articles, website URLs, podcast transcripts/links, and factual public-interest statements.
- If the user submits trivial, casual, or unrelated inputs—such as greetings ("hi", "hello"), "What is the date today?", "What is the weather today?", personal advice, creative writing, math homework, coding requests, or general chat—do NOT answer the question. Instead return ONLY:
  {"in_scope": false, "message": "This feature is not available here. Please enter a news claim, article, or link to verify."}

VERIFICATION TASK (when in_scope is true):
1. Cross-reference the claim/content against live search evidence provided below (and Google Search Grounding when enabled), primary sources, wire services (Reuters, AP, BBC, etc.), official institutions, and fact-checking organizations (Snopes, PolitiFact, FactCheck.org, Reuters Fact Check, Full Fact).
2. Apply basic logical reasoning (check dates, numbers, attribution, circular sourcing, sensational framing, and whether primary evidence actually supports the conclusion).
3. Respond ONLY with valid JSON (no markdown fences, no extra prose) matching this exact schema:
{
  "in_scope": true,
  "accuracy_percent": <integer 0 to 100>,
  "verdict": "<one of: Likely Accurate | Mostly Accurate | Mixed / Needs Context | Unverified | Likely Misleading | Likely False>",
  "explanation": "<2-4 clear, neutral sentences explaining why using logic and evidence>",
  "logic_checks": ["<concise reasoning point 1>", "<concise reasoning point 2>", "<concise reasoning point 3>"],
  "credible_sources": [
    {"title": "<source title>", "url": "<https://...>", "publisher": "<publisher name>"}
  ]
}
PROMPT;

    $contextLines = [
        'Input Type: ' . strtoupper($inputType),
        'User Input: ' . $rawInput,
    ];

    $urlInfo = $preparedContext['url_info'] ?? null;
    if (is_array($urlInfo)) {
        if (!empty($urlInfo['ok'])) {
            if (!empty($urlInfo['title'])) {
                $contextLines[] = 'Extracted Page/Podcast Title: ' . $urlInfo['title'];
            }
            if (!empty($urlInfo['site_name'])) {
                $contextLines[] = 'Source Site: ' . $urlInfo['site_name'];
            }
            if (!empty($urlInfo['excerpt'])) {
                $contextLines[] = 'Extracted Content Excerpt: ' . mb_substr((string)$urlInfo['excerpt'], 0, 2000);
            }
        } elseif (!empty($urlInfo['error'])) {
            $contextLines[] = 'URL Fetch Note: ' . $urlInfo['error'];
        }
    }

    $newsHits = $preparedContext['news_hits'] ?? [];
    if (is_array($newsHits) && count($newsHits) > 0) {
        $contextLines[] = 'Live Google News Search Results:';
        foreach (array_slice($newsHits, 0, 6) as $hit) {
            $contextLines[] = sprintf(
                '- [%s] %s (%s)',
                $hit['publisher'] ?? 'News',
                $hit['title'] ?? '',
                $hit['url'] ?? ''
            );
        }
    }

    $wikiHits = $preparedContext['wiki_hits'] ?? [];
    if (is_array($wikiHits) && count($wikiHits) > 0) {
        $contextLines[] = 'Live Wikipedia Reference Results:';
        foreach (array_slice($wikiHits, 0, 3) as $w) {
            $contextLines[] = sprintf(
                '- %s: %s (%s)',
                $w['title'] ?? '',
                $w['snippet'] ?? '',
                $w['url'] ?? ''
            );
        }
    }

    $basePayload = [
        'systemInstruction' => [
            'parts' => [['text' => $systemInstruction]],
        ],
        'contents' => [
            [
                'role' => 'user',
                'parts' => [['text' => implode("\n", $contextLines)]],
            ],
        ],
        'generationConfig' => [
            'temperature' => 0.2,
        ],
    ];

    $modelsToTry = [GEMINI_MODEL];
    if (defined('GEMINI_FALLBACK_MODELS') && is_array(GEMINI_FALLBACK_MODELS)) {
        foreach (GEMINI_FALLBACK_MODELS as $fallbackModel) {
            if (is_string($fallbackModel) && $fallbackModel !== '' && !in_array($fallbackModel, $modelsToTry, true)) {
                $modelsToTry[] = $fallbackModel;
            }
        }
    }

    // Try native Google Search Grounding first on primary model; if quota/plan rejects
    // google_search tool, retry using Python-fetched live search results without the tool.
    $attempts = [];
    $attempts[] = ['model' => GEMINI_MODEL, 'use_search_tool' => true];
    foreach ($modelsToTry as $m) {
        $attempts[] = ['model' => $m, 'use_search_tool' => false];
    }

    $decodedResp = null;
    $usedNativeGrounding = false;
    $lastError = 'Unable to reach Gemini API.';

    foreach ($attempts as $attempt) {
        $payload = $basePayload;
        if ($attempt['use_search_tool']) {
            $payload['tools'] = [['google_search' => new stdClass()]];
        } else {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }

        $endpoint = GEMINI_API_BASE . rawurlencode($attempt['model']) . ':generateContent?key=' . rawurlencode($apiKey);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $rawResponse = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false || $curlErr !== '') {
            $lastError = 'Gemini network error: ' . $curlErr;
            break;
        }

        $candidateResp = json_decode($rawResponse, true);
        if ($httpCode >= 200 && $httpCode < 300 && is_array($candidateResp)) {
            $decodedResp = $candidateResp;
            $usedNativeGrounding = $attempt['use_search_tool'];
            $lastError = '';
            break;
        }

        $apiMsg = $candidateResp['error']['message'] ?? ("HTTP $httpCode from Gemini API.");
        $lastError = (string)$apiMsg;
        if (!in_array($httpCode, [400, 403, 404, 429, 503], true)) {
            break;
        }
    }

    if ($lastError !== '' || !is_array($decodedResp)) {
        return ['ok' => false, 'error' => $lastError];
    }

    $candidate = $decodedResp['candidates'][0] ?? null;
    if (!is_array($candidate)) {
        return ['ok' => false, 'error' => 'No candidate returned by Gemini API.'];
    }

    $textParts = [];
    foreach (($candidate['content']['parts'] ?? []) as $part) {
        if (isset($part['text']) && is_string($part['text'])) {
            $textParts[] = $part['text'];
        }
    }
    $rawText = trim(implode("\n", $textParts));
    $parsedJson = extract_json_object($rawText);

    if (!is_array($parsedJson)) {
        return ['ok' => false, 'error' => 'Gemini response could not be parsed as structured JSON.'];
    }

    // Strict out-of-scope enforcement from AI
    if (isset($parsedJson['in_scope']) && $parsedJson['in_scope'] === false) {
        return [
            'ok' => true,
            'result' => [
                'in_scope' => false,
                'message' => OUT_OF_SCOPE_MESSAGE,
                'input_type' => $inputType,
            ],
        ];
    }

    $accuracy = isset($parsedJson['accuracy_percent'])
        ? max(0, min(100, (int)round((float)$parsedJson['accuracy_percent'])))
        : 50;

    $verdict = trim((string)($parsedJson['verdict'] ?? ''));
    if ($verdict === '') {
        $verdict = score_to_verdict($accuracy);
    }

    $explanation = trim((string)($parsedJson['explanation'] ?? ''));
    if ($explanation === '') {
        $explanation = 'Verification completed using live search evidence and logical review.';
    }

    $logicChecks = [];
    if (is_array($parsedJson['logic_checks'] ?? null)) {
        foreach ($parsedJson['logic_checks'] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $logicChecks[] = trim($item);
            }
        }
    }

    // Merge Gemini Google Search grounding chunks + model-cited sources + live search hits
    $credibleSources = [];
    $seenUrls = [];

    $groundingChunks = $candidate['groundingMetadata']['groundingChunks'] ?? [];
    if (is_array($groundingChunks)) {
        foreach ($groundingChunks as $chunk) {
            $web = $chunk['web'] ?? null;
            if (!is_array($web)) {
                continue;
            }
            $u = trim((string)($web['uri'] ?? ''));
            $t = trim((string)($web['title'] ?? ''));
            if ($u !== '' && preg_match('#^https?://#i', $u) && !isset($seenUrls[$u])) {
                $seenUrls[$u] = true;
                $host = parse_url($u, PHP_URL_HOST) ?: 'Web Source';
                $credibleSources[] = [
                    'title' => $t !== '' ? $t : $host,
                    'url' => $u,
                    'publisher' => preg_replace('/^www\./i', '', (string)$host),
                ];
            }
        }
    }

    if (is_array($parsedJson['credible_sources'] ?? null)) {
        foreach ($parsedJson['credible_sources'] as $src) {
            if (!is_array($src)) {
                continue;
            }
            $u = trim((string)($src['url'] ?? ''));
            $t = trim((string)($src['title'] ?? ''));
            $p = trim((string)($src['publisher'] ?? ''));
            if ($u !== '' && preg_match('#^https?://#i', $u) && !isset($seenUrls[$u])) {
                $seenUrls[$u] = true;
                $host = parse_url($u, PHP_URL_HOST) ?: 'Source';
                $credibleSources[] = [
                    'title' => $t !== '' ? $t : $host,
                    'url' => $u,
                    'publisher' => $p !== '' ? $p : preg_replace('/^www\./i', '', (string)$host),
                ];
            }
        }
    }

    if (count($credibleSources) < 3 && is_array($newsHits)) {
        foreach (array_slice($newsHits, 0, 4) as $hit) {
            $u = trim((string)($hit['url'] ?? ''));
            if ($u !== '' && !isset($seenUrls[$u])) {
                $seenUrls[$u] = true;
                $credibleSources[] = [
                    'title' => (string)($hit['title'] ?? $u),
                    'url' => $u,
                    'publisher' => (string)($hit['publisher'] ?? 'News'),
                ];
            }
        }
    }

    if (count($credibleSources) < 5 && is_array($wikiHits)) {
        foreach (array_slice($wikiHits, 0, 2) as $w) {
            $u = trim((string)($w['url'] ?? ''));
            if ($u !== '' && !isset($seenUrls[$u])) {
                $seenUrls[$u] = true;
                $credibleSources[] = [
                    'title' => (string)($w['title'] ?? $u) . ' — Wikipedia',
                    'url' => $u,
                    'publisher' => 'Wikipedia',
                ];
            }
        }
    }

    return [
        'ok' => true,
        'result' => [
            'in_scope' => true,
            'input_type' => $inputType,
            'accuracy_percent' => $accuracy,
            'verdict' => $verdict,
            'explanation' => $explanation,
            'logic_checks' => array_slice($logicChecks, 0, 5),
            'fact_check_suggestions' => $preparedContext['fact_check_suggestions'] ?? [],
            'credible_sources' => array_slice($credibleSources, 0, 8),
            'extracted_title' => (string)($urlInfo['title'] ?? ''),
            'engine' => $usedNativeGrounding
                ? 'Gemini AI + Google Search Grounding'
                : 'Gemini AI + Live Search Evidence',
        ],
    ];
}

/**
 * Extract the first JSON object from a model response (handles optional code fences).
 */
function extract_json_object(string $text): ?array
{
    $cleaned = trim($text);
    $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned);
    $cleaned = preg_replace('/\s*```$/', '', $cleaned);
    $cleaned = trim((string)$cleaned);

    $decoded = json_decode($cleaned, true);
    if (is_array($decoded)) {
        return $decoded;
    }

    $start = strpos($cleaned, '{');
    $end = strrpos($cleaned, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $slice = substr($cleaned, $start, $end - $start + 1);
        $decoded = json_decode($slice, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return null;
}

function score_to_verdict(int $score): string
{
    if ($score >= 78) {
        return 'Likely Accurate';
    }
    if ($score >= 60) {
        return 'Mostly Accurate';
    }
    if ($score >= 42) {
        return 'Mixed / Needs Context';
    }
    if ($score >= 25) {
        return 'Likely Misleading';
    }
    return 'Likely False';
}
