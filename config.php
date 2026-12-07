<?php
/**
 * Application configuration for Fake News Detection app.
 */

if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Direct access not permitted.');
}

// MySQL Configuration (XAMPP port 3307)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);
define('DB_USER', 'root');
define('DB_PASS', '');
// Primary requested name ('fake-news') with automatic fallback to existing 'fake news' database
define('DB_NAME_CANDIDATES', ['fake-news', 'fake news']);

// Python executable path
define('PYTHON_EXECUTABLE', 'C:\\Users\\USER\\AppData\\Local\\Python\\bin\\python.exe');

// Gemini API defaults
define('GEMINI_MODEL', 'gemini-3.5-flash-lite');
define('GEMINI_FALLBACK_MODELS', ['gemini-3.5-flash', 'gemini-flash-latest']);
define('GEMINI_API_BASE', 'https://generativelanguage.googleapis.com/v1beta/models/');

// Exact required out-of-scope refusal message
define(
    'OUT_OF_SCOPE_MESSAGE',
    'This feature is not available here. Please enter a news claim, article, or link to verify.'
);

// Load optional local secrets (config.local.php or .env)
$localConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'config.local.php';
if (is_file($localConfigPath)) {
    require_once $localConfigPath;
}

if (!defined('GEMINI_API_KEY')) {
    $envKey = getenv('GEMINI_API_KEY');
    if ($envKey === false || trim($envKey) === '') {
        $dotEnvPath = __DIR__ . DIRECTORY_SEPARATOR . '.env';
        if (is_file($dotEnvPath)) {
            $lines = file($dotEnvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) {
                        continue;
                    }
                    if (str_starts_with($line, 'GEMINI_API_KEY=')) {
                        $val = trim(substr($line, strlen('GEMINI_API_KEY=')));
                        $val = trim($val, "\"'");
                        if ($val !== '') {
                            $envKey = $val;
                            break;
                        }
                    }
                }
            }
        }
    }
    define('GEMINI_API_KEY', is_string($envKey) ? trim($envKey) : '');
}
