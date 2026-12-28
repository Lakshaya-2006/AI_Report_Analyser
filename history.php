<?php
require_once __DIR__ . '/config.php';

session_start();
ob_start();

try {
    $safeSid = preg_replace('/[^a-zA-Z0-9_-]/', '', session_id()) ?: 'default';
    $historyFile = STORAGE_DIR . '/history_' . $safeSid . '.json';

    $loadAll = function () use ($historyFile): array {
        if (!is_file($historyFile) || !is_readable($historyFile)) {
            return [];
        }
        $raw = file_get_contents($historyFile);
        $data = $raw ? json_decode($raw, true) : [];
        return is_array($data) ? $data : [];
    };

    $saveAll = function (array $items) use ($historyFile): void {
        if (!is_dir(STORAGE_DIR)) {
            @mkdir(STORAGE_DIR, 0775, true);
        }
        file_put_contents(
            $historyFile,
            json_encode(array_slice($items, 0, 20), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            LOCK_EX
        );
    };

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        ob_end_clean();
        json_response(['ok' => true, 'conversations' => $loadAll()]);
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($input['action'] ?? '');

    if ($action === 'reset') {
        $_SESSION['history'] = [];
        unset($_SESSION['filename']);
        $dsFile = STORAGE_DIR . '/' . $safeSid . '.json';
        if (is_file($dsFile)) {
            @unlink($dsFile);
        }
        ob_end_clean();
        json_response(['ok' => true]);
    }

    if ($action === 'save') {
        $conv = $input['conversation'] ?? null;
        if (!is_array($conv) || empty($conv['id'])) {
            throw new RuntimeException('Invalid conversation payload.');
        }
        $safeConvId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$conv['id']);
        $dsFile = STORAGE_DIR . '/' . $safeSid . '.json';
        $convDsFile = STORAGE_DIR . '/conv_ds_' . $safeConvId . '.json';
        if ($safeConvId !== '' && is_file($dsFile) && !is_file($convDsFile)) {
            @copy($dsFile, $convDsFile);
        }

        $items = $loadAll();
        $filtered = array_values(array_filter($items, fn($c) => ($c['id'] ?? '') !== $conv['id']));
        array_unshift($filtered, $conv);
        $saveAll($filtered);
        ob_end_clean();
        json_response(['ok' => true, 'conversations' => array_slice($filtered, 0, 20)]);
    }

    if ($action === 'activate') {
        $convId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['id'] ?? ''));
        $convDsFile = STORAGE_DIR . '/conv_ds_' . $convId . '.json';
        $dsFile = STORAGE_DIR . '/' . $safeSid . '.json';
        if ($convId !== '' && is_file($convDsFile)) {
            @copy($convDsFile, $dsFile);
        }
        $_SESSION['history'] = [];
        ob_end_clean();
        json_response(['ok' => true]);
    }

    if ($action === 'clear') {
        if (is_file($historyFile)) {
            @unlink($historyFile);
        }
        foreach (glob(STORAGE_DIR . '/conv_ds_*.json') ?: [] as $f) {
            @unlink($f);
        }
        ob_end_clean();
        json_response(['ok' => true, 'conversations' => []]);
    }

    throw new RuntimeException('Unsupported action.');
} catch (Throwable $e) {
    ob_end_clean();
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}
