<?php
namespace App;

/**
 * Module 1: read CSV, Excel, PDF, and PowerPoint files, clean/extract content,
 * detect types / OCR images, and persist per-session datasets and assets.
 */
class Ingest
{
    private const DATE_FORMATS = [
        'Y-m-d', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s',
        'd/m/Y', 'd/m/Y H:i:s', 'd-m-Y',
        'm/d/Y', 'm/d/Y H:i:s', 'Y/m/d',
        'd-M-Y', 'd M Y', 'M d, Y', 'd-M-y', 'd/m/y', 'm/d/y',
    ];

    public static function load(string $path, string $ext, ?string $sid = null): array
    {
        $ext = strtolower($ext);

        if (in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
            $raw = match ($ext) {
                'csv'         => self::readCsv($path),
                'xlsx', 'xls' => self::readExcel($path),
            };
            $ds = self::clean($raw);
            $ds['dataset_type'] = 'tabular';
            $ds['doc_type'] = $ext === 'csv' ? 'csv' : 'excel';
            return $ds;
        }

        if ($ext === 'pdf') {
            return self::loadPdf($path, $sid);
        }

        if (in_array($ext, ['pptx', 'ppt'], true)) {
            return self::loadPowerPoint($path, $ext, $sid);
        }

        if (in_array($ext, ['docx', 'doc', 'odt', 'rtf', 'txt', 'md'], true)) {
            return self::loadDocument($path, $ext, $sid);
        }

        if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp', 'img'], true)) {
            return self::loadImage($path, $ext, $sid);
        }

