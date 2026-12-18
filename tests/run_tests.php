<?php
// Run: php tests/run_tests.php   (no Ollama needed: the LLM is faked with fixed plans)
require_once __DIR__ . '/../config.php';

use App\{Analyst, Ingest, QueryEngine};

$pass = 0; $fail = 0;
function check(string $name, bool $ok, $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name  $detail\n"; }
}

$inv = Ingest::load(__DIR__ . '/../samples/invoices.csv', 'csv');
check('invoices: types detected', $inv['types']['Amount'] === 'number' && $inv['types']['Invoice_Date'] === 'date' && $inv['types']['Customer'] === 'text', json_encode($inv['types']));
check('invoices: duplicate removed', $inv['info']['duplicates_removed'] === 1, json_encode($inv['info']));
check('invoices: missing counted', $inv['info']['missing_cells'] >= 1);

// independent ground truth straight from the CSV
$fh = fopen(__DIR__ . '/../samples/invoices.csv', 'r'); fgetcsv($fh, 0, ',', '"', '\\');
$seen = []; $truthTotal = 0; $byCust = []; $byMonth = [];
while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
    $k = md5(json_encode($r)); if (isset($seen[$k])) continue; $seen[$k] = 1;
    $truthTotal += (float)$r[3];
    $c = $r[1] === '' ? '(blank)' : $r[1];
    $byCust[$c] = ($byCust[$c] ?? 0) + (float)$r[3];
    $m = substr($r[2], 0, 7); $byMonth[$m] = ($byMonth[$m] ?? 0) + (float)$r[3];
}
arsort($byCust);

$eng = new QueryEngine($inv);
$r = $eng->run(['metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Total']]]);
check('total amount matches ground truth', abs($r['rows'][0]['Total'] - $truthTotal) < 0.01, $r['rows'][0]['Total'] . " vs $truthTotal");

$r = $eng->run(['group_by' => ['customer'], 'metrics' => [['column' => 'amount', 'agg' => 'sum', 'alias' => 'Revenue']],
                'sort' => ['by' => 'Revenue', 'order' => 'desc'], 'limit' => 3]);
check('top 3 customers (fuzzy col names)', count($r['rows']) === 3 && $r['rows'][0]['Customer'] === array_key_first($byCust), json_encode($r['rows'][0]));

$r = $eng->run(['group_by' => ['Invoice_Date'], 'time_grain' => 'month', 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']]]);
check('monthly trend: 12 months, chronological, sums match',
    count($r['rows']) === 12 && $r['rows'][0]['Invoice_Date'] === '2025-01' && abs($r['rows'][0]['Revenue'] - $byMonth['2025-01']) < 0.01);

$r = $eng->run(['filters' => [['column' => 'Status', 'op' => '==', 'value' => 'unpaid']], 'metrics' => [['column' => '*', 'agg' => 'count', 'alias' => 'N']]]);
check('filter case-insensitive + count', $r['rows'][0]['N'] > 0, json_encode($r['rows']));

$r = $eng->run(['filters' => [['column' => 'Invoice_Date', 'op' => 'between', 'value' => ['2025-03-01', '2025-03-31']]], 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'T']]]);
check('date between filter', abs($r['rows'][0]['T'] - $byMonth['2025-03']) < 0.01);

try { $eng->run(['metrics' => [['column' => 'Nonexistent', 'agg' => 'sum']]]); check('unknown column raises error', false); }
catch (InvalidArgumentException $e) { check('unknown column raises error', str_contains($e->getMessage(), 'Available columns')); }

try { $eng->run(['metrics' => [['column' => 'Customer', 'agg' => 'sum']]]); check('sum on text raises error', false); }
catch (InvalidArgumentException $e) { check('sum on text raises error', true); }

// students
$stu = Ingest::load(__DIR__ . '/../samples/students.csv', 'csv');
$e2 = new QueryEngine($stu);
$r = $e2->run(['filters' => [['column' => 'Percentage', 'op' => '<', 'value' => 40]], 'sort' => ['by' => 'Percentage', 'order' => 'asc']]);
$ok = true; foreach ($r['rows'] as $row) if ($row['Percentage'] >= 40) $ok = false;
check('students below 40% listing', $ok && count($r['rows']) >= 1);
$r = $e2->run(['metrics' => [['column' => 'Maths', 'agg' => 'avg', 'alias' => 'Maths'], ['column' => 'Science', 'agg' => 'avg', 'alias' => 'Science'], ['column' => 'English', 'agg' => 'avg', 'alias' => 'English'], ['column' => 'History', 'agg' => 'avg', 'alias' => 'History']]]);
check('average per subject', count($r['rows']) === 1 && isset($r['rows'][0]['Science']) && isset($r['rows'][0]['History']));

// students.xlsx and Company_Invoices.xlsx
$stuX = Ingest::load(__DIR__ . '/../samples/students.xlsx', 'xlsx');
check('students.xlsx loads with same row count as csv', $stuX['info']['rows'] === $stu['info']['rows']);

$invX = Ingest::load(__DIR__ . '/../samples/Company_Invoices.xlsx', 'xlsx');
check('Company_Invoices.xlsx parses Excel dates & numbers', $invX['types']['Invoice_Date'] === 'date' && $invX['types']['Amount'] === 'number' && $invX['info']['rows'] === $inv['info']['rows']);

// partial date filter
$r = $eng->run(['filters' => [['column' => 'Invoice_Date', 'op' => '==', 'value' => '2025-03']], 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'T']]]);
check('partial YYYY-MM date equality filter', abs($r['rows'][0]['T'] - $byMonth['2025-03']) < 0.01);

