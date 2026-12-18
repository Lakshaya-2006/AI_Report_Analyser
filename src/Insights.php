<?php
namespace App;

/** Modules 3 + 4: KPIs, summaries, trends, anomalies, recommendations (computed in PHP). */
class Insights
{
    /** Overall dataset summary table (used for "summary report" requests). */
    public static function summaryTable(array $ds): array
    {
        $rows = [['Metric' => 'Total records', 'Value' => count($ds['rows'])]];
        foreach ($ds['columns'] as $c) {
            $t = $ds['types'][$c];
            $vals = array_values(array_filter(array_column($ds['rows'], $c), fn($v) => $v !== null));
            if (!$vals) continue;
            if ($t === 'number') {
                $rows[] = ['Metric' => "$c: total",     'Value' => round(array_sum($vals), 2)];
                $rows[] = ['Metric' => "$c: average",   'Value' => round(array_sum($vals) / count($vals), 2)];
                $rows[] = ['Metric' => "$c: min / max", 'Value' => min($vals) . ' / ' . max($vals)];
            } elseif ($t === 'date') {
                $rows[] = ['Metric' => "$c: range", 'Value' => min($vals) . ' to ' . max($vals)];
            } else {
                $rows[] = ['Metric' => "$c: unique values", 'Value' => count(array_unique($vals))];
            }
        }
        return ['columns' => ['Metric', 'Value'], 'rows' => $rows, 'total_rows' => count($rows),
                'group_cols' => [], 'metric_cols' => [], 'grain' => null];
    }

    /** Additional category and date-wise breakdown plans for a full summary report. */
    public static function summaryPlans(array $ds): array
    {
        $numCols = [];
        $dateCols = [];
        $textCols = [];
        foreach ($ds['columns'] as $c) {
            $t = $ds['types'][$c];
            if ($t === 'number' && !preg_match('/(^|_)(id|no|num|code|year)$/i', $c)) $numCols[] = $c;
            elseif ($t === 'date') $dateCols[] = $c;
            elseif ($t === 'text') $textCols[] = $c;
        }
        $mainNum = $numCols[0] ?? null;
        $metric = $mainNum
            ? ['column' => $mainNum, 'agg' => 'sum', 'alias' => "Total $mainNum"]
            : ['column' => '*', 'agg' => 'count', 'alias' => 'Records'];

        $plans = [];
        // pick a categorical column with reasonable cardinality (2..30)
        foreach ($textCols as $tc) {
            $distinct = count(array_unique(array_filter(array_column($ds['rows'], $tc), fn($v) => $v !== null)));
            if ($distinct >= 2 && $distinct <= 30) {
                $plans[] = [
                    'intent'   => 'aggregate',
                    'title'    => "{$metric['alias']} by $tc",
                    'group_by' => [$tc],
                    'metrics'  => [$metric],
                    'sort'     => ['by' => $metric['alias'], 'order' => 'desc'],
                    'limit'    => 10,
                    'chart'    => 'bar',
                ];
                break;
            }
        }
        if ($dateCols) {
            $plans[] = [
                'intent'     => 'aggregate',
                'title'      => "Monthly {$metric['alias']} Trend",
                'group_by'   => [$dateCols[0]],
                'time_grain' => 'month',
                'metrics'    => [$metric],
                'chart'      => 'line',
            ];
        }
        return $plans;
    }

