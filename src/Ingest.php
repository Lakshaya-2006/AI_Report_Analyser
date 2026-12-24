<?php
namespace App;

/**
 * Module 1: read CSV / Excel, clean it, detect column types.
 * Returns a "dataset": ['columns'=>[], 'types'=>[col=>type], 'rows'=>[[col=>val]], 'info'=>[]]
 */
class Ingest
{
    private const DATE_FORMATS = [
        'Y-m-d', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s',
        'd/m/Y', 'd/m/Y H:i:s', 'd-m-Y',
        'm/d/Y', 'm/d/Y H:i:s', 'Y/m/d',
        'd-M-Y', 'd M Y', 'M d, Y', 'd-M-y', 'd/m/y', 'm/d/y',
    ];

    public static function load(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        $raw = match ($ext) {
            'csv'        => self::readCsv($path),
            'xlsx', 'xls' => self::readExcel($path),
            default      => throw new \RuntimeException("Unsupported file type: .$ext"),
        };
        return self::clean($raw);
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
                'rows'               => count($unique),
                'columns'            => count($headers),
                'duplicates_removed' => $dups,
                'missing_cells'      => $missing,
                'blank_rows_removed' => $blankRows,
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

    if (!is_array($ds) || !isset($ds['columns'], $ds['rows'], $ds['types'])) {
        throw new \RuntimeException('Saved dataset is invalid or corrupted.');
    }

    return $ds;
}
}
