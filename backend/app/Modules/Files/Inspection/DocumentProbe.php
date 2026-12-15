<?php

namespace App\Modules\Files\Inspection;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Deep structural inspection of one stored document (AIT-024).
 *
 * Runs ONLY inside the isolated inspector subprocess (bin/inspect-document.php),
 * never in a web request or queue worker process: parsing untrusted PDFs and
 * decoding images can use a lot of CPU and memory, and a parser crash must
 * not take the application down. The class has no framework dependencies;
 * all limits are passed in by the parent process.
 *
 * Returns ['ok' => true, 'page_count' => int, 'image_width' => ?int,
 * 'image_height' => ?int] or ['ok' => false, 'code' => string]. Nothing in
 * the file is executed or rendered. This is validation, not malware scanning.
 */
final class DocumentProbe
{
    /**
     * @param  array{max_pages: int, max_image_pixels: int, max_image_dimension: int, pdf_decode_memory_bytes: int}  $limits
     * @return array{ok: bool, code?: string, page_count?: int, image_width?: ?int, image_height?: ?int}
     */
    public function inspect(string $path, string $mime, array $limits): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return ['ok' => false, 'code' => 'FILE_UNREADABLE'];
        }

        return match ($mime) {
            'application/pdf' => $this->pdf($path, $limits),
            'image/jpeg', 'image/png', 'image/webp' => $this->image($path, $mime, $limits),
            default => ['ok' => false, 'code' => 'FILE_TYPE_NOT_ALLOWED'],
        };
    }

    /**
     * @param  array{max_pages: int, pdf_decode_memory_bytes: int}  $limits
     * @return array{ok: bool, code?: string, page_count?: int, image_width?: null, image_height?: null}
     */
    private function pdf(string $path, array $limits): array
    {
        $content = (string) file_get_contents($path);

        if (! str_starts_with(ltrim(substr($content, 0, 1024)), '%PDF-') || ! str_contains(substr($content, -2048), '%%EOF')) {
            return ['ok' => false, 'code' => 'FILE_UNREADABLE'];
        }

        // Encrypted documents cannot be inspected safely.
        // PDF names may escape characters (/Encr#79pt): decode #xx before matching.
        $names = preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn ($m) => chr((int) hexdec($m[1])), $content) ?? $content;

        if (preg_match('/\/Encrypt\s*(\d+\s+\d+\s+R|<<)/', $names) === 1) {
            return ['ok' => false, 'code' => 'FILE_ENCRYPTED'];
        }

        unset($content, $names);

        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit($limits['pdf_decode_memory_bytes']);

        try {
            $pages = count((new Parser([], $config))->parseFile($path)->getPages());
        } catch (Throwable $exception) {
            return ['ok' => false, 'code' => str_contains(strtolower($exception->getMessage()), 'secured') ? 'FILE_ENCRYPTED' : 'FILE_UNREADABLE'];
        }

        if ($pages < 1) {
            return ['ok' => false, 'code' => 'FILE_UNREADABLE'];
        }

        if ($pages > $limits['max_pages']) {
            return ['ok' => false, 'code' => 'TOO_MANY_PAGES'];
        }

        return ['ok' => true, 'page_count' => $pages, 'image_width' => null, 'image_height' => null];
    }

    /**
     * @param  array{max_image_pixels: int, max_image_dimension: int}  $limits
     * @return array{ok: bool, code?: string, page_count?: int, image_width?: int, image_height?: int}
     */
    private function image(string $path, string $mime, array $limits): array
    {
        $info = @getimagesize($path);

        if ($info === false || ($info['mime'] ?? null) !== $mime) {
            return ['ok' => false, 'code' => 'FILE_UNREADABLE'];
        }

        [$width, $height] = $info;

        // Decompression bomb guard: dimensions come from the header, before decoding.
        if ($width < 1 || $height < 1 || $width > $limits['max_image_dimension'] || $height > $limits['max_image_dimension']
            || $width * $height > $limits['max_image_pixels']) {
            return ['ok' => false, 'code' => 'IMAGE_TOO_LARGE'];
        }

        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
        };

        if ($image === false) {
            return ['ok' => false, 'code' => 'FILE_UNREADABLE'];
        }

        unset($image);

        return ['ok' => true, 'page_count' => 1, 'image_width' => $width, 'image_height' => $height];
    }
}
