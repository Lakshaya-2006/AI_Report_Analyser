<?php
namespace App;


class OllamaClient
{
    /**
     * Send chat messages to Gemini and return assistant text.
     */
    public static function chat(array $messages, bool $json = true): string
    {
        // Check API key.
        if (!defined('GEMINI_API_KEY') || GEMINI_API_KEY === '') {
            throw new \RuntimeException(
                'Gemini API key is missing. Check your .env configuration.'
            );
        }

        // Extract system instructions.
        $systemInstructions = [];

        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'system'
                && isset($message['content'])) {
                $systemInstructions[] = (string) $message['content'];
            }
        }

        // Convert messages into Gemini format.
        $contents = [];

        foreach ($messages as $message) {
            if (!isset($message['content'])) {
                continue;
            }

            $role = $message['role'] ?? 'user';

            if ($role === 'system') {
                continue;
            }

            if ($role === 'assistant') {
                $role = 'model';
            }

            if (!in_array($role, ['user', 'model'], true)) {
                $role = 'user';
            }

            $contents[] = [
                'role' => $role,
                'parts' => [
                    ['text' => (string) $message['content']]
                ]
            ];
        }

        if (empty($contents)) {
            throw new \RuntimeException(
                'No valid messages were provided to Gemini.'
            );
        }

        // Build Gemini request.
        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0,
                'maxOutputTokens' => GEMINI_NUM_PREDICT
            ]
        ];

        if (!empty($systemInstructions)) {
            $payload['systemInstruction'] = [
                'parts' => [
                    [
                        'text' => implode(
                            "\n\n",
                            $systemInstructions
                        )
                    ]
                ]
            ];
        }

        // Request JSON response when required.
        if ($json) {
            $payload['generationConfig']['responseMimeType'] =
                'application/json';
        }

        // Gemini API endpoint.
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . GEMINI_MODEL
            . ':generateContent?key='
            . urlencode(GEMINI_API_KEY);

        // Encode request.
        $requestBody = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($requestBody === false) {
            throw new \RuntimeException(
                'Failed to encode Gemini request: ' . json_last_error_msg()
            );
        }

        // Initialize cURL.
        $ch = curl_init($url);

        if ($ch === false) {
            throw new \RuntimeException(
                'Failed to initialize cURL.'
            );
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => $requestBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => GEMINI_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10
        ]);

        // Execute request.
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        if ($res === false) {
            throw new \RuntimeException(
                "Cannot connect to Gemini API: $err"
            );
        }

        // Decode response.
        $data = json_decode($res, true);

        if (!is_array($data)) {
            throw new \RuntimeException(
                'Gemini returned an invalid response.'
            );
        }

        // Handle API errors.
        if ($code !== 200) {
            $msg = $data['error']['message'] ?? "HTTP $code";

            throw new \RuntimeException(
                "Gemini API error: $msg"
            );
        }

        // Extract assistant response.
        $parts = $data['candidates'][0]['content']['parts'] ?? [];

        $text = '';

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                $text .= $part['text'];
            }
        }

        if (trim($text) === '') {
            $reason = $data['promptFeedback']['blockReason']
                ?? $data['candidates'][0]['finishReason']
                ?? 'Unknown reason';

            throw new \RuntimeException(
                "Gemini returned no usable text. Reason: $reason"
            );
        }

        return $text;
    }

    /**
     * Decode JSON from model output.
     */
    public static function parseJson(string $text): ?array
    {
        $data = json_decode($text, true);

        if (is_array($data)) {
            return $data;
        }

        // Try extracting JSON object from surrounding text.
        if (preg_match('/\{.*\}/s', $text, $matches)) {
            $data = json_decode($matches[0], true);

            if (is_array($data)) {
                return $data;
            }
        }

        return null;
    }
}