        throw new \RuntimeException("Unsupported file type: .$ext");
    }

    private static function loadPdf(string $path, ?string $sid): array
    {
        $ext = strtolower($ext);
        $assetDir = self::prepareSessionAssetsDir($sid);
        $maxRender = defined('MAX_PDF_RENDER_PAGES') ? MAX_PDF_RENDER_PAGES : 12;
        $maxOcr = defined('MAX_OCR_IMAGES') ? MAX_OCR_IMAGES : 6;

        $pdfData = PdfReader::extract($path);

        // Save a copy of the source PDF so Gemini multimodal can also inspect vector diagrams natively
        $savedPdf = null;
        $pdfDest = $assetDir . DIRECTORY_SEPARATOR . 'source.pdf';
        if (@copy($path, $pdfDest)) {
            $savedPdf = $pdfDest;
        }

        $images = PdfImageExtractor::extract($path, $assetDir, $maxRender);
        if (!empty($images)) {
            $images = OCRProcessor::processImages($images, $maxOcr);
        }

        $ocrCombined = [];
        $ocrEngine = 'none';
        $ocrCount = 0;
        foreach ($images as $img) {
            if (!empty($img['ocr_text'])) {
                $ocrCount++;
                $ocrEngine = $img['ocr_engine'] ?? $ocrEngine;
                $ocrCombined[] = "[Image on Page {$img['page']} ({$img['filename']})]\n" . $img['ocr_text'];
            }
        }

        $wordCount = str_word_count(strip_tags($pdfData['full_text'] . "\n" . implode("\n", $ocrCombined)));

        return [
            'dataset_type' => 'document',
            'doc_type'     => 'pdf',
            'columns'      => [],
            'types'        => [],
            'rows'         => [],
            'pages'        => $pdfData['pages'],
            'full_text'    => $pdfData['full_text'],
            'metadata'     => $pdfData['metadata'],
            'is_scanned'   => $pdfData['is_scanned_likely'],
            'images'       => $images,
            'ocr_text'     => implode("\n\n", $ocrCombined),
            'source_file'  => $savedPdf,
            'tables'       => [],
            'charts_data'  => [],
            'info'         => [
                'doc_type'       => 'pdf',
                'pages'          => $pdfData['page_count'],
                'images_count'   => count($images),
                'ocr_count'      => $ocrCount,
                'ocr_engine'     => $ocrEngine,
                'word_count'     => $wordCount,
                'is_scanned'     => $pdfData['is_scanned_likely'],
                'has_source_pdf' => $savedPdf !== null,
            ],
        ];
    }

    private static function loadImage(string $path, string $ext, ?string $sid): array
    {
        $assetDir = self::prepareSessionAssetsDir($sid);
        $maxOcr = defined('MAX_OCR_IMAGES') ? MAX_OCR_IMAGES : 6;

        $filename = 'uploaded_image.' . $ext;
        $dest = $assetDir . DIRECTORY_SEPARATOR . $filename;
        if (!@copy($path, $dest)) {
            throw new \RuntimeException('Unable to store uploaded image.');
        }

        $width = 0;
        $height = 0;
        $sizeInfo = @getimagesize($dest);
        if (is_array($sizeInfo)) {
            $width = (int)($sizeInfo[0] ?? 0);
            $height = (int)($sizeInfo[1] ?? 0);
        }

        $images = [[
            'filename' => $filename,
            'path'     => $dest,
            'page'     => 1,
            'width'    => $width,
            'height'   => $height,
            'source'   => 'uploaded_image',
        ]];

        $images = OCRProcessor::processImages($images, $maxOcr);

        $ocrText = trim((string)($images[0]['ocr_text'] ?? ''));
        $ocrEngine = $images[0]['ocr_engine'] ?? 'none';
        $ocrCount = $ocrText !== '' ? 1 : 0;
        $wordCount = $ocrText !== '' ? str_word_count(strip_tags($ocrText)) : 0;

        return [
            'dataset_type' => 'document',
            'doc_type'     => 'image',
            'columns'      => [],
            'types'        => [],
            'rows'         => [],
            'sections'     => [[
                'section' => 1,
                'title'   => 'Uploaded Image',
                'text'    => $ocrText,
            ]],
            'full_text'    => $ocrText,
            'metadata'     => ['width' => $width, 'height' => $height, 'format' => $ext],
            'is_scanned'   => true,
            'images'       => $images,
            'ocr_text'     => $ocrText,
            'source_file'  => $dest,
            'tables'       => [],
            'charts_data'  => [],
            'info'         => [
                'doc_type'     => 'image',
                'sections'     => 1,
                'images_count' => 1,
                'ocr_count'    => $ocrCount,
                'ocr_engine'   => $ocrEngine,
                'word_count'   => $wordCount,
                'tables_count' => 0,
            ],
        ];
    }

    private static function loadPowerPoint(string $path, string $ext, ?string $sid): array
    {
        $ext = strtolower($ext);
        $assetDir = self::prepareSessionAssetsDir($sid);
        $maxOcr = defined('MAX_OCR_IMAGES') ? MAX_OCR_IMAGES : 6;

        $ppt = PptxReader::extract($path, $ext, $assetDir);
        $images = $ppt['images'];
        if (!empty($images)) {
            $images = OCRProcessor::processImages($images, $maxOcr);
        }

        $ocrCombined = [];
        $ocrEngine = 'none';
        $ocrCount = 0;
        foreach ($images as $img) {
            if (!empty($img['ocr_text'])) {
                $ocrCount++;
                $ocrEngine = $img['ocr_engine'] ?? $ocrEngine;
                $ocrCombined[] = "[Image on Slide {$img['page']} ({$img['filename']})]\n" . $img['ocr_text'];
            }
        }

        $wordCount = str_word_count(strip_tags($ppt['full_text'] . "\n" . implode("\n", $ocrCombined)));

        // If the deck contains a clean table, expose first table for optional structured preview
        $firstTable = $ppt['tables'][0] ?? null;

        return [
            'dataset_type' => 'document',
            'doc_type'     => 'powerpoint',
            'columns'      => $firstTable ? $firstTable['columns'] : [],
            'types'        => [],
            'rows'         => $firstTable ? $firstTable['rows'] : [],
            'slides'       => $ppt['slides'],
            'full_text'    => $ppt['full_text'],
            'images'       => $images,
            'ocr_text'     => implode("\n\n", $ocrCombined),
            'source_file'  => null,
            'tables'       => $ppt['tables'],
            'charts_data'  => $ppt['charts'],
            'info'         => [
                'doc_type'     => 'powerpoint',
                'slides'       => $ppt['slide_count'],
                'images_count' => count($images),
                'tables_count' => count($ppt['tables']),
                'charts_count' => count($ppt['charts']),
                'ocr_count'    => $ocrCount,
                'ocr_engine'   => $ocrEngine,
                'word_count'   => $wordCount,
            ],
        ];
    }

    private static function loadDocument(string $path, string $ext, ?string $sid): array
    {
        $ext = strtolower($ext);
        $assetDir = self::prepareSessionAssetsDir($sid);
        $maxOcr = defined('MAX_OCR_IMAGES') ? MAX_OCR_IMAGES : 6;

        $doc = DocumentReader::extract($path, $ext, $assetDir);
        $images = $doc['images'];
        if (!empty($images)) {
            $images = OCRProcessor::processImages($images, $maxOcr);
        }

        $ocrCombined = [];
        $ocrEngine = 'none';
        $ocrCount = 0;
        foreach ($images as $img) {
            if (!empty($img['ocr_text'])) {
                $ocrCount++;
                $ocrEngine = $img['ocr_engine'] ?? $ocrEngine;
                $ocrCombined[] = "[Image ({$img['filename']})]\n" . $img['ocr_text'];
            }
        }

        $wordCount = str_word_count(strip_tags($doc['full_text'] . "\n" . implode("\n", $ocrCombined)));
        $firstTable = $doc['tables'][0] ?? null;

        return [
            'dataset_type' => 'document',
            'doc_type'     => $doc['doc_format'],
            'columns'      => $firstTable ? $firstTable['columns'] : [],
            'types'        => [],
            'rows'         => $firstTable ? $firstTable['rows'] : [],
            'sections'     => $doc['sections'],
            'full_text'    => $doc['full_text'],
            'images'       => $images,
            'ocr_text'     => implode("\n\n", $ocrCombined),
            'source_file'  => null,
            'tables'       => $doc['tables'],
            'charts_data'  => [],
            'info'         => [
                'doc_type'     => $doc['doc_format'],
                'sections'     => $doc['section_count'],
                'images_count' => count($images),
                'tables_count' => count($doc['tables']),
                'ocr_count'    => $ocrCount,
                'ocr_engine'   => $ocrEngine,
                'word_count'   => $wordCount,
            ],
        ];
    }

    public static function sessionAssetsDir(?string $sid): string
    {
        $safeSid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$sid) ?: 'default';
        return STORAGE_DIR . DIRECTORY_SEPARATOR . 'sessions' . DIRECTORY_SEPARATOR . $safeSid;
    }

    private static function prepareSessionAssetsDir(?string $sid): string
    {
        $dir = self::sessionAssetsDir($sid);
        if (is_dir($dir)) {
            $files = glob($dir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($files as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        } else {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    private static function readCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        if (!$fh) throw new \RuntimeException('Cannot open CSV file.');
        $first = fgets($fh);
        if ($first === false) {
            fclose($fh);
            return [];
        }
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        rewind($fh);
        $delims = [
            ','  => substr_count($first, ','),
            ';'  => substr_count($first, ';'),
            "\t" => substr_count($first, "\t"),
            '|'  => substr_count($first, '|'),
        ];
        arsort($delims);
        $delim = array_key_first($delims);

        $rows = [];
        while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            $rows[] = array_map(fn($v) => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? mb_convert_encoding($v, 'UTF-8', 'Windows-1252') : $v, $r);
        }
        fclose($fh);
        if ($rows && isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$rows[0][0]); // strip BOM
        }
        return $rows;
    }

    private static function readExcel(string $path): array
    {
        if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
            throw new \RuntimeException('PhpSpreadsheet not installed. Run: composer install');
        }
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $rows = [];
        foreach ($sheet->getRowIterator() as $row) {
            $it = $row->getCellIterator();
            $it->setIterateOnlyExistingCells(false);
            $r = [];
            foreach ($it as $cell) {
                try {
                    $v = $cell->getCalculatedValue();
                } catch (\Throwable $e) {
                    $v = $cell->getValue();
                }
                if (is_numeric($v) && \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell)) {
                    $v = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d');
                }
                $r[] = $v;
            }
            $rows[] = $r;
        }
        return $rows;
    }

    private static function clean(array $raw): array
    {
        $totalRaw = count($raw);
        // drop fully empty rows
        $raw = array_values(array_filter($raw, fn($r) => count(array_filter($r, fn($v) => trim((string)$v) !== '')) > 0));
        $blankRows = max(0, $totalRaw - count($raw));
        if (count($raw) < 2) throw new \RuntimeException('File needs a header row and at least one data row.');

        // trim trailing completely empty columns (common in Excel exports)
        $maxCols = max(array_map('count', $raw));
        while ($maxCols > 1) {
            $colEmpty = true;
            foreach ($raw as $r) {
                if (trim((string)($r[$maxCols - 1] ?? '')) !== '') { $colEmpty = false; break; }
            }
            if (!$colEmpty) break;
            $maxCols--;
        }

        // headers: trim, fill blanks, make unique
        $headers = [];
        for ($i = 0; $i < $maxCols; $i++) {
            $h = trim((string)($raw[0][$i] ?? ''));
            if ($h === '') $h = 'Column_' . ($i + 1);
            $base = $h; $n = 2;
            while (in_array($h, $headers, true)) $h = $base . '_' . $n++;
            $headers[] = $h;
        }

        $rows = [];
        $missing = 0;
        for ($i = 1; $i < count($raw); $i++) {
            $row = [];
            foreach ($headers as $j => $h) {
                $v = $raw[$i][$j] ?? null;
                if (is_string($v)) $v = trim($v);
                if ($v === '' || $v === null) { $v = null; $missing++; }
                $row[$h] = $v;
            }
            $rows[] = $row;
        }

        // detect types and convert
        $types = [];
        foreach ($headers as $h) $types[$h] = self::detectType(array_column($rows, $h));
        $inconsistencies = 0;
        foreach ($rows as &$row) {
            foreach ($headers as $h) {
                $v = $row[$h];
                if ($v === null) continue;
                if ($types[$h] === 'number') {
                    $converted = self::toNumber($v);
                    if ($converted === null) { $inconsistencies++; $missing++; }
                    $row[$h] = $converted;
                } elseif ($types[$h] === 'date') {
                    $converted = self::toDate($v);
                    if ($converted === null) { $inconsistencies++; $missing++; }
                    $row[$h] = $converted;
                } else {
                    $row[$h] = (string)$v;
                }
            }
        }
        unset($row);

        // remove duplicate rows
        $seen = []; $unique = []; $dups = 0;
        foreach ($rows as $row) {
            $k = md5(json_encode($row));
            if (isset($seen[$k])) { $dups++; continue; }
            $seen[$k] = true;
            $unique[] = $row;
        }

        return [
            'columns' => $headers,
            'types'   => $types,
            'rows'    => $unique,
            'info'    => [
                'rows'                 => count($unique),
                'columns'              => count($headers),
                'duplicates_removed'   => $dups,
                'missing_cells'        => $missing,
                'blank_rows_removed'   => $blankRows,
                'type_inconsistencies' => $inconsistencies,
            ],
        ];
    }

    public static function toNumber($v): ?float
    {
        if (is_int($v) || is_float($v)) return (float)$v;
        $s = preg_replace('/[₹$€£¥,\s%]/u', '', (string)$v);
        if (preg_match('/^\((.*)\)$/', $s, $m)) $s = '-' . $m[1];   // (123) => -123
        return is_numeric($s) ? (float)$s : null;
    }

    public static function toDate($v): ?string
    {
        if ($v instanceof \DateTimeInterface) return $v->format('Y-m-d');
        $s = trim((string)$v);
        if ($s === '' || is_numeric($s)) return null;
        foreach (self::DATE_FORMATS as $f) {
            $d = \DateTime::createFromFormat('!' . $f, $s);
            $err = \DateTime::getLastErrors();
            if ($d && (!$err || ($err['warning_count'] == 0 && $err['error_count'] == 0))) return $d->format('Y-m-d');
        }
        return null;
    }

    private static function detectType(array $values): string
    {
        $vals = array_values(array_filter($values, fn($v) => $v !== null));
        if (!$vals) return 'text';
        $sample = array_slice($vals, 0, 300);
        $n = count($sample);
        $num = $date = 0;
        foreach ($sample as $v) {
            if (self::toNumber($v) !== null) $num++;
            if (!is_numeric($v) && self::toDate($v) !== null) $date++;
        }
        if ($date / $n >= 0.9) return 'date';
        if ($num / $n >= 0.9)  return 'number';
        return 'text';
    }

    /** Compact description of the dataset for the LLM prompt. */
    public static function schema(array $ds): array
    {
        $out = [];
        foreach ($ds['columns'] as $c) {
            $vals = array_values(array_filter(array_column($ds['rows'], $c), fn($v) => $v !== null));
            $entry = ['name' => $c, 'type' => $ds['types'][$c]];
            if ($ds['types'][$c] === 'number' && $vals) {
                $entry['min'] = min($vals); $entry['max'] = max($vals);
            } elseif ($ds['types'][$c] === 'date' && $vals) {
                $entry['min'] = min($vals); $entry['max'] = max($vals);
            } else {
                $distinct = array_values(array_unique($vals));
                $entry['distinct'] = count($distinct);
                $entry['examples'] = array_slice($distinct, 0, 8);
            }
            $out[] = $entry;
        }
        return $out;
    }

    // ---- storage of the dataset between requests (one file per session) ----
    public static function save(string $sid, array $ds): void
    {
        if (!is_dir(STORAGE_DIR)) {
            if (!mkdir(STORAGE_DIR, 0775, true) && !is_dir(STORAGE_DIR)) {
                throw new \RuntimeException(
                    'Cannot create storage directory. Check hosting permissions.'
                );
            }
        }

        if (!is_writable(STORAGE_DIR)) {
            throw new \RuntimeException(
                'Storage directory is not writable. Check hosting permissions.'
            );
        }

        $safeSid = preg_replace('/[^a-zA-Z0-9_-]/', '', $sid) ?: 'default';
        $file = STORAGE_DIR . '/' . $safeSid . '.json';

        $json = json_encode($ds, JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new \RuntimeException('Could not encode dataset as JSON.');
        }

        if (file_put_contents($file, $json, LOCK_EX) === false) {
            throw new \RuntimeException(
                'Could not save dataset. Check storage directory permissions.'
            );
        }
    }

    public static function restore(string $sid): ?array
    {
        $safeSid = preg_replace('/[^a-zA-Z0-9_-]/', '', $sid) ?: 'default';
        $file = STORAGE_DIR . '/' . $safeSid . '.json';

        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        $json = file_get_contents($file);

        if ($json === false || $json === '') {
            return null;
        }

        $ds = json_decode($json, true);

        if (!is_array($ds) || (!isset($ds['columns'], $ds['rows'], $ds['types']) && !isset($ds['dataset_type']))) {
            throw new \RuntimeException('Saved dataset is invalid or corrupted.');
        }

        return $ds;
    }
}
