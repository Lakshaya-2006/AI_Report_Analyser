<?php
namespace App;

/**
 * Gemini API client supporting text chat, JSON responses, and multimodal
 * image/PDF analysis via the Gemini REST generateContent endpoint.
 */
class GeminiClient
{
    private const ALLOWED_MIME_TYPES = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
        'pdf'  => 'application/pdf',
    ];

    /**
     * Send text/chat messages to Gemini and return assistant text.
     */
    public static function chat(array $messages, bool $json = true, array $options = []): string
    {
        self::assertApiKey();

        $systemInstructions = [];
        $contents = [];

        foreach ($messages as $message) {
            if (!isset($message['content'])) {
                continue;
            }
            $role = $message['role'] ?? 'user';
            if ($role === 'system') {
                $systemInstructions[] = (string)$message['content'];
                continue;
            }
            if ($role === 'assistant') {
                $role = 'model';
            }
            if (!in_array($role, ['user', 'model'], true)) {
                $role = 'user';
            }

            if (is_array($message['content'])) {
                $parts = $message['content'];
            } else {
                $parts = [['text' => (string)$message['content']]];
            }

            $contents[] = [
                'role'  => $role,
                'parts' => $parts,
            ];
        }

        if (empty($contents)) {
            throw new \RuntimeException('No valid messages were provided to Gemini.');
        }

        return self::sendGenerateContent($contents, $systemInstructions, $json, $options);
    }

    /**
     * Send images and/or PDF documents along with a question and optional chat history to Gemini.
     *
     * @param string   $prompt            The user question or analysis prompt
     * @param string[] $mediaPaths        File paths to images (.png/.jpg/.webp/.gif) or .pdf files
     * @param array    $history           Previous conversation turns [['q'=>..., 'a'=>...], ...]
     * @param string   $systemInstruction Optional system instruction
     * @param bool     $json              Whether to request application/json output
     * @param array    $options           Optional overrides: model, temperature, maxOutputTokens
     */
    public static function analyzeWithMedia(
        string $prompt,
        array $mediaPaths = [],
        array $history = [],
        string $systemInstruction = '',
        bool $json = false,
        array $options = []
    ): string {
        self::assertApiKey();

        $contents = [];
        foreach (array_slice($history, -4) as $turn) {
            if (!empty($turn['q'])) {
                $contents[] = [
                    'role'  => 'user',
                    'parts' => [['text' => (string)$turn['q']]],
                ];
            }
            $reply = $turn['a'] ?? (isset($turn['plan']) ? json_encode($turn['plan']) : '');
            if ($reply !== '') {
                $contents[] = [
                    'role'  => 'model',
                    'parts' => [['text' => (string)$reply]],
                ];
            }
        }

        $maxTotalBytes = defined('MAX_MULTIMODAL_BYTES') ? MAX_MULTIMODAL_BYTES : 15 * 1024 * 1024;
        $totalBytes = 0;
        $userParts = [];

        foreach ($mediaPaths as $item) {
            $path = is_array($item) ? ($item['path'] ?? '') : (string)$item;
            $label = is_array($item) ? ($item['label'] ?? '') : '';

            if ($path === '' || !is_file($path) || !is_readable($path)) {
                continue;
            }

            $size = filesize($path);
            if ($size === false || $size === 0 || ($totalBytes + $size) > $maxTotalBytes) {
                continue;
            }

            $mime = self::detectMimeType($path);
            if ($mime === null) {
                continue;
            }

            $raw = file_get_contents($path);
            if ($raw === false || $raw === '') {
                continue;
            }

            if ($label !== '') {
                $userParts[] = ['text' => $label];
            }
            $userParts[] = [
                'inlineData' => [
                    'mimeType' => $mime,
                    'data'     => base64_encode($raw),
                ],
            ];
            $totalBytes += $size;
        }

        $userParts[] = ['text' => $prompt];

        $contents[] = [
            'role'  => 'user',
            'parts' => $userParts,
        ];

        $sys = $systemInstruction !== '' ? [$systemInstruction] : [];
        return self::sendGenerateContent($contents, $sys, $json, $options);
    }

    /**
     * Analyse an image or diagram (charts, flowcharts, architecture figures, tables) with Gemini Vision.
     */
    public static function analyzeDiagram(string $imagePath, string $question = ''): string
    {
        $prompt = $question !== ''
            ? $question
            : 'Analyse this image or diagram thoroughly. Identify the visual type (chart, flowchart, architecture diagram, table, or photo), explain all components, labels, relationships, numeric values, trends, and key takeaways.';

        return self::analyzeWithMedia(
            $prompt,
            [$imagePath],
            [],
            'You are an expert visual document and diagram analyst. Describe only what is actually visible in the image.',
            false,
            ['maxOutputTokens' => 1200]
        );
    }

    /**
     * Perform OCR on an image using Gemini Vision when local OCR is unavailable or insufficient.
     */
    public static function ocrImage(string $imagePath): string
    {
        $prompt = 'Extract ALL visible text, labels, axis titles, legend items, table cells, and numbers from this image verbatim. Preserve structure where helpful. If there is no readable text, return an empty string.';

        return trim(self::analyzeWithMedia(
            $prompt,
            [$imagePath],
            [],
            'You are a high-precision OCR engine. Output only the extracted text without extra commentary.',
            false,
            ['temperature' => 0, 'maxOutputTokens' => 1200]
        ));
    }

    /**
     * Decode JSON from model output, including markdown-fenced JSON blocks.
     */
    public static function parseJson(string $text): ?array
    {
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $fence)) {
            $trimmed = $fence[1];
        }

        $data = json_decode($trimmed, true);
        if (is_array($data)) {
            return $data;
        }

        if (preg_match('/\{.*\}/s', $trimmed, $matches)) {
            $data = json_decode($matches[0], true);
            if (is_array($data)) {
                return $data;
            }
        }

        return null;
    }

    private static function assertApiKey(): void
    {
        if (!defined('GEMINI_API_KEY') || GEMINI_API_KEY === '') {
            throw new \RuntimeException('Gemini API key is missing. Check your .env configuration.');
        }
    }

    private static function detectMimeType(string $path): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (isset(self::ALLOWED_MIME_TYPES[$ext])) {
            return self::ALLOWED_MIME_TYPES[$ext];
        }
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected = finfo_file($finfo, $path);
                finfo_close($finfo);
                if (in_array($detected, self::ALLOWED_MIME_TYPES, true)) {
                    return $detected;
                }
            }
        }
        return null;
    }

    private static function sendGenerateContent(
        array $contents,
        array $systemInstructions,
        bool $json,
        array $options
    ): string {
        $model = $options['model'] ?? (defined('GEMINI_MODEL') ? GEMINI_MODEL : 'gemini-3.5-flash-lite');
        $maxTokens = (int)($options['maxOutputTokens'] ?? (defined('GEMINI_NUM_PREDICT') ? GEMINI_NUM_PREDICT : 2048));
        $temperature = (float)($options['temperature'] ?? 0);
        $timeout = (int)($options['timeout'] ?? (defined('GEMINI_TIMEOUT') ? GEMINI_TIMEOUT : 120));

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature'     => $temperature,
                'maxOutputTokens' => $maxTokens,
            ],
        ];

        if (!empty($systemInstructions)) {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => implode("\n\n", $systemInstructions)],
                ],
            ];
        }

        if ($json) {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }

        $requestBody = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($requestBody === false) {
            throw new \RuntimeException('Failed to encode Gemini request: ' . json_last_error_msg());
        }

        $modelsToTry = [$model];
        if ($model !== 'gemini-helium' && !isset($options['model'])) {
            $modelsToTry[] = 'gemini-helium';
        }

        $lastErr = 'Unknown error';
        foreach ($modelsToTry as $tryModel) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
                . rawurlencode($tryModel)
                . ':generateContent?key='
                . urlencode(GEMINI_API_KEY);

            for ($attempt = 0; $attempt < 2; $attempt++) {
                if ($attempt > 0) {
                    usleep(1200000);
                }

                $ch = curl_init($url);
                if ($ch === false) {
                    throw new \RuntimeException('Failed to initialize cURL.');
                }

                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS     => $requestBody,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => $timeout,
                    CURLOPT_CONNECTTIMEOUT => 15,
                ]);

                $res = curl_exec($ch);
                $err = curl_error($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($res === false) {
                    $lastErr = "Cannot connect to Gemini API: $err";
                    continue;
                }

                $data = json_decode($res, true);
                if (!is_array($data)) {
                    $lastErr = 'Gemini returned an invalid response.';
                    continue;
                }

                if ($code === 200) {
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
                        throw new \RuntimeException("Gemini returned no usable text. Reason: $reason");
                    }

                    return $text;
                }

                $msg = $data['error']['message'] ?? "HTTP $code";
                $lastErr = "Gemini API error: $msg";

                if (!in_array($code, [429, 500, 502, 503, 504], true)) {
                    throw new \RuntimeException($lastErr);
                }
            }
        }

        throw new \RuntimeException($lastErr);
    }
}
