<?php
// Run: php tests/ollama_check.php
// Times a real query-plan request to Ollama using the invoices sample, and prints the raw model output.
require_once __DIR__ . '/../config.php';
use App\{Analyst, Ingest, OllamaClient, QueryEngine};

$ds = Ingest::load(__DIR__ . '/../samples/invoices.csv', 'csv');
$questions = ['What is the total invoice amount?', 'Top 5 customers by revenue', 'Show monthly revenue trend'];
foreach ($questions as $q) {
    echo "\nQ: $q\n";
    $t = microtime(true);
    try {
        $text = OllamaClient::chat([
            ['role' => 'system', 'content' => Analyst::systemPrompt($ds)],
            ['role' => 'user', 'content' => $q],
        ]);
    } catch (Throwable $e) { echo "ERROR: " . $e->getMessage() . "\n"; exit(1); }
    printf("Ollama replied in %.1fs\nRaw: %s\n", microtime(true) - $t, $text);
    $plan = OllamaClient::parseJson($text);
    if (!$plan) { echo "=> NOT valid JSON\n"; continue; }
    try {
        $r = (new QueryEngine($ds))->run($plan);
        echo "=> OK, first row: " . json_encode($r['rows'][0] ?? null) . "\n";
    } catch (Throwable $e) { echo "=> plan rejected: " . $e->getMessage() . "\n"; }
}
