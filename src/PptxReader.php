<?php
namespace App;

use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\Shape\Chart;
use PhpOffice\PhpPresentation\Shape\Drawing\AbstractDrawingAdapter;
use PhpOffice\PhpPresentation\Shape\Group;
use PhpOffice\PhpPresentation\Shape\RichText;
use PhpOffice\PhpPresentation\Shape\Table;
use ZipArchive;

/**
 * Extracts slides, text, speaker notes, tables, chart series, and images
 * from PowerPoint (.pptx and .ppt) files.
 */
class PptxReader
{
    /**
     * @return array{
     *   slide_count: int,
     *   slides: array<int, array<string, mixed>>,
     *   full_text: string,
     *   tables: array<int, array<string, mixed>>,
     *   charts: array<int, array<string, mixed>>,
     *   images: array<int, array<string, mixed>>
     * }
     */
    public static function extract(string $path, string $ext, string $imageOutputDir): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('PowerPoint file cannot be read.');
        }

        if (!is_dir($imageOutputDir)) {
            @mkdir($imageOutputDir, 0775, true);
        }

        $ext = strtolower($ext);
        $slides = [];
        $tables = [];
        $charts = [];
        $images = [];
        $seenHashes = [];

        if (class_exists(IOFactory::class)) {
            try {
                $readerName = $ext === 'ppt' ? 'PowerPoint97' : 'PowerPoint2007';
                $reader = IOFactory::createReader($readerName);
                $ppt = $reader->load($path);

                foreach ($ppt->getAllSlides() as $idx => $slide) {
                    $slideNum = $idx + 1;
                    $slideTexts = [];
                    $slideTables = [];

                    self::walkShapes(
                        $slide->getShapeCollection(),
                        $slideNum,
                        $imageOutputDir,
                        $slideTexts,
                        $slideTables,
                        $charts,
                        $images,
                        $seenHashes
                    );

                    // Speaker notes
                    $noteText = '';
                    $note = $slide->getNote();
                    if ($note) {
                        $noteParts = [];
                        $dummyTables = [];
                        $dummyCharts = [];
                        $dummyImgs = [];
                        self::walkShapes(
                            $note->getShapeCollection(),
                            $slideNum,
                            $imageOutputDir,
                            $noteParts,
                            $dummyTables,
                            $dummyCharts,
                            $dummyImgs,
                            $seenHashes
                        );
                        $noteText = trim(implode("\n", $noteParts));
                    }

                    $slides[] = [
                        'slide'   => $slideNum,
                        'text'    => trim(implode("\n", array_filter($slideTexts))),
                        'notes'   => $noteText,
                        'tables'  => $slideTables,
                    ];

                    foreach ($slideTables as $t) {
                        $tables[] = $t;
                    }
                }
            } catch (\Throwable $e) {
                if ($ext === 'ppt') {
                    throw new \RuntimeException(
                        'Unable to read legacy .ppt file (' . $e->getMessage() . '). Please save as .pptx and re-upload.'
                    );
                }
            }
        }

        // For .pptx, enrich with direct ZipArchive XML extraction (SmartArt, charts, media)
        if ($ext === 'pptx' && class_exists(ZipArchive::class)) {
            self::enrichFromPptxZip($path, $imageOutputDir, $slides, $charts, $images, $seenHashes);
        }

        if (empty($slides)) {
            throw new \RuntimeException('No slides could be extracted from the PowerPoint file.');
        }

        $chunks = [];
        foreach ($slides as $s) {
            $block = "--- Slide {$s['slide']} ---\n";
            if (!empty($s['text'])) {
                $block .= $s['text'] . "\n";
            }
            if (!empty($s['notes'])) {
                $block .= "[Speaker Notes] " . $s['notes'] . "\n";
            }
            if (!empty($s['tables'])) {
                foreach ($s['tables'] as $ti => $tbl) {
                    $block .= "[Table " . ($ti + 1) . "] " . json_encode($tbl['rows'], JSON_UNESCAPED_UNICODE) . "\n";
                }
            }
            $chunks[] = trim($block);
        }

        if (!empty($charts)) {
            $chartBlock = "--- Extracted Presentation Charts ---\n";
            foreach ($charts as $c) {
                $chartBlock .= json_encode($c, JSON_UNESCAPED_UNICODE) . "\n";
            }
            $chunks[] = trim($chartBlock);
        }

        return [
            'slide_count' => count($slides),
            'slides'      => $slides,
            'full_text'   => implode("\n\n", $chunks),
            'tables'      => $tables,
            'charts'      => $charts,
            'images'      => $images,
        ];
    }

    private static function walkShapes(
        iterable $shapes,
        int $slideNum,
        string $imageOutputDir,
        array &$texts,
        array &$tables,
        array &$charts,
        array &$images,
        array &$seenHashes
    ): void {
        foreach ($shapes as $shape) {
            if ($shape instanceof Group) {
                self::walkShapes(
                    $shape->getShapeCollection(),
                    $slideNum,
                    $imageOutputDir,
                    $texts,
                    $tables,
                    $charts,
                    $images,
                    $seenHashes
                );
                continue;
            }

            if ($shape instanceof RichText) {
                $t = trim($shape->getPlainText());
                if ($t !== '') {
                    $texts[] = $t;
                }
                continue;
            }

            if (method_exists($shape, 'getText')) {
                $t = trim((string)$shape->getText());
                if ($t !== '') {
                    $texts[] = $t;
                }
            }

            if ($shape instanceof Table) {
                $rawRows = [];
                foreach ($shape->getRows() as $row) {
                    $r = [];
                    foreach ($row->getCells() as $cell) {
                        $r[] = trim($cell->getPlainText());
                    }
                    if (count(array_filter($r, fn($v) => $v !== '')) > 0) {
                        $rawRows[] = $r;
                    }
                }
                if (count($rawRows) >= 2) {
                    $headers = array_map(
                        fn($h, $i) => $h !== '' ? $h : 'Column_' . ($i + 1),
                        $rawRows[0],
                        array_keys($rawRows[0])
                    );
                    $rows = [];
                    for ($i = 1; $i < count($rawRows); $i++) {
                        $assoc = [];
                        foreach ($headers as $j => $h) {
                            $assoc[$h] = $rawRows[$i][$j] ?? null;
                        }
                        $rows[] = $assoc;
                    }
                    $tables[] = [
                        'slide'   => $slideNum,
                        'columns' => $headers,
                        'rows'    => $rows,
                    ];
                }
                continue;
            }

            if ($shape instanceof Chart) {
                $title = '';
                try {
                    $title = trim((string)$shape->getTitle()->getText());
                } catch (\Throwable $e) {
                }
                $seriesData = [];
                try {
                    $plotType = $shape->getPlotArea()->getType();
                    if ($plotType && method_exists($plotType, 'getData')) {
                        foreach ($plotType->getData() as $series) {
                            $seriesData[] = [
                                'name'   => method_exists($series, 'getTitle') ? $series->getTitle() : 'Series',
                                'values' => method_exists($series, 'getValues') ? $series->getValues() : [],
                            ];
                        }
                    }
                } catch (\Throwable $e) {
                }
                $charts[] = [
                    'slide'  => $slideNum,
                    'title'  => $title !== '' ? $title : "Slide $slideNum Chart",
                    'series' => $seriesData,
                ];
                continue;
            }

            if ($shape instanceof AbstractDrawingAdapter) {
                try {
                    $bytes = $shape->getContents();
                    $ext = strtolower($shape->getExtension() ?: 'png');
                    if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                        continue;
                    }
                    $hash = sha1($bytes);
                    if (isset($seenHashes[$hash])) {
                        continue;
                    }
                    $seenHashes[$hash] = true;

                    $filename = sprintf('pptx_s%d_%d.%s', $slideNum, count($images) + 1, $ext);
                    $dest = rtrim($imageOutputDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
                    if (file_put_contents($dest, $bytes) !== false) {
                        $info = @getimagesize($dest);
                        $images[] = [
                            'path'     => $dest,
                            'filename' => $filename,
                            'page'     => $slideNum,
                            'width'    => is_array($info) ? (int)$info[0] : 0,
                            'height'   => is_array($info) ? (int)$info[1] : 0,
                            'mime'     => $ext === 'jpg' ? 'image/jpeg' : 'image/' . $ext,
                            'source'   => 'slide_image',
                        ];
                    }
                } catch (\Throwable $e) {
                }
            }
        }
    }

    private static function enrichFromPptxZip(
        string $path,
        string $imageOutputDir,
        array &$slides,
        array &$charts,
        array &$images,
        array &$seenHashes
    ): void {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return;
        }

        // Collect XML slide text if PhpPresentation missed SmartArt/diagrams
        $slideXmlFiles = [];
        $chartXmlFiles = [];
        $mediaFiles = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                $slideXmlFiles[(int)$m[1]] = $name;
            } elseif (preg_match('#^ppt/charts/chart(\d+)\.xml$#', $name, $m)) {
                $chartXmlFiles[(int)$m[1]] = $name;
            } elseif (preg_match('#^ppt/media/.*\.(png|jpe?g|gif|webp)$#i', $name)) {
                $mediaFiles[] = $name;
            }
        }
        ksort($slideXmlFiles);
        ksort($chartXmlFiles);

        if (empty($slides) && !empty($slideXmlFiles)) {
            foreach ($slideXmlFiles as $num => $entry) {
                $xml = $zip->getFromName($entry);
                $txt = $xml ? self::extractXmlText($xml) : '';
                $slides[] = [
                    'slide'  => $num,
                    'text'   => $txt,
                    'notes'  => '',
                    'tables' => [],
                ];
            }
        } else {
            // Append any text from slide XML not already captured (e.g. grouped shapes/SmartArt)
            foreach ($slides as &$s) {
                $num = $s['slide'];
                if (isset($slideXmlFiles[$num])) {
                    $xml = $zip->getFromName($slideXmlFiles[$num]);
                    $rawTxt = $xml ? self::extractXmlText($xml) : '';
                    if ($s['text'] === '' && $rawTxt !== '') {
                        $s['text'] = $rawTxt;
                    }
                }
            }
            unset($s);
        }

        // Extract any chart XML data if charts array is empty
        if (empty($charts) && !empty($chartXmlFiles)) {
            foreach ($chartXmlFiles as $cNum => $entry) {
                $xml = $zip->getFromName($entry);
                if ($xml) {
                    $txt = self::extractXmlText($xml);
                    if ($txt !== '') {
                        $charts[] = [
                            'slide'   => $cNum,
                            'title'   => "Chart $cNum",
                            'summary' => $txt,
                        ];
                    }
                }
            }
        }

        // Extract any media files missed by shape traversal
        foreach ($mediaFiles as $entry) {
            $bytes = $zip->getFromName($entry);
            if (!is_string($bytes) || $bytes === '') {
                continue;
            }
            $hash = sha1($bytes);
            if (isset($seenHashes[$hash])) {
                continue;
            }
            $seenHashes[$hash] = true;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }
            $filename = 'pptx_media_' . (count($images) + 1) . '.' . $ext;
            $dest = rtrim($imageOutputDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
            if (file_put_contents($dest, $bytes) !== false) {
                $info = @getimagesize($dest);
                if (is_array($info) && ($info[0] < 24 || $info[1] < 24)) {
                    @unlink($dest);
                    continue;
                }
                $images[] = [
                    'path'     => $dest,
                    'filename' => $filename,
                    'page'     => 1,
                    'width'    => is_array($info) ? (int)$info[0] : 0,
                    'height'   => is_array($info) ? (int)$info[1] : 0,
                    'mime'     => $ext === 'jpg' ? 'image/jpeg' : 'image/' . $ext,
                    'source'   => 'media_asset',
                ];
            }
        }

        $zip->close();
    }

    private static function extractXmlText(string $xml): string
    {
        if (!preg_match_all('/<a:t[^>]*>(.*?)<\/a:t>/su', $xml, $matches)) {
            $stripped = trim(strip_tags(str_replace('><', '> <', $xml)));
            return preg_replace('/\s+/', ' ', $stripped) ?? '';
        }
        $lines = array_map(fn($s) => html_entity_decode(trim($s), ENT_QUOTES | ENT_XML1, 'UTF-8'), $matches[1]);
        $lines = array_values(array_filter($lines, fn($s) => $s !== ''));
        return implode("\n", $lines);
    }
}
