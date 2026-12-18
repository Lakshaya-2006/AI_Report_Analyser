<?php
namespace App;

/**
 * Executes a JSON "query plan" (produced by the LLM) against the dataset.
 * All numbers come from here, never from the LLM.
 *
 * Plan keys: intent, filters[], group_by[], time_grain, metrics[], columns[], sort{}, limit, chart, title
 */
class QueryEngine
{
    private array $columns;
    private array $types;
    private array $rows;
    public array $warnings = [];

    public function __construct(array $dataset)
    {
        $this->columns = $dataset['columns'];
        $this->types   = $dataset['types'];
        $this->rows    = $dataset['rows'];
    }

    /** @return array{columns:array, rows:array, total_rows:int, group_cols:array, metric_cols:array, grain:?string} */
    public function run(array $plan): array
    {
        $rows = $this->rows;

        // 1. filters
        foreach (($plan['filters'] ?? []) as $f) {
            $rows = $this->applyFilter($rows, $f);
        }

        $groupBy = array_map(fn($c) => $this->resolveColumn($c), (array)($plan['group_by'] ?? []));
        $metrics = $this->normaliseMetrics($plan['metrics'] ?? []);
        $grain   = in_array(($plan['time_grain'] ?? null), ['day', 'month', 'quarter', 'year'], true) ? $plan['time_grain'] : 'month';

        if ($metrics) {
            [$cols, $out] = $this->aggregate($rows, $groupBy, $metrics, $grain);
        } else {
            // plain listing (filtered / sorted records)
            $cols = !empty($plan['columns'])
                ? array_values(array_unique(array_map(fn($c) => $this->resolveColumn($c), (array)$plan['columns'])))
                : $this->columns;
            $out = $rows;
            $groupBy = [];
        }

        // 2. sort
        $sort = $plan['sort'] ?? null;
        $sortBy = null; $order = 'desc';
        if (is_array($sort) && !empty($sort['by'])) {
            $sortPool = $metrics ? $cols : $this->columns;
            $sortBy = $this->resolveSortColumn($sort['by'], $sortPool);
            $order  = strtolower($sort['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        } elseif ($groupBy && ($this->types[$groupBy[0]] ?? '') === 'date') {
            $sortBy = $groupBy[0]; $order = 'asc';           // time series: chronological
        }
        if ($sortBy !== null) {
            usort($out, function ($a, $b) use ($sortBy, $order) {
                $x = $a[$sortBy] ?? null; $y = $b[$sortBy] ?? null;
                if ($x === $y) return 0;
                if ($x === null) return 1;
                if ($y === null) return -1;
                $c = (is_numeric($x) && is_numeric($y)) ? $x <=> $y : strcmp((string)$x, (string)$y);
                return $order === 'asc' ? $c : -$c;
            });
        }

        if (!$metrics) {
            $out = array_map(fn($r) => array_intersect_key($r, array_flip($cols)), $out);
        }

        $total = count($out);

        // 3. limit
        $limit = (int)($plan['limit'] ?? 0);
        if ($limit > 0) $out = array_slice($out, 0, $limit);

        return [
            'columns'     => $cols,
            'rows'        => array_values($out),
            'total_rows'  => $total,
            'group_cols'  => $groupBy,
            'metric_cols' => array_map(fn($m) => $m['alias'], $metrics),
            'grain'       => $grain,
        ];
    }

    // ---------------------------------------------------------------- filters
    private function applyFilter(array $rows, array $f): array
    {
        $col  = $this->resolveColumn($f['column'] ?? '');
        $op   = strtolower(trim($f['op'] ?? '=='));
        $op   = ['=' => '==', 'eq' => '==', 'equals' => '==', 'ne' => '!=', '<>' => '!=', 'gt' => '>', 'gte' => '>=',
                 'lt' => '<', 'lte' => '<=', 'like' => 'contains', 'not_in' => 'not in'][$op] ?? $op;
        $type = $this->types[$col];
        $val  = $f['value'] ?? null;

        $cast = function ($v) use ($type) {
            if ($v === null) return null;
            if ($type === 'number') return Ingest::toNumber($v);
            if ($type === 'date')   return Ingest::toDate($v) ?? (string)$v;
            return mb_strtolower(trim((string)$v));
        };

        $list = [];
        if (in_array($op, ['in', 'not in', 'between'], true)) {
            $list = array_map($cast, (array)$val);
        } else {
            $val = $cast(is_array($val) ? ($val[0] ?? null) : $val);
        }

        return array_values(array_filter($rows, function ($r) use ($col, $op, $val, $list, $type) {
            $v = $r[$col] ?? null;
            if ($op === 'is_null') return $v === null;
            if ($op === 'not_null') return $v !== null;
            if ($v === null) return false;
            if ($type === 'date' && in_array($op, ['==', '!='], true) && is_string($val) && preg_match('/^\d{4}(-\d{2})?$/', $val)) {
                $match = str_starts_with((string)$v, $val);
                return $op === '==' ? $match : !$match;
            }
            $v = ($type === 'text') ? mb_strtolower((string)$v) : $v;
            return match ($op) {
                '=='       => $v == $val,
                '!='       => $v != $val,
                '>'        => $v > $val,
                '>='       => $v >= $val,
                '<'        => $v < $val,
                '<='       => $v <= $val,
                'contains' => $val !== null && str_contains((string)$v, (string)$val),
                'in'       => in_array($v, $list, false),
                'not in'   => !in_array($v, $list, false),
                'between'  => count($list) >= 2 && $v >= $list[0] && $v <= $list[1],
                default    => throw new \InvalidArgumentException("Unsupported filter operator '$op'."),
            };
        }));
    }

    // ------------------------------------------------------------ aggregation
    private function normaliseMetrics(array $metrics): array
    {
        $out = [];
        $allowed = ['sum', 'avg', 'count', 'min', 'max', 'count_distinct'];
        foreach ($metrics as $m) {
            $agg = strtolower($m['agg'] ?? 'sum');
            $agg = ['average' => 'avg', 'mean' => 'avg', 'total' => 'sum', 'distinct_count' => 'count_distinct'][$agg] ?? $agg;
            if (!in_array($agg, $allowed, true)) throw new \InvalidArgumentException("Unsupported aggregation '$agg'.");
            $col = $m['column'] ?? '*';
            if ($col === '*' || $col === '' || $col === null) {
                if ($agg !== 'count') throw new \InvalidArgumentException("Aggregation '$agg' needs a column.");
                $col = '*';
            } else {
                $col = $this->resolveColumn($col);
                if (in_array($agg, ['sum', 'avg'], true) && $this->types[$col] !== 'number') {
                    throw new \InvalidArgumentException("Column '$col' is not numeric, cannot use '$agg'.");
                }
            }
            $alias = $m['alias'] ?? null;
            if (!$alias) $alias = ($col === '*') ? 'Count' : ucfirst($agg === 'count_distinct' ? 'Unique' : $agg) . ' of ' . $col;
            $out[] = ['agg' => $agg, 'column' => $col, 'alias' => (string)$alias];
        }
        return $out;
    }

    private function aggregate(array $rows, array $groupBy, array $metrics, string $grain): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $key = []; $keyVals = [];
            foreach ($groupBy as $g) {
                $v = $r[$g] ?? null;
                if ($v !== null && $this->types[$g] === 'date') $v = $this->bucket($v, $grain);
                $keyVals[$g] = $v ?? '(blank)';
                $key[] = $keyVals[$g];
            }
            $k = implode("\x1F", $key);
            if (!isset($groups[$k])) $groups[$k] = ['keys' => $keyVals, 'rows' => []];
            $groups[$k]['rows'][] = $r;
        }
        if (!$groupBy) $groups = ['' => ['keys' => [], 'rows' => $rows]];

        $out = [];
        foreach ($groups as $g) {
            $row = $g['keys'];
            foreach ($metrics as $m) {
                $row[$m['alias']] = $this->computeMetric($g['rows'], $m);
            }
            $out[] = $row;
        }
        return [array_merge($groupBy, array_column($metrics, 'alias')), $out];
    }

