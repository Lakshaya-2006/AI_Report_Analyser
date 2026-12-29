<?php
require_once __DIR__ . '/config.php';

use App\Analyst;
use App\Ingest;

session_start();
ob_start();   // swallow stray PHP warnings so the JSON stays valid

try {
    $input = json_decode(file_get_contents('php://input'), true);
    $question = trim($input['message'] ?? '');
    if ($question === '') throw new RuntimeException('Please type a question.');
    if (mb_strlen($question) > 1000) throw new RuntimeException('Question too long.');

    $ds = Ingest::restore(session_id());
    if (!$ds) throw new RuntimeException('Please upload a CSV, Excel, PDF, Word document, PowerPoint, or image file first.');

    $history  = $_SESSION['history'] ?? [];
    $response = Analyst::answer($ds, $question, $history);

    if ($response['ok']) {
        $history[] = [
            'q'    => $question,
            'plan' => $response['plan'] ?? [],
            'a'    => $response['answer'] ?? '',
        ];
        $_SESSION['history'] = array_slice($history, -6);
    }
    $stray = ob_get_clean();
    if ($stray) error_log($stray, 3, STORAGE_DIR . '/error.log');
    json_response($response);
} catch (Throwable $e) {
    ob_end_clean();
    error_log($e->getMessage() . "\n", 3, STORAGE_DIR . '/error.log');
    json_response(['ok' => false, 'answer' => $e->getMessage()], 200);
}
