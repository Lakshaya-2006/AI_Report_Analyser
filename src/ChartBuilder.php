<?php
namespace App;

/** Module 5: turns a query result into a Chart.js config. */
class ChartBuilder
{
    private const PALETTE = ['#7C5CFC', '#22D3EE', '#22C55E', '#F59E0B', '#EF4444', '#A78BFA', '#67E8F9', '#86EFAC', '#FCD34D', '#94A3B8'];

    public static function build(array $plan, array $result): ?array
    {
        $want = strtolower($plan['chart'] ?? 'auto');
        if ($want === 'none') return null;

        $groupCols = $result['group_cols'] ?? [];
        $group     = $groupCols[0] ?? null;
        $metrics   = $result['metric_cols'] ?? [];
        $rows      = $result['rows'] ?? [];

        // Multi-metric single row (e.g. average score for each subject: Maths, Science, English, History)
        if (!$group && count($metrics) >= 2 && count($rows) === 1) {
            if (!in_array($want, ['bar', 'line', 'pie', 'doughnut', 'donut', 'area'], true)) {
                $want = 'bar';
            }
            if ($want === 'donut') $want = 'doughnut';
            $type  = ($want === 'area') ? 'line' : $want;
            $isPie = in_array($type, ['pie', 'doughnut'], true);
            $labels = $metrics;
            $values = array_map(fn($m) => $rows[0][$m] ?? 0, $metrics);
            $ds = ['label' => $plan['title'] ?? 'Comparison', 'data' => $values];
            if ($isPie) {
                $ds['backgroundColor'] = array_map(fn($k) => self::PALETTE[$k % count(self::PALETTE)], array_keys($metrics));
            } else {
                $ds['backgroundColor'] = array_map(fn($k) => self::PALETTE[$k % count(self::PALETTE)], array_keys($metrics));
                $ds['borderColor'] = $ds['backgroundColor'];
            }
            return [
                'type' => $type,
                'data' => ['labels' => $labels, 'datasets' => [$ds]],
                'options' => [
                    'responsive' => true,
                    'plugins' => ['title' => ['display' => true, 'text' => $plan['title'] ?? '']],
                ],
            ];
        }

        if (!$group || !$metrics || count($rows) < 1) return null;

        // 2-column group_by comparative multi-series chart (e.g. Month + Status -> 1 dataset per Status)
        if (count($groupCols) >= 2) {
            return self::buildPivoted($plan, $rows, $groupCols[0], $groupCols[1], $metrics[0], $want);
        }

        if (count($rows) > 60) return null;

        $isTime = preg_match('/^\d{4}(-\d{2}|-Q\d)?(-\d{2})?$/', (string)$rows[0][$group]) === 1;

        // auto pick
        if (!in_array($want, ['bar', 'line', 'pie', 'doughnut', 'donut', 'area'], true)) {
            $want = $isTime ? 'line' : 'bar';
        }
        if ($want === 'donut') $want = 'doughnut';

        $labels = array_map(fn($r) => (string)$r[$group], $rows);
        $type = ($want === 'area') ? 'line' : $want;
        $isPie = in_array($type, ['pie', 'doughnut'], true);

        $datasets = [];
        foreach ($isPie ? [$metrics[0]] : $metrics as $i => $m) {
            $ds = ['label' => $m, 'data' => array_map(fn($r) => $r[$m], $rows)];
            if ($isPie) {
                $ds['backgroundColor'] = array_map(fn($k) => self::PALETTE[$k % count(self::PALETTE)], array_keys($rows));
            } else {
                $color = self::PALETTE[$i % count(self::PALETTE)];
                $ds['backgroundColor'] = ($type === 'line') ? $color . '55' : $color;
                $ds['borderColor'] = $color;
                if ($type === 'line') { $ds['fill'] = ($want === 'area'); $ds['tension'] = 0.25; }
            }
            $datasets[] = $ds;
        }

        return [
            'type' => $type,
            'data' => ['labels' => $labels, 'datasets' => $datasets],
            'options' => [
                'responsive' => true,
                'plugins' => ['title' => ['display' => true, 'text' => $plan['title'] ?? '']],
            ],
        ];
    }

    private static function buildPivoted(array $plan, array $rows, string $xCol, string $seriesCol, string $metric, string $want): ?array
    {
        $xVals = [];
        $seriesVals = [];
        $grid = [];
        foreach ($rows as $r) {
            $x = (string)$r[$xCol];
            $s = (string)$r[$seriesCol];
            if (!in_array($x, $xVals, true)) $xVals[] = $x;
            if (!in_array($s, $seriesVals, true)) $seriesVals[] = $s;
            $grid[$s][$x] = $r[$metric] ?? 0;
        }
        if (count($xVals) > 60 || count($seriesVals) > 12) return null;

        $isTime = preg_match('/^\d{4}(-\d{2}|-Q\d)?(-\d{2})?$/', $xVals[0]) === 1;
        if (!in_array($want, ['bar', 'line', 'area'], true)) {
            $want = $isTime ? 'line' : 'bar';
        }
        $type = ($want === 'area') ? 'line' : $want;

        $datasets = [];
        foreach ($seriesVals as $i => $s) {
            $color = self::PALETTE[$i % count(self::PALETTE)];
            $ds = [
                'label' => $s,
                'data' => array_map(fn($x) => $grid[$s][$x] ?? 0, $xVals),
                'backgroundColor' => ($type === 'line') ? $color . '44' : $color,
                'borderColor' => $color,
            ];
            if ($type === 'line') { $ds['fill'] = ($want === 'area'); $ds['tension'] = 0.25; }
            $datasets[] = $ds;
        }

        return [
            'type' => $type,
            'data' => ['labels' => $xVals, 'datasets' => $datasets],
            'options' => [
                'responsive' => true,
                'plugins' => ['title' => ['display' => true, 'text' => $plan['title'] ?? '']],
            ],
        ];
    }
}
