<?php
namespace App;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Extracts text and metadata from PDF files using smalot/pdfparser
 * with optional pdftotext fallback.
 */
class PdfReader
{
    /**
     * Extract per-page text, full text, and metadata from a PDF file.
     *
     * @return array{
     *   page_count: int,
     *   pages: array<int, array{page:int, text:string, char_count:int}>,
     *   full_text: string,
     *   metadata: array<string, mixed>,
     *   is_scanned_likely: bool
     * }
     */
    public static function extract(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('PDF file cannot be read.');
        }

        $pages = [];
        $metadata = [];
        $parseError = null;

        if (class_exists(Parser::class)) {
            try {
                $config = new Config();
                $config->setIgnoreEncryption(true);
                $parser = new Parser([], $config);
                $pdf = $parser->parseFile($path);

                $details = $pdf->getDetails();
                if (is_array($details)) {
                    foreach ($details as $k => $v) {
                        if (is_scalar($v)) {
                            $metadata[(string)$k] = (string)$v;
                        }
                    }
                }

                $pdfPages = $pdf->getPages();
                foreach ($pdfPages as $index => $page) {
                    $text = self::normalizeText($page->getText());
                    $pages[] = [
                        'page'       => $index + 1,
                        'text'       => $text,
                        'char_count' => mb_strlen($text),
                    ];
                }
            } catch (\Throwable $e) {
                $parseError = $e->getMessage();
            }
        }

        // Fallback to pdftotext CLI if parser failed or extracted nothing
        $totalChars = array_sum(array_column($pages, 'char_count'));
        if ((empty($pages) || $totalChars === 0) && self::hasPdftotext()) {
            $cliPages = self::extractWithPdftotext($path);
            if (!empty($cliPages)) {
                $pages = $cliPages;
                $totalChars = array_sum(array_column($pages, 'char_count'));
            }
        }

        if (empty($pages) && $parseError !== null) {
            // Do not fail completely for image-only/compressed PDFs; return single placeholder page
            $pages[] = [
                'page'       => 1,
                'text'       => '',
                'char_count' => 0,
            ];
            $metadata['parser_warning'] = $parseError;
        }

        $pageCount = count($pages);
        $avgChars = $pageCount > 0 ? ($totalChars / $pageCount) : 0;

        $chunks = [];
        foreach ($pages as $p) {
            if ($p['text'] !== '') {
                $chunks[] = "--- Page {$p['page']} ---\n" . $p['text'];
            }
        }

        return [
            'page_count'        => $pageCount,
            'pages'             => $pages,
            'full_text'         => implode("\n\n", $chunks),
            'metadata'          => $metadata,
            'is_scanned_likely' => $avgChars < 40,
        ];
    }

    private static function normalizeText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    private static function hasPdftotext(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where pdftotext 2>nul' : 'command -v pdftotext 2>/dev/null';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        return $code === 0 && !empty($out);
    }

    private static function extractWithPdftotext(string $path): array
    {
        $escaped = escapeshellarg($path);
        $out = [];
        $code = 1;
        @exec("pdftotext -enc UTF-8 $escaped - 2>nul", $out, $code);
        if ($code !== 0 || empty($out)) {
            return [];
        }
        $raw = implode("\n", $out);
        $split = explode("\f", $raw);
        $pages = [];
        foreach ($split as $i => $chunk) {
            $clean = self::normalizeText($chunk);
            if ($clean === '' && $i === count($split) - 1 && $i > 0) {
                continue;
            }
            $pages[] = [
                'page'       => $i + 1,
                'text'       => $clean,
                'char_count' => mb_strlen($clean),
            ];
        }
        return $pages;
    }
}
