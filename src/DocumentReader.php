<?php
namespace App;

use DOMDocument;
use DOMXPath;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use ZipArchive;

/**
 * Extracts text, sections, tables, and embedded images from Word and text documents:
 * .docx, .doc, .odt, .rtf, .txt, .md
 */
class DocumentReader
{
    /**
     * @return array{
     *   doc_format: string,
     *   section_count: int,
     *   sections: array<int, array{section:int, title:string, text:string}>,
     *   full_text: string,
     *   tables: array<int, array<string, mixed>>,
     *   images: array<int, array<string, mixed>>
     * }
     */
    public static function extract(string $path, string $ext, string $imageOutputDir): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Document file cannot be read.');
        }

        if (!is_dir($imageOutputDir)) {
            @mkdir($imageOutputDir, 0775, true);
        }

        $ext = strtolower($ext);
        return match ($ext) {
            'docx'        => self::readDocx($path, $imageOutputDir),
            'odt'         => self::readOdt($path, $imageOutputDir),
            'doc'         => self::readDoc($path, $imageOutputDir),
            'rtf'         => self::readRtf($path),
            'txt', 'md'   => self::readPlainText($path, $ext),
            default       => throw new \RuntimeException("Unsupported document format: .$ext"),
        };
    }

    private static function readDocx(string $path, string $imageOutputDir): array
    {
        $sections = [];
        $tables = [];
        $images = [];
        $paragraphs = [];

        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path) === true) {
                $docXml = $zip->getFromName('word/document.xml');
                if (is_string($docXml) && $docXml !== '') {
                    [$paragraphs, $tables] = self::parseDocxXml($docXml);
                }

                // Also extract embedded media/images (diagrams, charts, screenshots)
                $seen = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (!preg_match('#^word/media/.*\.(png|jpe?g|gif|webp)$#i', $name, $m)) {
                        continue;
                    }
                    $bytes = $zip->getFromName($name);
                    if (!is_string($bytes) || $bytes === '') {
                        continue;
                    }
                    $hash = sha1($bytes);
                    if (isset($seen[$hash])) {
                        continue;
                    }
                    $seen[$hash] = true;

                    $imgExt = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $filename = 'docx_img_' . (count($images) + 1) . '.' . $imgExt;
                    $dest = rtrim($imageOutputDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
                    if (file_put_contents($dest, $bytes) !== false) {
                        $info = @getimagesize($dest);
                        if (is_array($info) && ($info[0] < 24 || $info[1] < 24)) {
                            @unlink($dest);
                            continue;
                        }
                        $images[] = [
                            'path'     => $dest,
                            'filename' => $filename,
                            'page'     => 1,
                            'width'    => is_array($info) ? (int)$info[0] : 0,
                            'height'   => is_array($info) ? (int)$info[1] : 0,
                            'mime'     => $imgExt === 'jpg' ? 'image/jpeg' : 'image/' . $imgExt,
                            'source'   => 'docx_media',
                        ];
                    }
                }
                $zip->close();
            }
        }

        // Fallback to PhpOffice\PhpWord if Zip XML yielded nothing
        if (empty($paragraphs) && class_exists(WordIOFactory::class)) {
            try {
                $phpWord = WordIOFactory::load($path, 'Word2007');
                foreach ($phpWord->getSections() as $sec) {
                    foreach ($sec->getElements() as $el) {
                        $txt = self::extractPhpWordElementText($el);
                        if ($txt !== '') {
                            $paragraphs[] = $txt;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Keep empty check below
            }
        }

        $fullText = trim(implode("\n\n", $paragraphs));
        if ($fullText === '' && empty($tables) && empty($images)) {
            throw new \RuntimeException('No readable text, tables, or images found in the .docx document.');
        }

        $sections = self::chunkTextIntoSections($fullText !== '' ? $fullText : '(Visual/table document)');

        return [
            'doc_format'    => 'docx',
            'section_count' => count($sections),
            'sections'      => $sections,
            'full_text'     => $fullText,
            'tables'        => $tables,
            'images'        => $images,
        ];
    }

    private static function parseDocxXml(string $xml): array
    {
        $safeXml = preg_replace('/&(?!amp;|lt;|gt;|quot;|apos;|#\d+;|#x[0-9a-fA-F]+;)/', '&amp;', $xml) ?? $xml;
        $dom = new DOMDocument();
        @$dom->loadXML($safeXml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_RECOVER);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $paragraphs = [];
        $tables = [];

        $bodyNodes = $xp->query('/w:document/w:body/*');
        if ($bodyNodes) {
            foreach ($bodyNodes as $node) {
                if ($node->localName === 'p') {
                    $tNodes = $xp->query('.//w:t', $node);
                    $line = '';
                    if ($tNodes) {
                        foreach ($tNodes as $t) {
                            $line .= $t->nodeValue;
                        }
                    }
                    $line = trim($line);
                    if ($line !== '') {
                        $paragraphs[] = $line;
                    }
                } elseif ($node->localName === 'tbl') {
                    $rawRows = [];
                    $trNodes = $xp->query('./w:tr', $node);
                    if ($trNodes) {
                        foreach ($trNodes as $tr) {
                            $rowVals = [];
                            $tcNodes = $xp->query('./w:tc', $tr);
                            if ($tcNodes) {
                                foreach ($tcNodes as $tc) {
                                    $cellParts = [];
                                    $pNodes = $xp->query('.//w:p', $tc);
                                    if ($pNodes) {
                                        foreach ($pNodes as $p) {
                                            $tNodes = $xp->query('.//w:t', $p);
                                            $pTxt = '';
                                            if ($tNodes) {
                                                foreach ($tNodes as $t) {
                                                    $pTxt .= $t->nodeValue;
                                                }
                                            }
                                            if (trim($pTxt) !== '') {
                                                $cellParts[] = trim($pTxt);
                                            }
                                        }
                                    }
                                    $rowVals[] = implode(' ', $cellParts);
                                }
                            }
                            if (count(array_filter($rowVals, fn($v) => $v !== '')) > 0) {
                                $rawRows[] = $rowVals;
                            }
                        }
                    }
                    if (count($rawRows) >= 2) {
                        $headers = array_map(
                            fn($h, $i) => $h !== '' ? $h : 'Column_' . ($i + 1),
                            $rawRows[0],
                            array_keys($rawRows[0])
                        );
                        $rows = [];
                        for ($r = 1; $r < count($rawRows); $r++) {
                            $assoc = [];
                            foreach ($headers as $j => $h) {
                                $assoc[$h] = $rawRows[$r][$j] ?? null;
                            }
                            $rows[] = $assoc;
                        }
                        $tables[] = [
                            'section' => count($tables) + 1,
                            'columns' => $headers,
                            'rows'    => $rows,
                        ];
                        $paragraphs[] = '[Table ' . count($tables) . '] ' . implode(' | ', $headers);
                    }
                }
            }
        }

        return [$paragraphs, $tables];
    }

    private static function extractPhpWordElementText($el): string
    {
        if (method_exists($el, 'getText')) {
            $t = $el->getText();
            return is_string($t) ? trim($t) : '';
        }
        if (method_exists($el, 'getElements')) {
            $parts = [];
            foreach ($el->getElements() as $child) {
                $ct = self::extractPhpWordElementText($child);
                if ($ct !== '') {
                    $parts[] = $ct;
                }
            }
            return trim(implode(' ', $parts));
        }
        return '';
    }

    private static function readOdt(string $path, string $imageOutputDir): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('ZipArchive extension is required to read .odt files.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Cannot open .odt archive.');
        }

        $xml = $zip->getFromName('content.xml');
        $images = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^Pictures/.*\.(png|jpe?g|gif|webp)$#i', $name, $m)) {
                $bytes = $zip->getFromName($name);
                if (is_string($bytes) && $bytes !== '') {
                    $imgExt = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $filename = 'odt_img_' . (count($images) + 1) . '.' . $imgExt;
                    $dest = rtrim($imageOutputDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
                    if (file_put_contents($dest, $bytes) !== false) {
                        $info = @getimagesize($dest);
                        $images[] = [
                            'path'     => $dest,
                            'filename' => $filename,
                            'page'     => 1,
                            'width'    => is_array($info) ? (int)$info[0] : 0,
                            'height'   => is_array($info) ? (int)$info[1] : 0,
                            'mime'     => $imgExt === 'jpg' ? 'image/jpeg' : 'image/' . $imgExt,
                            'source'   => 'odt_media',
                        ];
                    }
                }
            }
        }
        $zip->close();

        $text = '';
        if (is_string($xml) && $xml !== '') {
            $xmlWithBreaks = str_replace(['</text:p>', '</text:h>'], ["\n", "\n\n"], $xml);
            $text = trim(html_entity_decode(strip_tags($xmlWithBreaks), ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        }

        $sections = self::chunkTextIntoSections($text !== '' ? $text : '(OpenDocument text)');
        return [
            'doc_format'    => 'odt',
            'section_count' => count($sections),
            'sections'      => $sections,
            'full_text'     => $text,
            'tables'        => [],
            'images'        => $images,
        ];
    }

    private static function readDoc(string $path, string $imageOutputDir): array
    {
        if (class_exists(WordIOFactory::class)) {
            try {
                $phpWord = WordIOFactory::load($path, 'MsDoc');
                $parts = [];
                foreach ($phpWord->getSections() as $sec) {
                    foreach ($sec->getElements() as $el) {
                        $t = self::extractPhpWordElementText($el);
                        if ($t !== '') {
                            $parts[] = $t;
                        }
                    }
                }
                $text = trim(implode("\n\n", $parts));
                if ($text !== '') {
                    $sections = self::chunkTextIntoSections($text);
                    return [
                        'doc_format'    => 'doc',
                        'section_count' => count($sections),
                        'sections'      => $sections,
                        'full_text'     => $text,
                        'tables'        => [],
                        'images'        => [],
                    ];
                }
            } catch (\Throwable $e) {
                // Fall back to binary text scan below
            }
        }

        // Best-effort readable ASCII/UTF-8 text extraction for simple .doc files
        $raw = file_get_contents($path) ?: '';
        if (preg_match_all('/[\x20-\x7E\r\n\t]{12,}/', $raw, $m)) {
            $filtered = array_filter($m[0], fn($s) => preg_match('/[A-Za-z]{3,}/', $s) === 1);
            $text = trim(implode("\n", $filtered));
            if ($text !== '') {
                $sections = self::chunkTextIntoSections($text);
                return [
                    'doc_format'    => 'doc',
                    'section_count' => count($sections),
                    'sections'      => $sections,
                    'full_text'     => $text,
                    'tables'        => [],
                    'images'        => [],
                ];
            }
        }

        throw new \RuntimeException('Unable to parse legacy .doc binary file. Please save as .docx or .pdf and re-upload.');
    }

    private static function readRtf(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new \RuntimeException('RTF document is empty.');
        }
        $text = preg_replace('/\{\\\\[^{}]*\}/', '', $raw) ?? $raw;
        $text = str_replace(['\\par', '\\line'], "\n", $text);
        $text = preg_replace('/\\\\[a-zA-Z]+-?\d*\s?/', '', $text) ?? $text;
        $text = str_replace(['{', '}'], '', $text);
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);

        if ($text === '') {
            throw new \RuntimeException('No readable text found in RTF document.');
        }

        $sections = self::chunkTextIntoSections($text);
        return [
            'doc_format'    => 'rtf',
            'section_count' => count($sections),
            'sections'      => $sections,
            'full_text'     => $text,
            'tables'        => [],
            'images'        => [],
        ];
    }

    private static function readPlainText(string $path, string $ext): array
    {
        $text = file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException('Cannot read text file.');
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            throw new \RuntimeException('Document is empty.');
        }

        $sections = self::chunkTextIntoSections($text);
        return [
            'doc_format'    => $ext,
            'section_count' => count($sections),
            'sections'      => $sections,
            'full_text'     => $text,
            'tables'        => [],
            'images'        => [],
        ];
    }

    private static function chunkTextIntoSections(string $text): array
    {
        // Split by Markdown headings if present, otherwise by ~1500 char blocks
        if (preg_match('/^#{1,3}\s+/m', $text)) {
            $parts = preg_split('/(?=^#{1,3}\s+)/m', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
            $sections = [];
            foreach ($parts as $idx => $part) {
                $lines = explode("\n", trim($part), 2);
                $title = trim(ltrim($lines[0], "# \t"));
                $sections[] = [
                    'section' => $idx + 1,
                    'title'   => $title !== '' ? $title : 'Section ' . ($idx + 1),
                    'text'    => trim($part),
                ];
            }
            return $sections;
        }

        $paras = preg_split("/\n{2,}/", $text) ?: [$text];
        $sections = [];
        $buf = '';
        $idx = 1;
        foreach ($paras as $p) {
            if ($buf !== '' && mb_strlen($buf . "\n\n" . $p) > 1600) {
                $firstLine = strtok($buf, "\n") ?: "Section $idx";
                $sections[] = [
                    'section' => $idx,
                    'title'   => mb_substr(trim((string)$firstLine), 0, 50),
                    'text'    => trim($buf),
                ];
                $idx++;
                $buf = $p;
            } else {
                $buf = $buf === '' ? $p : ($buf . "\n\n" . $p);
            }
        }
        if ($buf !== '') {
            $firstLine = strtok($buf, "\n") ?: "Section $idx";
            $sections[] = [
                'section' => $idx,
                'title'   => mb_substr(trim((string)$firstLine), 0, 50),
                'text'    => trim($buf),
            ];
        }
        return $sections;
    }
}
