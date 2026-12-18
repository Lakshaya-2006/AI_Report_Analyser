<?php
namespace App;

/** Orchestrates: question -> LLM query plan -> QueryEngine -> insights/chart -> explanation. */
class Analyst
{
    /** @var callable|null  fn(array $messages, bool $json): string  (override for tests) */
    public static $llm = null;

    private static function llm(array $messages, bool $json = true): string
    {
        return self::$llm ? (self::$llm)($messages, $json) : OllamaClient::chat($messages, $json);
    }

    public static function systemPrompt(array $ds): string
    {
        $schema = json_encode(Ingest::schema($ds), JSON_UNESCAPED_UNICODE);
        $today  = date('Y-m-d');
        return <<<PROMPT
You are a data analyst assistant. The user has uploaded a dataset with {$ds['info']['rows']} rows.
Convert the user's question into a JSON query plan. Do NOT answer the question and do NOT compute numbers.
Use ONLY column names from the schema. Today's date is {$today}.

SCHEMA (columns with types and sample values):
{$schema}

Return ONLY a JSON object with these keys:
{
  "intent": "aggregate" | "list" | "summary" | "report",
  "title": "short title for the result",
  "filters": [ {"column": "...", "op": "==|!=|>|>=|<|<=|contains|in|between", "value": ...} ],
  "group_by": ["column", ...],
  "time_grain": "day|month|quarter|year",
  "metrics": [ {"column": "numeric column or *", "agg": "sum|avg|count|min|max|count_distinct", "alias": "label"} ],
  "columns": ["columns to show when intent is list"],
  "sort": {"by": "column or alias", "order": "asc|desc"},
  "limit": number or 0,
  "chart": "auto|none|bar|line|pie|doughnut|area",
  "sections": [ ...sub-plans when intent is "report"... ]
}

Rules:
- "summary": whole-dataset overview / KPI report (no other keys needed).
- "aggregate": totals, averages, counts, top-N, trends, comparisons. Use group_by ONLY with columns that actually exist in SCHEMA. If the user asks "for each X" where X items are separate numeric columns (e.g. Maths, Science, English), put one metric per column in "metrics" and leave "group_by": [].
- "list": show matching records (filters/sort/limit/columns).
- "Who / Which <entity> has highest/lowest ...": use intent "list" (sort desc/asc + limit 1) or group_by the entity column + sort + limit 1, so the entity's name is returned, not just the max/min number.
- "report": ONLY when the user explicitly asks for multiple distinct views in one request (e.g. total + top 5 + monthly trend). Put 2-4 sub-plans in "sections", each having its own intent ("aggregate" or "list"), title, filters, group_by, time_grain, metrics, sort, limit, chart.
- "between" takes value as [start, end]. Dates are YYYY-MM-DD. For "this month" use the first and last day of the current month.
- Top N / highest / lowest: group_by + metric + sort + limit.
- Use chart "none" for single-metric totals, "line" for time trends, "bar" for comparisons/categories.
- If the question refers to earlier turns ("and for March?", "show that as a pie"), reuse the previous plan and change only what is asked.

Examples:
Q: What is the total invoice amount?
{"intent":"aggregate","title":"Total invoice amount","filters":[],"group_by":[],"metrics":[{"column":"Amount","agg":"sum","alias":"Total Amount"}],"chart":"none"}
Q: Top 5 customers by revenue
{"intent":"aggregate","title":"Top 5 customers by revenue","filters":[],"group_by":["Customer"],"metrics":[{"column":"Amount","agg":"sum","alias":"Revenue"}],"sort":{"by":"Revenue","order":"desc"},"limit":5,"chart":"bar"}
Q: Monthly revenue trend
{"intent":"aggregate","title":"Monthly revenue","filters":[],"group_by":["Invoice_Date"],"time_grain":"month","metrics":[{"column":"Amount","agg":"sum","alias":"Revenue"}],"chart":"line"}
Q: List students below 40 percent
{"intent":"list","title":"Students below 40%","filters":[{"column":"Percentage","op":"<","value":40}],"sort":{"by":"Percentage","order":"asc"},"chart":"none"}
Q: What is the average score for each subject? (when Maths, Science, English, History are separate numeric columns)
{"intent":"aggregate","title":"Average score per subject","filters":[],"group_by":[],"metrics":[{"column":"Maths","agg":"avg","alias":"Maths"},{"column":"Science","agg":"avg","alias":"Science"},{"column":"English","agg":"avg","alias":"English"},{"column":"History","agg":"avg","alias":"History"}],"chart":"bar"}
Q: Show me the total revenue, top 5 customers, and monthly revenue trend
{"intent":"report","title":"Revenue Executive Report","sections":[{"intent":"aggregate","title":"Revenue Overview","filters":[],"group_by":[],"metrics":[{"column":"Amount","agg":"sum","alias":"Total Revenue"},{"column":"*","agg":"count","alias":"Total Invoices"}],"chart":"none"},{"intent":"aggregate","title":"Top 5 Customers by Revenue","filters":[],"group_by":["Customer"],"metrics":[{"column":"Amount","agg":"sum","alias":"Revenue"}],"sort":{"by":"Revenue","order":"desc"},"limit":5,"chart":"bar"},{"intent":"aggregate","title":"Monthly Revenue Trend","filters":[],"group_by":["Invoice_Date"],"time_grain":"month","metrics":[{"column":"Amount","agg":"sum","alias":"Revenue"}],"chart":"line"}]}
PROMPT;
    }