    private function computeMetric(array $rows, array $m): float|int|null
    {
        $col = $m['column'];
        if ($col === '*') return count($rows);
        $vals = array_values(array_filter(array_column($rows, $col), fn($v) => $v !== null));
        if ($m['agg'] === 'count') return count($vals);
        if ($m['agg'] === 'count_distinct') return count(array_unique($vals));
        if (!$vals) return null;
        $r = match ($m['agg']) {
            'sum' => array_sum($vals),
            'avg' => array_sum($vals) / count($vals),
            'min' => min($vals),
            'max' => max($vals),
        };
        return is_numeric($r) ? round($r, 2) : $r;
    }

    private function bucket(string $date, string $grain): string
    {
        return match ($grain) {
            'year'    => substr($date, 0, 4),
            'month'   => substr($date, 0, 7),
            'quarter' => substr($date, 0, 4) . '-Q' . (int)ceil((int)substr($date, 5, 2) / 3),
            default   => $date,
        };
    }

    // ----------------------------------------------------- column name matching
    public function resolveColumn(string $name): string
    {
        $name = trim($name);
        foreach ($this->columns as $c) if ($c === $name) return $c;
        $norm = fn($s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));
        $n = $norm($name);
        foreach ($this->columns as $c) if ($norm($c) === $n) return $c;
        // fuzzy: best similarity
        $best = null; $bestScore = 0;
        foreach ($this->columns as $c) {
            $nc = $norm($c);
            if ($n !== '' && (str_contains($nc, $n) || str_contains($n, $nc))) {
                $maxLen = max(strlen($n), strlen($nc), 1);
                $minLen = min(strlen($n), strlen($nc));
                $score = 85 + ($minLen / $maxLen) * 14;
            } else {
                similar_text($n, $nc, $score);
            }
            if ($score > $bestScore) { $bestScore = $score; $best = $c; }
        }
        if ($best !== null && $bestScore >= 70) return $best;
        throw new \InvalidArgumentException("Column '$name' not found. Available columns: " . implode(', ', $this->columns));
    }

    private function resolveSortColumn(string $name, array $outCols): string
    {
        foreach ($outCols as $c) if (strcasecmp($c, $name) === 0) return $c;
        try { $c = $this->resolveColumn($name); if (in_array($c, $outCols, true)) return $c; } catch (\Throwable $e) {}
        // fall back: last output column (usually the main metric)
        return end($outCols);
    }
}
