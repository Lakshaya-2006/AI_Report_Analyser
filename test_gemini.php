<?php

require_once __DIR__ . '/config.php';

use App\GeminiClient;

try {
    $response = GeminiClient::chat([
        [
            'role' => 'user',
            'content' => 'Say hello in one short sentence.'
        ]
    ], false);

    echo "Gemini connection successful!";
    echo "<br><br>";
    echo "Gemini response: " . htmlspecialchars($response);

} catch (Throwable $e) {
    echo "Gemini connection failed!";
    echo "<br>";
    echo htmlspecialchars($e->getMessage());
}
