<?php
namespace App;

class OllamaClient
{
    /** Send chat messages to Ollama; returns the assistant text. */
    public static function chat(array $messages, bool $json = true): string
    {
        $payload = [
            'model'    => OLLAMA_MODEL,
            'messages' => $messages,
            'stream'   => false,
            'keep_alive' => OLLAMA_KEEP_ALIVE,
            'options'  => ['temperature' => 0, 'num_predict' => OLLAMA_NUM_PREDICT],
        ];
        if ($json) $payload['format'] = 'json';

        $ch = curl_init(OLLAMA_URL . '/api/chat');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => OLLAMA_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $res  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($res === false) {
            throw new \RuntimeException("Cannot reach Ollama at " . OLLAMA_URL . " ($err). Is Ollama running?");
        }
        $data = json_decode($res, true);
        if ($code !== 200 || !isset($data['message']['content'])) {
            $msg = $data['error'] ?? "HTTP $code";
            throw new \RuntimeException("Ollama error: $msg (model '" . OLLAMA_MODEL . "' pulled?)");
        }
        return $data['message']['content'];
    }

    /** Decode JSON from model output, tolerating stray text around it. */
    public static function parseJson(string $text): ?array
    {
        $d = json_decode($text, true);
        if (is_array($d)) return $d;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $d = json_decode($m[0], true);
            if (is_array($d)) return $d;
        }
        return null;
    }
}