    /**
     * @param array $history  previous turns: [['q'=>..., 'plan'=>[...]], ...]
     * @return array response for the browser
     */
    public static function answer(array $ds, string $question, array $history = []): array
    {
        $engine = new QueryEngine($ds);

        $messages = [['role' => 'system', 'content' => self::systemPrompt($ds)]];
        foreach (array_slice($history, -4) as $h) {
            $messages[] = ['role' => 'user', 'content' => $h['q']];
            $messages[] = ['role' => 'assistant', 'content' => json_encode($h['plan'])];
        }
        $messages[] = ['role' => 'user', 'content' => $question];

        $plan = null; $executed = null; $lastError = ''; $raw = '';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $text = self::llm($messages);
            $raw .= ($raw ? "\n---\n" : '') . $text;
            $plan = OllamaClient::parseJson($text);
            if ($plan === null) {
                $lastError = 'Your reply was not valid JSON. Return ONLY the JSON object.';
            } else {
                try {
                    $executed = self::executePlan($ds, $engine, $plan);
                    break;
                } catch (\InvalidArgumentException $e) {
                    $lastError = $e->getMessage();
                }
            }
            $messages[] = ['role' => 'assistant', 'content' => $text];
            $messages[] = ['role' => 'user', 'content' => "That plan failed: $lastError Fix it and return only the corrected JSON."];
        }

        if ($executed === null) {
            return ['ok' => false,
                    'answer' => "Sorry, I couldn't work that out from this dataset. $lastError Try rephrasing and mention the column names.",
                    'debug' => DEBUG ? $raw : null];
        }

        // Build response sections
        $builtSections = [];
        foreach ($executed as $item) {
            $subPlan = $item['plan'];
            $result  = $item['result'];
            $notes   = Insights::analyse($result);
            $chart   = ChartBuilder::build($subPlan, $result);
            $desc    = self::describe($subPlan, $result);
            $kpis    = self::extractKpis($result);
            $builtSections[] = [
                'title'    => $subPlan['title'] ?? 'Result',
                'answer'   => $desc,
                'kpis'     => $kpis,
                'insights' => $notes,
                'table'    => [
                    'columns' => $result['columns'],
                    'rows'    => array_slice($result['rows'], 0, MAX_TABLE_ROWS),
                    'total'   => $result['total_rows'],
                ],
                'chart'    => $chart,
                'result'   => $result,
                'plan'     => $subPlan,
            ];
        }

        $primary = $builtSections[0];
        $allNotes = [];
        foreach ($builtSections as $sec) {
            foreach ($sec['insights'] as $n) $allNotes[] = $n;
        }

        if (USE_LLM_EXPLANATION) {
            $answer = self::explain($question, $plan, $primary['result'], $allNotes, $builtSections);
        } else {
            $answer = count($builtSections) === 1
                ? $primary['answer']
                : implode("\n", array_map(fn($s) => $s['answer'], $builtSections));
        }

        // Strip internal 'result'/'plan' from public sections payload
        $publicSections = array_map(fn($s) => [
            'title'    => $s['title'],
            'answer'   => $s['answer'],
            'kpis'     => $s['kpis'],
            'insights' => $s['insights'],
            'table'    => $s['table'],
            'chart'    => $s['chart'],
        ], $builtSections);

