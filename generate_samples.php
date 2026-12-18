<?php
// Run: php generate_samples.php   -> creates samples/invoices.csv, leads.csv, students.csv (+ students.xlsx, Company_Invoices.xlsx)
mt_srand(42);
@mkdir(__DIR__ . '/samples');

function writeCsv(string $file, array $header, array $rows): void {
    $fh = fopen(__DIR__ . "/samples/$file", 'w');
    fputcsv($fh, $header, ',', '"', '\\');
    foreach ($rows as $r) fputcsv($fh, $r, ',', '"', '\\');
    fclose($fh);
}
function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }
function randDate(string $from, string $to): string {
    return date('Y-m-d', mt_rand(strtotime($from), strtotime($to)));
}

// ---- invoices
$customers = ['Acme Corp', 'Globex', 'Initech', 'Umbrella Ltd', 'Stark Industries', 'Wayne Enterprises', 'Hooli', 'Soylent'];
$inv = [];
for ($i = 1; $i <= 120; $i++) {
    $amount = mt_rand(5, 200) * 1000;
    $status = pick(['Paid', 'Paid', 'Partial', 'Unpaid']);
    $paid = $status === 'Paid' ? $amount : ($status === 'Partial' ? (int)($amount * 0.4) : 0);
    $inv[] = ['INV' . str_pad((string)$i, 4, '0', STR_PAD_LEFT), pick($customers), randDate('2025-01-01', '2025-12-31'), $amount, $paid, $amount - $paid, $status];
}
$inv[5][1] = '';            // a missing customer
$inv[14][6] = '';           // a missing status
$inv[20][3] = 2500000;      // an outlier amount
$inv[20][5] = 2500000 - $inv[20][4];
$inv[] = $inv[10];          // a duplicate row
writeCsv('invoices.csv', ['Invoice_No', 'Customer', 'Invoice_Date', 'Amount', 'Paid_Amount', 'Outstanding', 'Status'], $inv);

// ---- leads (include current month rows so "this month" queries return real counts)
$reps = ['Asha', 'Rahul', 'Meera', 'Vikram', 'Sara'];
$leads = [];
$monthStart = date('Y-m-01');
$today = date('Y-m-d');
for ($i = 1; $i <= 150; $i++) {
    $created = ($i <= 12) ? randDate($monthStart, $today) : randDate('2025-09-01', $today);
    $leads[] = ['L' . str_pad((string)$i, 4, '0', STR_PAD_LEFT), 'Lead ' . $i, $created,
                pick(['Website', 'Referral', 'Cold Call', 'Event', 'LinkedIn']), pick($reps), pick(['New', 'Converted', 'Lost', 'Converted'])];
}
$leads[7][4] = '';          // a missing sales rep
$leads[25][3] = '';         // a missing source
$leads[] = $leads[12];      // a duplicate row
writeCsv('leads.csv', ['Lead_ID', 'Lead_Name', 'Created_Date', 'Source', 'Sales_Rep', 'Status'], $leads);

// ---- students
$names = ['Aarav', 'Diya', 'Ishaan', 'Anaya', 'Kabir', 'Myra', 'Reyansh', 'Saanvi', 'Vihaan', 'Zara'];
$stu = [];
for ($i = 1; $i <= 60; $i++) {
    $m = mt_rand(30, 95); $s = mt_rand(30, 95); $e = mt_rand(35, 95); $h = mt_rand(30, 95);
    $tot = $m + $s + $e + $h;
    $stu[] = [1000 + $i, pick($names) . ' ' . chr(64 + ($i % 26 ?: 26)), $m, $s, $e, $h, $tot, round($tot / 4, 2)];
}
$stu[3][4] = '';            // missing English score
$stu[18][2] = '';           // missing Maths score
$stu[9][2] = 100; $stu[9][3] = 100; $stu[9][4] = 100; $stu[9][5] = 100; $stu[9][6] = 400; $stu[9][7] = 100.0; // top scorer outlier
$stu[15][2] = 12; $stu[15][3] = 15; $stu[15][4] = 18; $stu[15][5] = 14; $stu[15][6] = 59; $stu[15][7] = 14.75; // low scorer (<40%)
$stu[] = $stu[5];           // duplicate row
writeCsv('students.csv', ['Student_ID', 'Name', 'Maths', 'Science', 'English', 'History', 'Total', 'Percentage'], $stu);

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
    $sp = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sp->getActiveSheet()->fromArray(array_merge([['Student_ID', 'Name', 'Maths', 'Science', 'English', 'History', 'Total', 'Percentage']], $stu));
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($sp))->save(__DIR__ . '/samples/students.xlsx');

    // Company_Invoices.xlsx with true Excel date serials & currency formatting
    $invSp = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $invSp->getActiveSheet();
    $sheet->fromArray([['Invoice_No', 'Customer', 'Invoice_Date', 'Amount', 'Paid_Amount', 'Outstanding', 'Status']]);
    foreach ($inv as $idx => $row) {
        $r = $idx + 2;
        $sheet->setCellValue("A$r", $row[0]);
        $sheet->setCellValue("B$r", $row[1]);
        $sheet->setCellValue("C$r", PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime($row[2])));
        $sheet->getStyle("C$r")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->setCellValue("D$r", $row[3]);
        $sheet->setCellValue("E$r", $row[4]);
        $sheet->setCellValue("F$r", $row[5]);
        $sheet->getStyle("D$r:F$r")->getNumberFormat()->setFormatCode('$#,##0');
        $sheet->setCellValue("G$r", $row[6]);
    }
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($invSp))->save(__DIR__ . '/samples/Company_Invoices.xlsx');
}
echo "Samples created in samples/\n";
