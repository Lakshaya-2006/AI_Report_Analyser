<?php
namespace App;

use thiagoalessio\TesseractOCR\TesseractOCR;

/**
 * Reads text inside images using Tesseract OCR (when binary is installed)
 * with automatic fallback to Gemini Vision OCR.
 */
class OCRProcessor
{
    /**
     * Extract text from a single image file.
     *
     * @return array{text: string, engine: string, error: ?string}
     */
    public static function extractText(string $imagePath, bool $allowGeminiFallback = true): array
    {
        if (!is_file($imagePath) || !is_readable($imagePath)) {
            return ['text' => '', 'engine' => 'none', 'error' => 'Image file not found.'];
        }

        $tesseractBin = self::findTesseractBinary();
        if ($tesseractBin !== null && class_exists(TesseractOCR::class)) {
            try {
                $ocr = new TesseractOCR($imagePath);
                $ocr->executable($tesseractBin);
                $text = trim((string)$ocr->run());
                if ($text !== '') {
                    return ['text' => $text, 'engine' => 'tesseract', 'error' => null];
                }
            } catch (\Throwable $e) {
                // Fall back to Gemini Vision OCR if Tesseract fails
            }
        }

        if ($allowGeminiFallback && defined('GEMINI_API_KEY') && GEMINI_API_KEY !== '') {
            try {
                $text = trim(GeminiClient::ocrImage($imagePath));
                return ['text' => $text, 'engine' => 'gemini', 'error' => null];
            } catch (\Throwable $e) {
                return ['text' => '', 'engine' => 'none', 'error' => $e->getMessage()];
            }
        }

        return ['text' => '', 'engine' => 'none', 'error' => 'No OCR engine available.'];
    }

    /**
     * Process a batch of extracted image records, attaching 'ocr_text' and 'ocr_engine'.
     *
     * @param array<int, array<string, mixed>> $images
     * @return array<int, array<string, mixed>>
     */
    public static function processImages(array $images, int $maxGeminiOcr = 6): array
    {
        $hasTesseract = self::findTesseractBinary() !== null;
        $geminiCount = 0;

        foreach ($images as &$img) {
            $path = $img['path'] ?? '';
            $allowGemini = !$hasTesseract && ($geminiCount < $maxGeminiOcr);
            $res = self::extractText($path, $allowGemini);
            if ($res['engine'] === 'gemini') {
                $geminiCount++;
            }
            $img['ocr_text'] = $res['text'];
            $img['ocr_engine'] = $res['engine'];
            if ($res['error'] !== null) {
                $img['ocr_error'] = $res['error'];
            }
        }
        unset($img);

        return $images;
    }

    public static function findTesseractBinary(): ?string
    {
        if (function_exists('exec')) {
            $cmd = PHP_OS_FAMILY === 'Windows' ? 'where tesseract 2>nul' : 'command -v tesseract 2>/dev/null';
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            if ($code === 0 && !empty($out[0])) {
                return trim($out[0]);
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $candidates = [
                'C:\\Program Files\\Tesseract-OCR\\tesseract.exe',
                'C:\\Program Files (x86)\\Tesseract-OCR\\tesseract.exe',
            ];
            foreach ($candidates as $c) {
                if (is_file($c)) {
                    return $c;
                }
            }
        }

        return null;
    }
}
