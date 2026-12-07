<?php
/**
 * Database connection and `checks` table repository helpers.
 */

if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Direct access not permitted.');
}

/**
 * Connect to MySQL on 127.0.0.1:3307 using the first available candidate database
 * that exists and contains the `checks` table.
 */
function get_db_connection(?string &$connectedDbName = null): PDO
{
    static $pdo = null;
    static $resolvedDb = null;

    if ($pdo instanceof PDO) {
        $connectedDbName = $resolvedDb;
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ];

    $lastException = null;

    foreach (DB_NAME_CANDIDATES as $candidateDb) {
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                DB_HOST,
                DB_PORT,
                $candidateDb
            );
            $attempt = new PDO($dsn, DB_USER, DB_PASS, $options);
            $stmt = $attempt->query("SHOW TABLES LIKE 'checks'");
            if ($stmt && $stmt->fetchColumn() !== false) {
                $pdo = $attempt;
                $resolvedDb = $candidateDb;
                $connectedDbName = $resolvedDb;
                return $pdo;
            }
        } catch (PDOException $e) {
            $lastException = $e;
        }
    }

    // Fallback: connect without checking table presence if database exists
    foreach (DB_NAME_CANDIDATES as $candidateDb) {
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                DB_HOST,
                DB_PORT,
                $candidateDb
            );
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $resolvedDb = $candidateDb;
            $connectedDbName = $resolvedDb;
            return $pdo;
        } catch (PDOException $e) {
            $lastException = $e;
        }
    }

    throw $lastException ?? new RuntimeException('Unable to connect to MySQL database.');
}

/**
 * Persist a verification result into the `checks` table.
 */
function save_check(
    PDO $pdo,
    string $inputType,
    string $inputValue,
    int $scorePercent,
    array $summaryData
): int {
    // Column `input_type` is varchar(20) NOT NULL
    $allowedTypes = ['claim', 'article', 'url', 'podcast'];
    $normalizedType = strtolower(trim($inputType));
    if (!in_array($normalizedType, $allowedTypes, true)) {
        $normalizedType = 'claim';
    }
    $normalizedType = substr($normalizedType, 0, 20);

    $clampedScore = max(0, min(100, $scorePercent));
    $summaryJson = json_encode($summaryData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($summaryJson === false) {
        $summaryJson = (string)($summaryData['explanation'] ?? '');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO checks (input_type, input_value, score_percent, summary)
         VALUES (:input_type, :input_value, :score_percent, :summary)'
    );
    $stmt->execute([
        ':input_type' => $normalizedType,
        ':input_value' => $inputValue,
        ':score_percent' => $clampedScore,
        ':summary' => $summaryJson,
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * Fetch recent verification checks ordered newest-first.
 */
function get_recent_checks(PDO $pdo, int $limit = 15): array
{
    $safeLimit = max(1, min(100, $limit));
    $stmt = $pdo->prepare(
        'SELECT id, input_type, input_value, score_percent, summary, created_at
         FROM checks
         ORDER BY created_at DESC, id DESC
         LIMIT :limit'
    );
    $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['parsed_summary'] = parse_stored_summary($row['summary'] ?? '');
    }
    unset($row);

    return $rows;
}

/**
 * Parse stored summary JSON or gracefully handle legacy plain-text summaries.
 */
function parse_stored_summary(?string $rawSummary): array
{
    $rawSummary = (string)$rawSummary;
    if ($rawSummary !== '') {
        $decoded = json_decode($rawSummary, true);
        if (is_array($decoded) && isset($decoded['explanation'])) {
            return [
                'verdict' => (string)($decoded['verdict'] ?? ''),
                'explanation' => (string)($decoded['explanation'] ?? ''),
                'logic_checks' => is_array($decoded['logic_checks'] ?? null) ? $decoded['logic_checks'] : [],
                'fact_check_suggestions' => is_array($decoded['fact_check_suggestions'] ?? null) ? $decoded['fact_check_suggestions'] : [],
                'credible_sources' => is_array($decoded['credible_sources'] ?? null) ? $decoded['credible_sources'] : [],
                'engine' => (string)($decoded['engine'] ?? ''),
                'extracted_title' => (string)($decoded['extracted_title'] ?? ''),
            ];
        }
    }

    return [
        'verdict' => '',
        'explanation' => $rawSummary,
        'logic_checks' => [],
        'fact_check_suggestions' => [],
        'credible_sources' => [],
        'engine' => '',
        'extracted_title' => '',
    ];
}
