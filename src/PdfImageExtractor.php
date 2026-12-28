<?php
namespace App;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form;
use Smalot\PdfParser\XObject\Image;

/**
 * Extracts embedded images from PDF XObjects (pure PHP with GD) and renders
 * PDF pages to PNG when pdftoppm / mutool / gs / Imagick is installed.
 */
class PdfImageExtractor
{
    private const MIN_IMAGE_DIM = 24;

    /**
     * Extract embedded images and/or render PDF pages into $outputDir.
     *
     * @return array<int, array{
     *   path: string,
     *   filename: string,
     *   page: int,
     *   width: int,
     *   height: int,
     *   mime: string,
     *   source: string
     * }>
     */
    public static function extract(string $pdfPath, string $outputDir, int $maxRenderPages = 12): array
    {
        if (!is_dir($outputDir)) {
            @mkdir($outputDir, 0775, true);
        }

        $results = [];
        $seenHashes = [];

        // 1. Try rendering full PDF pages (captures vector charts, diagrams, layouts)
        $rendered = self::renderPages($pdfPath, $outputDir, $maxRenderPages);
        foreach ($rendered as $img) {
            $hash = @sha1_file($img['path']);
            if ($hash && !isset($seenHashes[$hash])) {
                $seenHashes[$hash] = true;
                $results[] = $img;
            }
        }

        // 2. Always extract embedded raster XObjects (works in pure PHP with zero binaries)
        $embedded = self::extractEmbeddedImages($pdfPath, $outputDir);
        foreach ($embedded as $img) {
            $hash = @sha1_file($img['path']);
            if ($hash && !isset($seenHashes[$hash])) {
                $seenHashes[$hash] = true;
                $results[] = $img;
            } elseif ($hash && isset($seenHashes[$hash])) {
                @unlink($img['path']);
            }
        }

        return $results;
    }

    /**
     * Render PDF pages to PNGs using pdftoppm, mutool, Ghostscript, or Imagick when available.
     */
    public static function renderPages(string $pdfPath, string $outputDir, int $maxPages = 12): array
    {
        $prefix = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . 'pdf_page';
        $rendered = [];

        if (self::findBinary('pdftoppm')) {
            $cmd = sprintf(
                '%s -png -r 150 -f 1 -l %d %s %s',
                escapeshellarg(self::findBinary('pdftoppm')),
                $maxPages,
                escapeshellarg($pdfPath),
                escapeshellarg($prefix)
            );
            @exec($cmd . (PHP_OS_FAMILY === 'Windows' ? ' 2>nul' : ' 2>/dev/null'));
            $files = glob($prefix . '-*.png') ?: [];
            natsort($files);
            foreach ($files as $file) {
                if (preg_match('/-(\d+)\.png$/', $file, $m)) {
                    $rendered[] = self::buildImageMeta($file, (int)$m[1], 'image/png', 'rendered_page');
                }
            }
            if ($rendered) {
                return $rendered;
            }
        }

        if (self::findBinary('mutool')) {
            $pattern = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . 'pdf_page_%d.png';
            $cmd = sprintf(
                '%s draw -r 150 -o %s %s 1-%d',
                escapeshellarg(self::findBinary('mutool')),
                escapeshellarg($pattern),
                escapeshellarg($pdfPath),
                $maxPages
            );
            @exec($cmd . (PHP_OS_FAMILY === 'Windows' ? ' 2>nul' : ' 2>/dev/null'));
            $files = glob(rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . 'pdf_page_*.png') ?: [];
            natsort($files);
            foreach ($files as $file) {
                if (preg_match('/_(\d+)\.png$/', $file, $m)) {
                    $rendered[] = self::buildImageMeta($file, (int)$m[1], 'image/png', 'rendered_page');
                }
            }
            if ($rendered) {
                return $rendered;
            }
        }

        if (extension_loaded('imagick')) {
            try {
                $im = new \Imagick();
                $im->setResolution(150, 150);
                $im->readImage($pdfPath);
                $count = min($im->getNumberImages(), $maxPages);
                for ($i = 0; $i < $count; $i++) {
                    $im->setIteratorIndex($i);
                    $im->setImageFormat('png');
                    $outPath = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . 'pdf_page_' . ($i + 1) . '.png';
                    $im->writeImage($outPath);
                    $rendered[] = self::buildImageMeta($outPath, $i + 1, 'image/png', 'rendered_page');
                }
                $im->clear();
                $im->destroy();
            } catch (\Throwable $e) {
                // Ignore Imagick policy/Ghostscript failures and fall back to XObject extraction
            }
        }

        return $rendered;
    }

