<?php
require_once __DIR__ . '/../config.php';

use App\{Analyst, GeminiClient, Ingest, OCRProcessor, PdfImageExtractor, PdfReader, PptxReader};
use PhpOffice\PhpPresentation\IOFactory as PptIOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\Drawing\File as DrawingFile;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name  $detail\n";
    }
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai_report_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0775, true);

// ------------------------------------------------------------------
// 1. Create a diagram image (a simple architecture / revenue bar diagram)
// ------------------------------------------------------------------
$diagJpg = $tmpDir . DIRECTORY_SEPARATOR . 'diagram.jpg';
$im = imagecreatetruecolor(480, 260);
$white = imagecolorallocate($im, 255, 255, 255);
$navy  = imagecolorallocate($im, 15, 23, 42);
$blue  = imagecolorallocate($im, 124, 92, 252);
$cyan  = imagecolorallocate($im, 34, 211, 238);
$green = imagecolorallocate($im, 34, 197, 94);
imagefilledrectangle($im, 0, 0, 479, 259, $white);
imagestring($im, 5, 20, 12, 'SYSTEM FLOW: INGEST -> OCR -> GEMINI', $navy);
// Draw 3 connected boxes (flowchart)
imagefilledrectangle($im, 20, 60, 140, 120, $blue);
imagestring($im, 4, 35, 82, '1. UPLOAD', $white);
imageline($im, 140, 90, 175, 90, $navy);
imagefilledrectangle($im, 175, 60, 295, 120, $cyan);
imagestring($im, 4, 195, 82, '2. OCR', $navy);
imageline($im, 295, 90, 330, 90, $navy);
imagefilledrectangle($im, 330, 60, 455, 120, $green);
imagestring($im, 4, 345, 82, '3. GEMINI', $navy);
// Draw simple bar chart below
imagestring($im, 4, 20, 145, 'Q1: 120   Q2: 185   Q3: 240', $navy);
imagefilledrectangle($im, 30, 175, 90, 235, $blue);
imagefilledrectangle($im, 120, 175, 180, 215, $cyan);
imagefilledrectangle($im, 210, 175, 270, 195, $green);
imagejpeg($im, $diagJpg, 92);
imagedestroy($im);

// ------------------------------------------------------------------
// 2. Build a valid PDF containing text + the embedded JPEG diagram
// ------------------------------------------------------------------
function buildTestPdf(string $outPdf, string $jpgPath): void
{
    $jpgBytes = file_get_contents($jpgPath);
    [$w, $h] = getimagesize($jpgPath);

    $contentStream = "BT\n/F1 14 Tf\n50 750 Td\n(Quarterly Architecture & Revenue Report) Tj\n"
        . "0 -24 Td\n(Total Q3 Target: 240 units across 3 stages.) Tj\nET\n"
        . "q\n360 0 0 195 50 500 cm\n/Im1 Do\nQ\n";

    $objs = [];
    $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objs[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objs[3] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> /XObject << /Im1 6 0 R >> >> /Contents 5 0 R >>";
    $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
    $objs[5] = "<< /Length " . strlen($contentStream) . " >>\nstream\n" . $contentStream . "\nendstream";
    $objs[6] = "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpgBytes) . " >>\nstream\n" . $jpgBytes . "\nendstream";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objs as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "$num 0 obj\n$body\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objs); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xrefPos\n%%EOF\n";
    file_put_contents($outPdf, $pdf);
}

$pdfPath = $tmpDir . DIRECTORY_SEPARATOR . 'sample_report.pdf';
buildTestPdf($pdfPath, $diagJpg);

// Test PdfReader
$pdfText = PdfReader::extract($pdfPath);
check('PdfReader extracts text and page count',
    $pdfText['page_count'] === 1 && str_contains($pdfText['full_text'], 'Quarterly Architecture'),
    json_encode($pdfText)
);

// Test PdfImageExtractor
$imgOutDir = $tmpDir . DIRECTORY_SEPARATOR . 'pdf_imgs';
$extractedImgs = PdfImageExtractor::extract($pdfPath, $imgOutDir);
check('PdfImageExtractor extracts embedded diagram JPEG',
    count($extractedImgs) >= 1 && is_file($extractedImgs[0]['path']) && $extractedImgs[0]['width'] === 480,
    json_encode($extractedImgs)
);

// Test OCRProcessor (Gemini Vision fallback when tesseract binary is absent)
$ocrRes = OCRProcessor::extractText($extractedImgs[0]['path'], true);
check('OCRProcessor reads text inside extracted diagram image',
    $ocrRes['text'] !== '' && (stripos($ocrRes['text'], 'GEMINI') !== false || stripos($ocrRes['text'], 'OCR') !== false || stripos($ocrRes['text'], 'UPLOAD') !== false),
    json_encode($ocrRes)
);

// Test Ingest::load for PDF
$pdfDs = Ingest::load($pdfPath, 'pdf', 'test_pdf_session');
check('Ingest::load loads PDF with images and OCR text',
    $pdfDs['dataset_type'] === 'document'
    && $pdfDs['doc_type'] === 'pdf'
    && ($pdfDs['info']['images_count'] ?? 0) >= 1
    && !empty($pdfDs['source_file']),
    json_encode($pdfDs['info'])
);

// Test Analyst::answer on PDF diagrams using live Gemini multimodal
$pdfResp = Analyst::answer($pdfDs, 'Analyse the diagram and numbers shown in this PDF.');
check('Analyst::answer analyses PDF diagrams & content via Gemini',
    $pdfResp['ok'] === true && !empty($pdfResp['answer']) && (stripos($pdfResp['answer'], 'OCR') !== false || stripos($pdfResp['answer'], 'UPLOAD') !== false || stripos($pdfResp['answer'], '240') !== false || !empty($pdfResp['visual_findings'])),
    json_encode($pdfResp)
);

