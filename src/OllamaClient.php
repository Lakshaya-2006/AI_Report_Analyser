<?php
namespace App;

/**
 * Legacy alias retained for backwards compatibility with existing scripts/tests.
 * Delegates all calls to GeminiClient.
 */
class OllamaClient
{
    public static function chat(array $messages, bool $json = true): string
    {
        return GeminiClient::chat($messages, $json);
    }

    public static function parseJson(string $text): ?array
    {
        return GeminiClient::parseJson($text);
    }
}