    /**
     * Extract embedded XObject images directly from PDF using smalot/pdfparser + GD.
     */
    public static function extractEmbeddedImages(string $pdfPath, string $outputDir): array
    {
        if (!class_exists(Parser::class)) {
            return [];
        }

        $extracted = [];
        try {
            $config = new Config();
            $config->setIgnoreEncryption(true);
            $parser = new Parser([], $config);
            $pdf = $parser->parseFile($pdfPath);

            $counter = 0;
            $visitedIds = [];

            foreach ($pdf->getPages() as $pageIndex => $page) {
                $pageNum = $pageIndex + 1;
                $xobjects = $page->getXObjects();
                self::collectImagesFromXObjects($xobjects, $pageNum, $outputDir, $counter, $visitedIds, $extracted);
            }

            // Fallback: scan document-level Image XObjects if page resource map missed any
            $docImages = $pdf->getObjectsByType('XObject', 'Image');
            foreach ($docImages as $obj) {
                $oid = spl_object_id($obj);
                if (isset($visitedIds[$oid])) {
                    continue;
                }
                $visitedIds[$oid] = true;
                $saved = self::savePdfImageObject($obj, $outputDir, ++$counter, 1);
                if ($saved !== null) {
                    $extracted[] = $saved;
                }
            }
        } catch (\Throwable $e) {
            return $extracted;
        }

        return $extracted;
    }

    private static function collectImagesFromXObjects(
        array $xobjects,
        int $pageNum,
        string $outputDir,
        int &$counter,
        array &$visitedIds,
        array &$out
    ): void {
        foreach ($xobjects as $obj) {
            if (!($obj instanceof PDFObject)) {
                continue;
            }
            $oid = spl_object_id($obj);
            if (isset($visitedIds[$oid])) {
                continue;
            }
            $visitedIds[$oid] = true;

            $subtype = (string)$obj->getHeader()->get('Subtype')->getContent();
            if ($obj instanceof Image || $subtype === 'Image') {
                $saved = self::savePdfImageObject($obj, $outputDir, ++$counter, $pageNum);
                if ($saved !== null) {
                    $out[] = $saved;
                }
            } elseif ($obj instanceof Form || $subtype === 'Form') {
                $resources = $obj->get('Resources');
                if ($resources && method_exists($resources, 'has') && $resources->has('XObject')) {
                    $sub = $resources->get('XObject');
                    $elements = method_exists($sub, 'getElements')
                        ? $sub->getElements()
                        : (method_exists($sub, 'getHeader') ? $sub->getHeader()->getElements() : []);
                    if (is_array($elements)) {
                        self::collectImagesFromXObjects($elements, $pageNum, $outputDir, $counter, $visitedIds, $out);
                    }
                }
            }
        }
    }

    private static function savePdfImageObject(PDFObject $obj, string $outputDir, int $index, int $pageNum): ?array
    {
        $header = $obj->getHeader();
        $width = (int)$header->get('Width')->getContent();
        $height = (int)$header->get('Height')->getContent();

        if ($width > 0 && $height > 0 && ($width < self::MIN_IMAGE_DIM || $height < self::MIN_IMAGE_DIM)) {
            return null;
        }

        // Skip soft-mask / stencil masks that are purely alpha channels
        if ($header->has('ImageMask') && (string)$header->get('ImageMask')->getContent() === '1') {
            return null;
        }

        $content = $obj->getContent();
        if (!is_string($content) || $content === '') {
            return null;
        }

        $filters = self::getFilterNames($header);
        $base = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . sprintf('pdf_img_p%d_%d', $pageNum, $index);

        // 1. Direct JPEG stream (DCTDecode or JPEG magic bytes)
        if (in_array('DCTDecode', $filters, true) || str_starts_with($content, "\xFF\xD8\xFF")) {
            $path = $base . '.jpg';
            if (file_put_contents($path, $content) !== false) {
                return self::buildImageMeta($path, $pageNum, 'image/jpeg', 'embedded_image', $width, $height);
            }
            return null;
        }

        // 2. Direct PNG bytes if embedded as-is
        if (str_starts_with($content, "\x89PNG\r\n\x1A\n")) {
            $path = $base . '.png';
            if (file_put_contents($path, $content) !== false) {
                return self::buildImageMeta($path, $pageNum, 'image/png', 'embedded_image', $width, $height);
            }
            return null;
        }

        // 3. Reconstruct raw/FlateDecode raster pixel buffer via GD
        if (!function_exists('imagecreatetruecolor') || $width <= 0 || $height <= 0) {
            return null;
        }

        $bpc = (int)($header->get('BitsPerComponent')->getContent() ?: 8);
        $csInfo = self::resolveColorSpace($header);
        $channels = $csInfo['channels'];
        $csName = $csInfo['name'];

        $decodeParms = $header->get('DecodeParms');
        $predictor = 1;
        $predCols = $width;
        $predColors = $channels;
        $predBpc = $bpc;
        if ($decodeParms && method_exists($decodeParms, 'has')) {
            if ($decodeParms->has('Predictor')) {
                $predictor = (int)$decodeParms->get('Predictor')->getContent();
            }
            if ($decodeParms->has('Columns')) {
                $predCols = (int)$decodeParms->get('Columns')->getContent() ?: $width;
            }
            if ($decodeParms->has('Colors')) {
                $predColors = (int)$decodeParms->get('Colors')->getContent() ?: $channels;
            }
            if ($decodeParms->has('BitsPerComponent')) {
                $predBpc = (int)$decodeParms->get('BitsPerComponent')->getContent() ?: $bpc;
            }
        }

        if ($predictor >= 10) {
            $content = self::decodePngPredictor($content, $predCols, $predColors, $predBpc);
            if ($content === null) {
                return null;
            }
        }

        $im = self::pixelsToGdImage($content, $width, $height, $csName, $bpc, $csInfo['palette']);
        if (!$im) {
            return null;
        }

        $path = $base . '.png';
        $ok = @imagepng($im, $path);
        imagedestroy($im);

        if (!$ok || !is_file($path)) {
            return null;
        }

        return self::buildImageMeta($path, $pageNum, 'image/png', 'embedded_image', $width, $height);
    }