        return [
            'ok'       => true,
            'answer'   => $answer,
            'kpis'     => $primary['kpis'],
            'insights' => $primary['insights'],
            'table'    => $primary['table'],
            'chart'    => $primary['chart'],
            'sections' => count($publicSections) > 1 ? $publicSections : [],
            'plan'     => $plan,
        ];
    }

    /** @return array<int, array{plan:array, result:array}> */
    private static function executePlan(array $ds, QueryEngine $engine, array $plan): array
    {
        $intent = strtolower((string)($plan['intent'] ?? ''));

        if ($intent === 'report' && !empty($plan['sections']) && is_array($plan['sections'])) {
            $out = [];
            foreach (array_slice($plan['sections'], 0, 5) as $sub) {
                if (!is_array($sub)) {
                    throw new \InvalidArgumentException('Each item in sections must be a query plan object.');
                }
                $subIntent = strtolower((string)($sub['intent'] ?? ''));
                $res = ($subIntent === 'summary') ? Insights::summaryTable($ds) : $engine->run($sub);
                $out[] = ['plan' => $sub, 'result' => $res];
            }
            if (!$out) throw new \InvalidArgumentException('Report plan had no sections.');
            return $out;
        }

        if ($intent === 'summary') {
            $out = [['plan' => $plan + ['title' => $plan['title'] ?? 'Dataset Summary'], 'result' => Insights::summaryTable($ds)]];
            foreach (Insights::summaryPlans($ds) as $sub) {
                $out[] = ['plan' => $sub, 'result' => $engine->run($sub)];
            }
            return $out;
        }

        return [['plan' => $plan, 'result' => $engine->run($plan)]];
    }

    private static function extractKpis(array $result): array
    {
        if ($result['group_cols'] || !$result['metric_cols'] || $result['total_rows'] !== 1) {
            return [];
        }
        $row = $result['rows'][0] ?? [];
        $kpis = [];
        foreach (array_slice($result['metric_cols'], 0, 6) as $m) {
            $val = $row[$m] ?? null;
            $kpis[] = [
                'label' => $m,
                'value' => is_numeric($val) ? self::formatNum((float)$val) : (string)($val ?? '—'),
            ];
        }
        return $kpis;
    }

    private static function formatNum(float $n): string
    {
        return abs($n - round($n)) < 0.005 ? number_format($n, 0) : number_format($n, 2);
    }

    /** Plain-language answer built in PHP from the computed result (fast, always correct). */
    private static function describe(array $plan, array $result): string
    {
        $title = $plan['title'] ?? 'Result';
        $rows = $result['rows'];
        $n = $result['total_rows'];
        $fmt = fn($v) => is_numeric($v) ? self::formatNum((float)$v) : (string)$v;
        if ($n === 0) return "$title: no matching records found.";

        // single computed row (totals / averages / counts)
        if (!$result['group_cols'] && $result['metric_cols'] && $n === 1) {
            $parts = [];
            foreach ($result['metric_cols'] as $m) $parts[] = "$m = " . $fmt($rows[0][$m]);
            return "$title: " . implode(', ', $parts) . '.';
        }
        // grouped result
        if ($result['group_cols'] && $result['metric_cols']) {
            $g = $result['group_cols'][0]; $m = $result['metric_cols'][0];
            $isTime = preg_match('/^\d{4}(-\d{2}|-Q\d)?(-\d{2})?$/', (string)$rows[0][$g]) === 1;
            $s = "$title: showing " . count($rows) . ($n > count($rows) ? " of $n" : '') . " " . $g . ($isTime ? ' periods.' : ' groups.');
            if ($isTime) {
                $byVal = $rows;
                usort($byVal, fn($a, $b) => ($b[$m] ?? 0) <=> ($a[$m] ?? 0));
                $peak = $byVal[0];
                $last = $rows[count($rows) - 1];
                $s .= " Peak: {$peak[$g]} with $m = " . $fmt($peak[$m]) . "; Latest ({$last[$g]}): " . $fmt($last[$m]) . '.';
            } else {
                $first = $rows[0];
                $s .= " First: {$first[$g]} with $m = " . $fmt($first[$m]) . '.';
            }
            return $s;
        }
        // record listing
        $shown = count($rows);
        $summary = ($shown < $n) ? "showing $shown of $n matching record" . ($n == 1 ? '' : 's') : "found $n matching record" . ($n == 1 ? '' : 's');
        if ($shown === 1 && isset($rows[0])) {
            $preview = [];
            foreach (array_slice($rows[0], 0, 4, true) as $k => $v) {
                if ($v !== null) $preview[] = "$k: " . (is_numeric($v) ? $fmt($v) : $v);
            }
            if ($preview) $summary .= ' (' . implode(', ', $preview) . ')';
        }
        return "$title: $summary.";
    }

    /** Optional second LLM call: wording only. Falls back to a plain sentence if it fails. */
    private static function explain(string $question, array $plan, array $result, array $notes, array $sections = []): string
    {
        $fallback = ($plan['title'] ?? 'Result') . ' (' . $result['total_rows'] . ' row' . ($result['total_rows'] == 1 ? '' : 's') . ').';
        try {
            $payload = count($sections) > 1
                ? array_map(fn($s) => [
                    'title' => $s['title'],
                    'columns' => $s['table']['columns'],
                    'rows' => array_slice($s['table']['rows'], 0, 10),
                    'observations' => $s['insights'],
                ], $sections)
                : [
                    'columns' => $result['columns'],
                    'rows' => array_slice($result['rows'], 0, 15),
                    'total_rows' => $result['total_rows'],
                    'observations' => $notes,
                ];
            $data = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $text = self::llm([
                ['role' => 'system', 'content' => 'You explain data results. Write 2-4 short sentences answering the question using ONLY the numbers in the data provided. Never invent numbers. Do not mention JSON.'],
                ['role' => 'user', 'content' => "Question: $question\nComputed result: $data"],
            ], false);
            $text = trim($text);
            return $text !== '' ? $text : $fallback;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }
}