// leads (including this month)
$leads = Ingest::load(__DIR__ . '/../samples/leads.csv', 'csv');
$eLeads = new QueryEngine($leads);
$r = $eLeads->run(['filters' => [['column' => 'Status', 'op' => '==', 'value' => 'Converted']], 'group_by' => ['Sales_Rep'],
    'metrics' => [['column' => '*', 'agg' => 'count', 'alias' => 'Converted']], 'sort' => ['by' => 'Converted', 'order' => 'desc']]);
check('leads: converted per rep', count($r['rows']) >= 3);

$rThisMonth = $eLeads->run(['filters' => [['column' => 'Created_Date', 'op' => 'between', 'value' => [date('Y-m-01'), date('Y-m-t')]]],
    'metrics' => [['column' => '*', 'agg' => 'count', 'alias' => 'Leads']]]);
check('leads: this month count > 0', $rThisMonth['rows'][0]['Leads'] >= 12, json_encode($rThisMonth['rows']));

// full pipeline with a fake LLM (also exercises retry on bad column)
$calls = 0;
Analyst::$llm = function ($messages, $json) use (&$calls) {
    $calls++;
    if (!$json) return 'Acme-like summary text.';
    $last = end($messages)['content'];
    if (str_contains($last, 'That plan failed')) {
        return json_encode(['intent' => 'aggregate', 'title' => 'Revenue by customer', 'group_by' => ['Customer'],
            'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']], 'chart' => 'doughnut']);
    }
    return json_encode(['intent' => 'aggregate', 'group_by' => ['Client Name'], 'metrics' => [['column' => 'Amount', 'agg' => 'sum']]]);
};
$resp = Analyst::answer($inv, 'revenue by customer as donut');
check('pipeline: retry recovers from wrong column', $resp['ok'] === true && $resp['chart']['type'] === 'doughnut' && $calls === 2, json_encode($resp['answer'] ?? ''));

Analyst::$llm = fn($m, $j) => $j ? 'not json at all' : 'x';
$resp = Analyst::answer($inv, 'anything');
check('pipeline: invalid JSON handled gracefully', $resp['ok'] === false);

Analyst::$llm = fn($m, $j) => $j ? json_encode(['intent' => 'summary']) : 'ok';
$resp = Analyst::answer($inv, 'summary report');
check('pipeline: summary intent with sections', $resp['ok'] && count($resp['table']['rows']) > 5 && count($resp['sections']) >= 2);

// chart auto-pick: time trend -> line + anomaly detection
Analyst::$llm = fn($m, $j) => $j ? json_encode(['intent' => 'aggregate', 'group_by' => ['Invoice_Date'], 'time_grain' => 'month',
    'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']]]) : 'ok';
$resp = Analyst::answer($inv, 'monthly revenue');
check('auto chart = line for time series, insights present', $resp['chart']['type'] === 'line' && count($resp['insights']) >= 3, json_encode($resp['insights'] ?? []));

// multi-metric single row -> bar chart + comparison insights
Analyst::$llm = fn($m, $j) => $j ? json_encode(['intent' => 'aggregate', 'title' => 'Average Subject Scores',
    'metrics' => [['column' => 'Maths', 'agg' => 'avg', 'alias' => 'Maths'], ['column' => 'Science', 'agg' => 'avg', 'alias' => 'Science'], ['column' => 'English', 'agg' => 'avg', 'alias' => 'English'], ['column' => 'History', 'agg' => 'avg', 'alias' => 'History']],
    'chart' => 'auto']) : 'ok';
$resp = Analyst::answer($stu, 'average score for each subject');
check('multi-metric row gets bar chart + insights', $resp['ok'] && $resp['chart']['type'] === 'bar' && count($resp['insights']) >= 2, json_encode($resp));

// 2-column group_by comparative multi-series chart
Analyst::$llm = fn($m, $j) => $j ? json_encode(['intent' => 'aggregate', 'title' => 'Monthly Revenue by Status',
    'group_by' => ['Invoice_Date', 'Status'], 'time_grain' => 'month',
    'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']], 'chart' => 'auto']) : 'ok';
$resp = Analyst::answer($inv, 'compare revenue by status each month');
check('2-column group_by creates multi-series chart', $resp['ok'] && count($resp['chart']['data']['datasets']) >= 3);

// compound report intent
Analyst::$llm = fn($m, $j) => $j ? json_encode([
    'intent' => 'report',
    'title' => 'Executive Revenue Report',
    'sections' => [
        ['intent' => 'aggregate', 'title' => 'Revenue KPIs', 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Total Revenue'], ['column' => '*', 'agg' => 'count', 'alias' => 'Total Invoices']], 'chart' => 'none'],
        ['intent' => 'aggregate', 'title' => 'Top 5 Customers', 'group_by' => ['Customer'], 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']], 'sort' => ['by' => 'Revenue', 'order' => 'desc'], 'limit' => 5, 'chart' => 'bar'],
        ['intent' => 'aggregate', 'title' => 'Monthly Trend', 'group_by' => ['Invoice_Date'], 'time_grain' => 'month', 'metrics' => [['column' => 'Amount', 'agg' => 'sum', 'alias' => 'Revenue']], 'chart' => 'line'],
    ],
]) : 'ok';
$resp = Analyst::answer($invX, 'Show me the total revenue, top 5 customers, and monthly revenue trend.');
check('compound report intent produces 3 sections with KPIs, bar & line charts',
    $resp['ok'] && count($resp['sections']) === 3 && count($resp['sections'][0]['kpis']) === 2 && $resp['sections'][1]['chart']['type'] === 'bar' && $resp['sections'][2]['chart']['type'] === 'line');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