    private static function getFilterNames($header): array
    {
        if (!$header->has('Filter')) {
            return [];
        }
        $f = $header->get('Filter');
        if ($f === null) {
            return [];
        }
        $content = method_exists($f, 'getContent') ? $f->getContent() : null;
        if (is_array($content)) {
            $names = [];
            foreach ($content as $item) {
                if (is_object($item) && method_exists($item, 'getContent')) {
                    $names[] = (string)$item->getContent();
                } elseif (is_scalar($item)) {
                    $names[] = (string)$item;
                }
            }
            return $names;
        }
        $val = (string)$content;
        return $val !== '' ? [$val] : [];
    }

    private static function resolveColorSpace($header): array
    {
        $cs = $header->get('ColorSpace');
        $content = $cs ? $cs->getContent() : '';
        $palette = null;

        if (is_array($content) && !empty($content)) {
            $first = (string)($content[0] ?? '');
            if ($first === 'Indexed' && count($content) >= 4) {
                $lookup = $content[3];
                if ($lookup instanceof PDFObject) {
                    $palette = $lookup->getContent();
                } elseif (is_string($lookup)) {
                    $palette = $lookup;
                }
                return ['name' => 'Indexed', 'channels' => 1, 'palette' => $palette];
            }
            $name = $first;
        } else {
            $name = (string)$content;
        }

        if ($name === 'DeviceGray' || $name === 'CalGray') {
            return ['name' => 'DeviceGray', 'channels' => 1, 'palette' => null];
        }
        if ($name === 'DeviceCMYK') {
            return ['name' => 'DeviceCMYK', 'channels' => 4, 'palette' => null];
        }
        return ['name' => 'DeviceRGB', 'channels' => 3, 'palette' => null];
    }

    private static function decodePngPredictor(string $data, int $columns, int $colors, int $bpc): ?string
    {
        $bytesPerPixel = max(1, (int)ceil(($colors * $bpc) / 8));
        $rowBytes = (int)ceil(($columns * $colors * $bpc) / 8);
        $stride = $rowBytes + 1;
        $len = strlen($data);
        if ($stride <= 1 || $len < $stride) {
            return $data;
        }

        $rows = intdiv($len, $stride);
        $out = '';
        $prevRow = str_repeat("\x00", $rowBytes);

        for ($r = 0; $r < $rows; $r++) {
            $offset = $r * $stride;
            $filter = ord($data[$offset]);
            $scanline = substr($data, $offset + 1, $rowBytes);
            $decoded = '';

            for ($i = 0; $i < $rowBytes; $i++) {
                $x = ord($scanline[$i]);
                $a = ($i >= $bytesPerPixel) ? ord($decoded[$i - $bytesPerPixel]) : 0;
                $b = ord($prevRow[$i]);
                $c = ($i >= $bytesPerPixel) ? ord($prevRow[$i - $bytesPerPixel]) : 0;

                $val = match ($filter) {
                    0 => $x,
                    1 => ($x + $a) & 0xFF,
                    2 => ($x + $b) & 0xFF,
                    3 => ($x + (($a + $b) >> 1)) & 0xFF,
                    4 => ($x + self::paethPredictor($a, $b, $c)) & 0xFF,
                    default => $x,
                };
                $decoded .= chr($val);
            }

            $out .= $decoded;
            $prevRow = $decoded;
        }

        return $out;
    }

