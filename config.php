<?php
// Central configuration + bootstrap

const OLLAMA_URL     = 'http://localhost:11434';
const OLLAMA_MODEL   = 'qwen2.5:7b';     // change to the model you pulled
const OLLAMA_TIMEOUT = 300;              // seconds (first call loads the model, can be slow)
const OLLAMA_KEEP_ALIVE = '30m';         // keep model in memory between questions
const OLLAMA_NUM_PREDICT = 900;          // max tokens for the query plan
const USE_LLM_EXPLANATION = false;       // true = 2nd LLM call to word the answer (slower)
const DEBUG = true;                      // show raw model output when a plan fails
const MAX_UPLOAD_MB  = 10;
const MAX_TABLE_ROWS = 200;              // rows sent back to the browser
const STORAGE_DIR    = __DIR__ . '/storage';
const UPLOAD_DIR     = __DIR__ . '/uploads';

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
// Simple autoloader for src/ (works even before `composer dump-autoload`)
spl_autoload_register(function ($class) {
    if (strpos($class, 'App\\') === 0) {
        $file = __DIR__ . '/src/' . substr($class, 4) . '.php';
        if (file_exists($file)) require_once $file;
    }
});

ini_set('memory_limit', '512M');
set_time_limit(400);

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}
