<?php

// Ensure this endpoint always returns JSON.
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';

use App\ChartBuilder;
use App\Ingest;
use App\Insights;
use App\QueryEngine;

session_start();

try {
    if (
        !isset($_FILES['file']) ||
        $_FILES['file']['error'] !== UPLOAD_ERR_OK
    ) {
        throw new RuntimeException(
            'No file received or upload failed. Check upload_max_filesize and post_max_size in php.ini.'
        );
    }

    $f = $_FILES['file'];

    if ($f['size'] > MAX_UPLOAD_MB * 1024 * 1024) {
        throw new RuntimeException(
            'File too large (max ' . MAX_UPLOAD_MB . ' MB).'
        );
    }

    $ext = strtolower(
        pathinfo($f['name'], PATHINFO_EXTENSION)
    );

    $allowed = ['csv', 'xlsx', 'xls', 'pdf', 'pptx', 'ppt', 'docx', 'doc', 'odt', 'rtf', 'txt', 'md', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp', 'img'];
    if (!in_array($ext, $allowed, true)) {
        throw new RuntimeException(
            'Unsupported file format. Accepted: CSV, Excel (.xlsx/.xls), PDF (.pdf), Word/Docs (.docx/.doc/.odt/.rtf/.txt/.md), PowerPoint (.pptx/.ppt), and Images (.png/.jpg/.jpeg/.webp/.gif/.bmp/.img).'
        );
    }

    if (!is_dir(UPLOAD_DIR)) {
        if (!mkdir(UPLOAD_DIR, 0775, true) && !is_dir(UPLOAD_DIR)) {
            throw new RuntimeException('Unable to create upload directory.');
        }
    }

    $tmp = UPLOAD_DIR . '/' . bin2hex(random_bytes(8)) . '.' . $ext;

    if (!move_uploaded_file($f['tmp_name'], $tmp)) {
        throw new RuntimeException('Unable to move uploaded file.');
    }

    $sid = session_id();

    try {
        $ds = Ingest::load($tmp, $ext, $sid);
    } finally {
        if (file_exists($tmp)) {
            @unlink($tmp);
        }
    }

    Ingest::save($sid, $ds);

    $_SESSION['history'] = [];
    $_SESSION['filename'] = basename($f['name']);

    if (($ds['dataset_type'] ?? 'tabular') === 'document') {
        $images = array_map(fn($img) => [
            'filename'    => $img['filename'],
            'page'        => $img['page'] ?? 1,
            'width'       => $img['width'] ?? 0,
            'height'      => $img['height'] ?? 0,
            'source'      => $img['source'] ?? 'image',
            'ocr_engine'  => $img['ocr_engine'] ?? 'none',
            'ocr_preview' => mb_substr((string)($img['ocr_text'] ?? ''), 0, 160),
            'url'         => 'asset.php?f=' . rawurlencode($img['filename']),
        ], $ds['images'] ?? []);

        $outline = [];
        $docType = $ds['doc_type'] ?? 'pdf';
        if ($docType === 'pdf') {
            foreach (array_slice($ds['pages'] ?? [], 0, 16) as $p) {
                $outline[] = [
                    'label'   => 'Page ' . $p['page'],
                    'badge'   => 'PAGE',
                    'excerpt' => mb_substr(trim((string)$p['text']), 0, 260),
                ];
            }
        } elseif ($docType === 'powerpoint') {
            foreach (array_slice($ds['slides'] ?? [], 0, 16) as $s) {
                $outline[] = [
                    'label'   => 'Slide ' . $s['slide'],
                    'badge'   => 'SLIDE',
                    'excerpt' => mb_substr(trim((string)$s['text']), 0, 260),
                ];
            }
        } elseif ($docType === 'image') {
            $imgInfo = $ds['images'][0] ?? [];
            $dims = (!empty($imgInfo['width']) && !empty($imgInfo['height']))
                ? "{$imgInfo['width']}×{$imgInfo['height']}px"
                : 'Image';
            $ocrPreview = trim((string)($ds['ocr_text'] ?? ''));
            $outline[] = [
                'label'   => 'Uploaded Image (' . $dims . ')',
                'badge'   => 'IMAGE',
                'excerpt' => $ocrPreview !== '' ? mb_substr($ocrPreview, 0, 260) : 'Visual image ready for Gemini Q&A.',
            ];
        } else {
            foreach (array_slice($ds['sections'] ?? [], 0, 16) as $sec) {
                $outline[] = [
                    'label'   => $sec['title'] ?? ('Section ' . $sec['section']),
                    'badge'   => 'SECTION',
                    'excerpt' => mb_substr(trim((string)$sec['text']), 0, 260),
                ];
            }
        }

        $docInsights = [];
        $unitCount = $ds['info']['pages'] ?? $ds['info']['slides'] ?? $ds['info']['sections'] ?? 0;
        $docInsights[] = [
            'title' => 'Document Indexed',
            'text'  => sprintf(
                'Extracted %d %s and ~%s words (%s).',
                $unitCount,
                $docType === 'pdf' ? 'pages' : ($docType === 'powerpoint' ? 'slides' : ($docType === 'image' ? 'image' : 'sections')),
                number_format((int)($ds['info']['word_count'] ?? 0)),
                strtoupper($docType)
            ),
        ];
        $docInsights[] = [
            'title' => 'Diagrams & Visuals',
            'text'  => count($images) > 0
                ? sprintf('Detected %d embedded/rendered image(s) ready for Gemini diagram & visual analysis.', count($images))
                : ($docType === 'pdf'
                    ? 'PDF attached natively for multimodal inspection of vector diagrams, charts, and layout.'
                    : 'No raster images detected; text and structured sections are indexed for Q&A.'),
        ];
        $docInsights[] = [
            'title' => 'OCR & Table Status',
            'text'  => sprintf(
                'OCR processed %d image(s) (%s). Found %d structured table(s).',
                (int)($ds['info']['ocr_count'] ?? 0),
                $ds['info']['ocr_engine'] ?? 'none',
                (int)($ds['info']['tables_count'] ?? 0)
            ),
        ];

        json_response([
            'ok'                => true,
            'mode'              => 'document',
            'doc_type'          => $docType,
            'ext'               => strtoupper($ext),
            'file'              => basename($f['name']),
            'info'              => $ds['info'],
            'outline'           => $outline,
            'images'            => array_slice($images, 0, 16),
            'columns'           => $ds['columns'] ?? [],
            'preview'           => array_slice($ds['rows'] ?? [], 0, 10),
            'overview_insights' => $docInsights,
        ]);
    }

    // Build instant overview chart + AI insights for tabular uploads
    $overviewChart = null;
    $overviewTitle = 'Dataset Overview Chart';
    $overviewInsights = [];
    try {
        $engine = new QueryEngine($ds);
        $plans = Insights::summaryPlans($ds);
        // Prefer time series chart if available, otherwise category chart
        usort($plans, fn($a, $b) => (($b['chart'] ?? '') === 'line' ? 1 : 0) <=> (($a['chart'] ?? '') === 'line' ? 1 : 0));
        foreach ($plans as $p) {
            $res = $engine->run($p);
            $notes = Insights::analyse($res);
            foreach ($notes as $n) {
                $overviewInsights[] = $n;
            }
            if ($overviewChart === null) {
                $built = ChartBuilder::build($p, $res);
                if ($built !== null) {
                    $overviewChart = $built;
                    $overviewTitle = $p['title'] ?? $overviewTitle;
                }
            }
        }
    } catch (\Throwable $e) {
        // Non-fatal: preview still succeeds
    }

    $insightCards = [];
    if (!empty($overviewInsights)) {
        $insightCards[] = ['title' => 'Key Findings', 'text' => $overviewInsights[0]];
        if (isset($overviewInsights[1])) {
            $insightCards[] = ['title' => 'Important Trends', 'text' => $overviewInsights[1]];
        }
        if (isset($overviewInsights[2])) {
            $insightCards[] = ['title' => 'Anomaly Indicators', 'text' => $overviewInsights[2]];
        }
    } else {
        $insightCards[] = [
            'title' => 'Key Findings',
            'text'  => sprintf('Indexed %s clean rows across %d columns.', number_format($ds['info']['rows']), $ds['info']['columns']),
        ];
        $insightCards[] = [
            'title' => 'Data Quality',
            'text'  => sprintf('%d duplicates removed, %d blank cells handled.', $ds['info']['duplicates_removed'], $ds['info']['missing_cells']),
        ];
    }

    json_response([
        'ok'                => true,
        'mode'              => 'tabular',
        'ext'               => strtoupper($ext),
        'file'              => basename($f['name']),
        'info'              => $ds['info'],
        'schema'            => array_map(
            fn($c) => [
                'name' => $c,
                'type' => $ds['types'][$c]
            ],
            $ds['columns']
        ),
        'columns'           => $ds['columns'],
        'preview'           => array_slice($ds['rows'], 0, 10),
        'overview_chart'    => $overviewChart,
        'overview_title'    => $overviewTitle,
        'overview_insights' => array_slice($insightCards, 0, 3),
    ]);

} catch (Throwable $e) {

    error_log('Upload error: ' . $e->getMessage());

    json_response([
        'ok'    => false,
        'error' => $e->getMessage()
    ], 400);
}