    /** Short, computed observations & data-backed recommendations about a query result. */
    public static function analyse(array $result): array
    {
        $notes  = [];
        $rows   = $result['rows'];
        $group  = $result['group_cols'][0] ?? null;
        $metric = $result['metric_cols'][0] ?? null;

        // Multi-metric single row comparison (e.g. average score per subject: Maths, Science, English, History)
        if (!$group && count($result['metric_cols']) >= 2 && count($rows) === 1) {
            $pairs = [];
            foreach ($result['metric_cols'] as $m) {
                if (is_numeric($rows[0][$m] ?? null)) $pairs[$m] = (float)$rows[0][$m];
            }
            if (count($pairs) >= 2) {
                arsort($pairs);
                $topKey = array_key_first($pairs);
                $lowKey = array_key_last($pairs);
                // Only compare metrics that appear to be on a comparable scale (avoid comparing dollars vs counts)
                if ($pairs[$lowKey] > 0 && ($pairs[$topKey] / $pairs[$lowKey]) < 10) {
                    $avgAll = array_sum($pairs) / count($pairs);
                    $notes[] = "Highest: {$topKey} (" . self::fmt($pairs[$topKey]) . "); Lowest: {$lowKey} (" . self::fmt($pairs[$lowKey]) . ").";
                    $notes[] = "Average across all " . count($pairs) . " metrics: " . self::fmt($avgAll) . ".";
                    if (($pairs[$topKey] - $pairs[$lowKey]) / $pairs[$topKey] >= 0.1) {
                        $notes[] = "Recommendation: {$lowKey} lags behind {$topKey} by " . self::fmt($pairs[$topKey] - $pairs[$lowKey]) . " — prioritize review of {$lowKey}.";
                    }
                }
            }
            return $notes;
        }

        if (!$group || !$metric || count($rows) < 2) return $notes;

        $vals = array_map(fn($r) => (float)($r[$metric] ?? 0), $rows);
        $sum  = array_sum($vals);
        $n    = count($vals);
        $mean = $sum / $n;
        $isTime = preg_match('/^\d{4}(-\d{2}|-Q\d)?(-\d{2})?$/', (string)$rows[0][$group]) === 1;

        // top & bottom with share of total
        $byVal = $rows;
        usort($byVal, fn($a, $b) => ($b[$metric] ?? 0) <=> ($a[$metric] ?? 0));
        $top = $byVal[0]; $low = $byVal[$n - 1];
        $topShare = $sum > 0 ? round($top[$metric] / $sum * 100, 1) : null;
        $lowShare = $sum > 0 ? round($low[$metric] / $sum * 100, 1) : null;

        $notes[] = "Highest {$metric}: {$top[$group]} (" . self::fmt($top[$metric]) . ")" .
                   ($topShare !== null ? ", {$topShare}% of total shown." : '.');
        $notes[] = "Lowest {$metric}: {$low[$group]} (" . self::fmt($low[$metric]) . ")" .
                   ($lowShare !== null ? ", {$lowShare}% of total shown." : '.');

        // trend (for time series)
        if ($isTime) {
            $chrono = $rows;
            usort($chrono, fn($a, $b) => strcmp((string)$a[$group], (string)$b[$group]));
            $last = $chrono[$n - 1]; $prev = $chrono[$n - 2]; $first = $chrono[0];
            if ((float)$prev[$metric] != 0) {
                $chg = ($last[$metric] - $prev[$metric]) / abs($prev[$metric]) * 100;
                $dir = $chg >= 0 ? 'up' : 'down';
                $notes[] = "Latest period {$last[$group]} is {$dir} " . abs(round($chg, 1)) . "% vs {$prev[$group]} (" . self::fmt($prev[$metric]) . " -> " . self::fmt($last[$metric]) . ").";
                if ($chg <= -20) {
                    $notes[] = "Recommendation: {$metric} dropped sharply (" . abs(round($chg, 1)) . "%) in {$last[$group]}; investigate drivers behind the decline.";
                }
            }
            if ($n >= 3 && (float)$first[$metric] != 0) {
                $overall = ($last[$metric] - $first[$metric]) / abs($first[$metric]) * 100;
                $dir = $overall >= 0 ? 'up' : 'down';
                $notes[] = "Overall trend from {$first[$group]} to {$last[$group]}: {$dir} " . abs(round($overall, 1)) . "% (average " . self::fmt($mean) . " per period).";
            }
            if ($n >= 3 && (float)$chrono[$n - 1][$metric] < (float)$chrono[$n - 2][$metric] && (float)$chrono[$n - 2][$metric] < (float)$chrono[$n - 3][$metric]) {
                $notes[] = "Recommendation: {$metric} declined for two consecutive periods ({$chrono[$n - 2][$group]} and {$chrono[$n - 1][$group]}); review recent performance.";
            }
        } elseif ($n >= 3 && $topShare !== null && $topShare >= 40) {
            $notes[] = "Concentration alert: {$top[$group]} accounts for {$topShare}% of total {$metric}. Recommendation: monitor dependency on top performers and grow lower-performing segments.";
        }

        // anomalies (z-score)
        if ($n >= 5) {
            $var = array_sum(array_map(fn($v) => ($v - $mean) ** 2, $vals)) / $n;
            $sd = sqrt($var);
            if ($sd > 0) {
                foreach ($rows as $r) {
                    $z = ((float)$r[$metric] - $mean) / $sd;
                    if (abs($z) >= 2.0) {
                        $notes[] = "Potential anomaly: {$r[$group]} ({$metric} = " . self::fmt($r[$metric]) . ") deviates significantly from the average of " . self::fmt($mean) . " (z-score " . round($z, 2) . ").";
                    }
                }
            }
        }
        return $notes;
    }

    private static function fmt($v): string
    {
        return is_numeric($v) ? number_format((float)$v, 2) : (string)$v;
    }
}