// ------------------------------------------------------------------
// 3. Build a real .pptx file with text, table, and diagram image
// ------------------------------------------------------------------
$pptxPath = $tmpDir . DIRECTORY_SEPARATOR . 'sample_deck.pptx';
$ppt = new PhpPresentation();
$slide1 = $ppt->getActiveSlide();
$shapeText = $slide1->createRichTextShape()->setHeight(100)->setWidth(600)->setOffsetX(40)->setOffsetY(40);
$shapeText->createTextRun('Q4 Product Architecture & Sales Deck');

$tableShape = $slide1->createTableShape(2)->setHeight(120)->setWidth(400)->setOffsetX(40)->setOffsetY(160);
$r1 = $tableShape->createRow();
$r1->nextCell()->createTextRun('Quarter');
$r1->nextCell()->createTextRun('Units');
$r2 = $tableShape->createRow();
$r2->nextCell()->createTextRun('Q1');
$r2->nextCell()->createTextRun('120');
$r3 = $tableShape->createRow();
$r3->nextCell()->createTextRun('Q2');
$r3->nextCell()->createTextRun('185');

$draw = new DrawingFile();
$draw->setName('Pipeline Diagram')->setPath($diagJpg)->setHeight(180)->setOffsetX(460)->setOffsetY(140);
$slide1->addShape($draw);

$writer = PptIOFactory::createWriter($ppt, 'PowerPoint2007');
$writer->save($pptxPath);

// Test PptxReader & Ingest::load for PPTX
$pptxDs = Ingest::load($pptxPath, 'pptx', 'test_pptx_session');
check('Ingest::load loads PPTX slides, tables, and embedded images',
    $pptxDs['dataset_type'] === 'document'
    && $pptxDs['doc_type'] === 'powerpoint'
    && ($pptxDs['info']['slides'] ?? 0) === 1
    && ($pptxDs['info']['tables_count'] ?? 0) >= 1
    && ($pptxDs['info']['images_count'] ?? 0) >= 1
    && str_contains($pptxDs['full_text'], 'Q4 Product Architecture'),
    json_encode($pptxDs['info'])
);

// Test Analyst::answer on PPTX
$pptxResp = Analyst::answer($pptxDs, 'Summarize the slide, table data, and diagram in this PowerPoint.');
check('Analyst::answer analyses PowerPoint content & images via Gemini',
    $pptxResp['ok'] === true && !empty($pptxResp['answer']),
    json_encode($pptxResp)
);

// ------------------------------------------------------------------
// 4. Build a real .docx Word document with text, table, and diagram image
// ------------------------------------------------------------------
$docxPath = $tmpDir . DIRECTORY_SEPARATOR . 'sample_doc.docx';
$phpWord = new \PhpOffice\PhpWord\PhpWord();
$sec = $phpWord->addSection();
$sec->addText('Annual Security & Revenue Audit Document');
$sec->addText('All regional teams achieved above 95% compliance in Q3.');
$wTbl = $sec->addTable();
$wTbl->addRow();
$wTbl->addCell(2000)->addText('Region');
$wTbl->addCell(2000)->addText('Score');
$wTbl->addRow();
$wTbl->addCell(2000)->addText('North America');
$wTbl->addCell(2000)->addText('98');
$sec->addImage($diagJpg, ['width' => 240, 'height' => 130]);
$wordWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
$wordWriter->save($docxPath);

$docxDs = Ingest::load($docxPath, 'docx', 'test_docx_session');
check('Ingest::load loads DOCX text, tables, and embedded images',
    $docxDs['dataset_type'] === 'document'
    && $docxDs['doc_type'] === 'docx'
    && ($docxDs['info']['tables_count'] ?? 0) >= 1
    && ($docxDs['info']['images_count'] ?? 0) >= 1
    && str_contains($docxDs['full_text'], 'Annual Security'),
    json_encode($docxDs['info'])
);

$docxResp = Analyst::answer($docxDs, 'Summarize this Word document, its table, and the embedded diagram.');
check('Analyst::answer analyses DOCX content & diagrams via Gemini',
    $docxResp['ok'] === true && !empty($docxResp['answer']),
    json_encode($docxResp)
);

// ------------------------------------------------------------------
// 5. Test plain text / Markdown document ingestion
// ------------------------------------------------------------------
$mdPath = $tmpDir . DIRECTORY_SEPARATOR . 'notes.md';
file_put_contents($mdPath, "# Q4 Strategy\n\nFocus on enterprise SaaS expansion.\n\n## KPIs\n\nTarget ARR: \$3.2M.\n");
$mdDs = Ingest::load($mdPath, 'md', 'test_md_session');
check('Ingest::load loads Markdown/text documents into sections',
    $mdDs['dataset_type'] === 'document'
    && $mdDs['doc_type'] === 'md'
    && ($mdDs['info']['sections'] ?? 0) >= 2
    && str_contains($mdDs['full_text'], 'Target ARR'),
    json_encode($mdDs['info'])
);

// Clean up temporary test artifacts and test sessions
foreach (['test_pdf_session', 'test_pptx_session', 'test_docx_session', 'test_md_session'] as $s) {
    $dir = Ingest::sessionAssetsDir($s);
    if (is_dir($dir)) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
array_map('unlink', glob($imgOutDir . DIRECTORY_SEPARATOR . '*') ?: []);
@rmdir($imgOutDir);
array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: []);
@rmdir($tmpDir);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
