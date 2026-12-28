<?php
require_once __DIR__ . '/config.php';

use App\Ingest;

session_start();

$name = basename((string)($_GET['f'] ?? ''));
if ($name === '' || !preg_match('/^[a-zA-Z0-9._-]+\.(png|jpe?g|gif|webp)$/i', $name, $m)) {
    http_response_code(400);
    exit('Invalid asset.');
}

$dir = Ingest::sessionAssetsDir(session_id());
$path = realpath($dir . DIRECTORY_SEPARATOR . $name);
$base = realpath($dir);

if ($path === false || $base === false || !str_starts_with($path, $base) || !is_file($path)) {
    http_response_code(404);
    exit('Not found.');
}

$ext = strtolower($m[1]);
$mime = match ($ext) {
    'jpg', 'jpeg' => 'image/jpeg',
    'gif'         => 'image/gif',
    'webp'        => 'image/webp',
    default       => 'image/png',
};

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=300');
readfile($path);
