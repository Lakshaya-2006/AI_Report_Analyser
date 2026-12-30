<?php
require_once __DIR__ . '/config.php';

session_start();
ob_start();

try {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($input['action'] ?? '');

    if ($action === 'reset') {
        $safeSid = preg_replace('/[^a-zA-Z0-9_-]/', '', session_id()) ?: 'default';
        $_SESSION['history'] = [];
        unset($_SESSION['filename']);
        $dsFile = STORAGE_DIR . '/' . $safeSid . '.json';
        if (is_file($dsFile)) {
            @unlink($dsFile);
        }
        ob_end_clean();
        json_response(['ok' => true]);
    }

    throw new RuntimeException('Unsupported action.');
} catch (Throwable $e) {
    ob_end_clean();
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}