    private static function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }
        return ($pb <= $pc) ? $b : $c;
    }

    private static function pixelsToGdImage(
        string $pixels,
        int $width,
        int $height,
        string $colorSpace,
        int $bpc,
        ?string $palette
    ) {
        if ($bpc !== 8 && $bpc !== 1) {
            return null;
        }

        $im = imagecreatetruecolor($width, $height);
        if (!$im) {
            return null;
        }

        $len = strlen($pixels);
        $pos = 0;

        if ($bpc === 1) {
            $rowBytes = (int)ceil($width / 8);
            if ($len < $rowBytes * $height) {
                imagedestroy($im);
                return null;
            }
            $white = imagecolorallocate($im, 255, 255, 255);
            $black = imagecolorallocate($im, 0, 0, 0);
            for ($y = 0; $y < $height; $y++) {
                $rowOff = $y * $rowBytes;
                for ($x = 0; $x < $width; $x++) {
                    $byte = ord($pixels[$rowOff + intdiv($x, 8)]);
                    $bit = ($byte >> (7 - ($x % 8))) & 1;
                    imagesetpixel($im, $x, $y, $bit ? $white : $black);
                }
            }
            return $im;
        }

        $channels = match ($colorSpace) {
            'DeviceGray', 'Indexed' => 1,
            'DeviceCMYK' => 4,
            default => 3,
        };

        if ($len < ($width * $height * $channels)) {
            imagedestroy($im);
            return null;
        }

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($colorSpace === 'DeviceRGB') {
                    $r = ord($pixels[$pos++]);
                    $g = ord($pixels[$pos++]);
                    $b = ord($pixels[$pos++]);
                } elseif ($colorSpace === 'DeviceGray') {
                    $v = ord($pixels[$pos++]);
                    $r = $g = $b = $v;
                } elseif ($colorSpace === 'DeviceCMYK') {
                    $c = ord($pixels[$pos++]) / 255;
                    $m = ord($pixels[$pos++]) / 255;
                    $yk = ord($pixels[$pos++]) / 255;
                    $k = ord($pixels[$pos++]) / 255;
                    $r = (int)round(255 * (1 - $c) * (1 - $k));
                    $g = (int)round(255 * (1 - $m) * (1 - $k));
                    $b = (int)round(255 * (1 - $yk) * (1 - $k));
                } elseif ($colorSpace === 'Indexed' && is_string($palette)) {
                    $idx = ord($pixels[$pos++]) * 3;
                    $r = isset($palette[$idx]) ? ord($palette[$idx]) : 0;
                    $g = isset($palette[$idx + 1]) ? ord($palette[$idx + 1]) : 0;
                    $b = isset($palette[$idx + 2]) ? ord($palette[$idx + 2]) : 0;
                } else {
                    imagedestroy($im);
                    return null;
                }
                $col = ($r << 16) | ($g << 8) | $b;
                imagesetpixel($im, $x, $y, $col);
            }
        }

        return $im;
    }

    private static function buildImageMeta(
        string $path,
        int $pageNum,
        string $mime,
        string $source,
        int $w = 0,
        int $h = 0
    ): array {
        if (($w === 0 || $h === 0) && function_exists('getimagesize')) {
            $info = @getimagesize($path);
            if (is_array($info)) {
                $w = (int)$info[0];
                $h = (int)$info[1];
            }
        }

        return [
            'path'     => $path,
            'filename' => basename($path),
            'page'     => $pageNum,
            'width'    => $w,
            'height'   => $h,
            'mime'     => $mime,
            'source'   => $source,
        ];
    }

    private static function findBinary(string $name): ?string
    {
        if (!function_exists('exec')) {
            return null;
        }
        $cmd = PHP_OS_FAMILY === 'Windows'
            ? 'where ' . escapeshellarg($name) . ' 2>nul'
            : 'command -v ' . escapeshellarg($name) . ' 2>/dev/null';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        if ($code === 0 && !empty($out[0])) {
            return trim($out[0]);
        }
        return null;
    }
}
