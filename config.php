<?php
// ========================================
// COMPOSER AUTOLOAD
// ========================================

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// ========================================
// LOAD ENVIRONMENT VARIABLES
// ========================================

if (class_exists(\Dotenv\Dotenv::class)) {
    $dotenv = \Dotenv\Dotenv::createImmutable(__DIR__);
    $dotenv->safeLoad();
}

// Read Gemini API key from .env or platform environment variables (Docker / Hugging Face secrets)
$geminiKey = '';
foreach ([
    $_ENV['GEMINI_API_KEY'] ?? null,
    $_SERVER['GEMINI_API_KEY'] ?? null,
    getenv('GEMINI_API_KEY'),
] as $candidate) {
    if (is_string($candidate) && trim($candidate) !== '') {
        $geminiKey = trim($candidate);
        break;
    }
}
define('GEMINI_API_KEY', $geminiKey);

// ========================================
// GEMINI API CONFIGURATION
// ========================================

const GEMINI_MODEL = 'gemini-3.5-flash-lite';
const GEMINI_TIMEOUT = 120;
const GEMINI_NUM_PREDICT = 2048;

const USE_LLM_EXPLANATION = false;

// ========================================
// APPLICATION CONFIGURATION
// ========================================

const DEBUG = true;

const MAX_UPLOAD_MB = 15;
const MAX_TABLE_ROWS = 200;

const MAX_PDF_RENDER_PAGES = 12;
const MAX_OCR_IMAGES = 6;
const MAX_MULTIMODAL_FILES = 6;
const MAX_MULTIMODAL_BYTES = 15 * 1024 * 1024;

const STORAGE_DIR = __DIR__ . '/storage';
const UPLOAD_DIR = __DIR__ . '/uploads';

// ========================================
// SIMPLE AUTOLOADER FOR src/
// ========================================

spl_autoload_register(function ($class) {
    if (strpos($class, 'App\\') === 0) {
        $file = __DIR__ . '/src/' . substr($class, 4) . '.php';

        if (file_exists($file)) {
            require_once $file;
        }
    }
});

// ========================================
// PHP SETTINGS
// ========================================

ini_set('memory_limit', '512M');
set_time_limit(400);

// ========================================
// JSON RESPONSE HELPER
// ========================================

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE |
        JSON_PARTIAL_OUTPUT_ON_ERROR
    );

    exit;
}
