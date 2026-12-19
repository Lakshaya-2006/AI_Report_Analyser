
<?php

// Ensure this endpoint always returns JSON.
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';

use App\Ingest;

session_start();

try {
    if (
        !isset($_FILES['file']) ||
        $_FILES['file']['error'] !== UPLOAD_ERR_OK
    ) {
        throw new RuntimeException(
            'No file received or upload failed. Check upload_max_filesize and post_max_size in php.ini.'
        );
    }

    $f = $_FILES['file'];

    if ($f['size'] > MAX_UPLOAD_MB * 1024 * 1024) {
        throw new RuntimeException(
            'File too large (max ' . MAX_UPLOAD_MB . ' MB).'
        );
    }

    $ext = strtolower(
        pathinfo($f['name'], PATHINFO_EXTENSION)
    );

    if (!in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
        throw new RuntimeException(
            'Please upload a .csv, .xlsx or .xls file.'
        );
    }

    // Create upload directory if it does not exist.
    if (!is_dir(UPLOAD_DIR)) {
        if (!mkdir(UPLOAD_DIR, 0775, true) && !is_dir(UPLOAD_DIR)) {
            throw new RuntimeException(
                'Unable to create upload directory.'
            );
        }
    }

    // Generate a safe temporary filename.
    $tmp = UPLOAD_DIR . '/' .
        bin2hex(random_bytes(8)) . '.' . $ext;

    if (!move_uploaded_file($f['tmp_name'], $tmp)) {
        throw new RuntimeException(
            'Unable to move uploaded file.'
        );
    }

    try {
        $ds = Ingest::load($tmp, $ext);
    } finally {
        if (file_exists($tmp)) {
            @unlink($tmp);
        }
    }

    // Save dataset in the current session.
    $sid = session_id();

    Ingest::save($sid, $ds);

    $_SESSION['history'] = [];
    $_SESSION['filename'] = basename($f['name']);

    json_response([
        'ok' => true,
        'file' => basename($f['name']),
        'info' => $ds['info'],
        'schema' => array_map(
            fn($c) => [
                'name' => $c,
                'type' => $ds['types'][$c]
            ],
            $ds['columns']
        ),
        'columns' => $ds['columns'],
        'preview' => array_slice($ds['rows'], 0, 10),
    ]);

} catch (Throwable $e) {

    error_log(
        'Upload error: ' . $e->getMessage()
    );

    json_response([
        'ok' => false,
        'error' => $e->getMessage()
    ], 400);
}
