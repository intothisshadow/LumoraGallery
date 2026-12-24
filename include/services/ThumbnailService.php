<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Thumbnail Service
 *
 * Thumbnail generation, original-image resizing, image metadata helpers,
 * extension validation, folder scanning, and the per-image batch-add step.
 *
 * Tries the Imagick PHP extension first (preferred), falls back to GD.
 * No CLI ImageMagick dependency.
 *
 * Configuration keys used by this service:
 *   thumb_quality       — JPEG/WebP quality for generated thumbnails (1–100, default 85)
 *   thumb_width         — max thumbnail width in px (default 250)
 *   thumb_height        — max thumbnail height in px (default 250)
 *   max_upload_size_mb  — maximum original file size in MB; 0 = unlimited (default 0)
 *   max_image_width     — maximum width for stored originals in px; 0 = unlimited (default 0)
 *   max_image_height    — maximum height for stored originals in px; 0 = unlimited (default 0)
 *   allowed_extensions  — comma-separated list (default 'jpg,jpeg,png,gif,webp')
 *
 * Legacy callers use the free-function wrappers in include/thumb.php.
 * New V2 code should call ThumbnailService:: directly.
 *
 * @package    LumoraGallery
 * @subpackage Media
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.5.0
 * @see        GalleryService Album/image records this service generates thumbnails for.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class ThumbnailService
{
    // ── Thumbnail generation ──────────────────────────────────────────────────

    /**
     * Generate a thumbnail for $source, writing it to $dest.
     * Tries the Imagick PHP extension first; falls back to GD if unavailable.
     *
     * @param string $source  Absolute path to the source image.
     * @param string $dest    Absolute path where the thumbnail should be written.
     * @param int    $max_w   Maximum thumbnail width in pixels.
     * @param int    $max_h   Maximum thumbnail height in pixels.
     * @param bool   $strip   Strip metadata (EXIF, ICC profile) from the thumbnail.
     * @param int    $quality JPEG/WebP quality 1–100. 0 = read from config (thumb_quality).
     * @return bool True on success.
     */
    public static function generateThumb(
        string $source,
        string $dest,
        int    $max_w,
        int    $max_h,
        bool   $strip   = true,
        int    $quality = 0
    ): bool {
        // quality 0 means "read from config" — allows callers to override.
        if ($quality <= 0) {
            $quality = max(1, min(100, (int) LumoraConfig::get('thumb_quality', 85)));
        }

        $reason = 'no image processor (Imagick or GD) is available';
        $ok     = false;

        if (extension_loaded('imagick')) {
            $reason = '';
            $ok     = self::thumbImagick($source, $dest, $max_w, $max_h, $strip, $quality, $reason);
        } elseif (extension_loaded('gd')) {
            $reason = '';
            $ok     = self::thumbGd($source, $dest, $max_w, $max_h, $quality, $reason);
        }

        if (!$ok) {
            lumora_log_failure('Thumbnail generation failed for ' . self::logPath($source)
                . ($reason !== '' ? ': ' . $reason : ''));
        }

        return $ok;
    }

    /** A path as it should appear in a log message: relative to the gallery root. */
    private static function logPath(string $path): string
    {
        return str_starts_with($path, LUMORA_ROOT) ? substr($path, strlen(LUMORA_ROOT)) : basename($path);
    }

    /**
     * Generate a thumbnail using the Imagick PHP extension (preferred).
     *
     * - autoOrient()      corrects EXIF rotation before resizing.
     * - thumbnailImage()  high-quality Lanczos resize.
     * - [0] frame         selects the first frame of animated GIFs.
     * - Does NOT upscale: images already within bounds are only stripped/recompressed.
     *
     * @param int $quality JPEG/WebP quality 1–100.
     */
    private static function thumbImagick(
        string $source,
        string $dest,
        int    $max_w,
        int    $max_h,
        bool   $strip   = true,
        int    $quality = 85,
        string &$reason = ''
    ): bool {
        try {
            // [0] selects the first frame of animated GIFs / multi-page documents.
            $img = new \Imagick($source . '[0]');
            $img->autoOrient();

            $orig_w = $img->getImageWidth();
            $orig_h = $img->getImageHeight();

            // Only resize when the image actually exceeds the max dimensions.
            // thumbnailImage with $fit=true fits within the box preserving aspect ratio.
            if ($orig_w > $max_w || $orig_h > $max_h) {
                $img->thumbnailImage($max_w, $max_h, true);
            }

            if ($strip) {
                $img->stripImage();
            }

            $img->setImageCompressionQuality($quality);
            $img->writeImage($dest);
            $img->destroy();

            return file_exists($dest);
        } catch (\ImagickException $e) {
            $reason = $e->getMessage();
            return false;
        }
    }

    /**
     * Generate a thumbnail using the GD library (fallback).
     * Maintains aspect ratio; does not upscale.
     *
     * @param int $quality JPEG/WebP quality 1–100. PNG always uses compression level 7.
     */
    private static function thumbGd(
        string $source,
        string $dest,
        int    $max_w,
        int    $max_h,
        int    $quality = 85,
        string &$reason = ''
    ): bool {
        // Callers pass a gallery file whose name and folder they have validated.
        /** @psalm-suppress TaintedInput */
        $info = getimagesize($source);
        if (!$info) return false;

        [$src_w, $src_h, $type] = $info;

        // Reject images with excessive declared dimensions before allocating a GD
        // resource.  A crafted file can declare e.g. 50 000×50 000 px in its header
        // while containing only a few hundred bytes of payload; GD would try to
        // allocate ~10 GB of RAM before discovering the fraud.
        // Cap: 50 MP total pixels OR either axis > 15 000 px.
        $max_pixels = 50_000_000;
        if ((int) $src_w * (int) $src_h > $max_pixels || $src_w > 15_000 || $src_h > 15_000) {
            $reason = sprintf('source image is too large (%dx%d)', $src_w, $src_h);
            return false;
        }

        // Callers pass a gallery file whose name and folder they have validated.
        /** @psalm-suppress TaintedInput */
        $src = match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($source),
            IMAGETYPE_PNG  => imagecreatefrompng($source),
            IMAGETYPE_GIF  => imagecreatefromgif($source),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($source) : false,
            default        => false,
        };
        if (!$src) return false;

        $ratio = min(1.0, $max_w / $src_w, $max_h / $src_h); // no upscaling
        $dst_w = max(1, (int) round($src_w * $ratio));
        $dst_h = max(1, (int) round($src_h * $ratio));

        $dst = imagecreatetruecolor($dst_w, $dst_h);

        // Preserve transparency for PNG / GIF / WebP.
        if (in_array($type, [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
            imagefilledrectangle($dst, 0, 0, $dst_w, $dst_h, $transparent);
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dst_w, $dst_h, $src_w, $src_h);

        $ok = match ($type) {
            IMAGETYPE_JPEG => imagejpeg($dst, $dest, $quality),
            IMAGETYPE_PNG  => imagepng($dst, $dest, 7),  // PNG is lossless; 0-9 compression level
            IMAGETYPE_GIF  => imagegif($dst, $dest),
            IMAGETYPE_WEBP => function_exists('imagewebp') ? imagewebp($dst, $dest, $quality) : imagejpeg($dst, $dest, $quality),
            default        => false,
        };

        return $ok && file_exists($dest);
    }

    // ── Original image resizing ───────────────────────────────────────────────

    /**
     * Downscale an original image file in-place to fit within the given maximum
     * dimensions. Used by batchAddImage() when max_image_width or max_image_height
     * are configured.
     *
     * - Never upscales; returns true immediately if the image is already within limits.
     * - Uses a randomly-named temp file, then renames/copies it over the original
     *   so the operation is as close to atomic as possible.
     * - Uses quality 92 (high quality for originals, independent of thumb_quality).
     * - strip = false to preserve EXIF data in the stored original.
     *
     * @param string $path  Absolute filesystem path to the image file.
     * @param int    $max_w Maximum width in px. 0 = no constraint on this axis.
     * @param int    $max_h Maximum height in px. 0 = no constraint on this axis.
     * @return bool True on success or when no resize was needed; false on failure.
     */
    public static function resizeOriginal(string $path, int $max_w, int $max_h): bool
    {
        // Both limits disabled — nothing to do.
        if ($max_w <= 0 && $max_h <= 0) return true;

        [$orig_w, $orig_h] = self::getImageDimensions($path);
        if ($orig_w === 0 || $orig_h === 0) {
            lumora_log_failure('Could not resize ' . self::logPath($path) . ': its dimensions are unreadable.');
            return false;
        }

        // Treat 0 on a single axis as "no constraint": use a very large value so
        // the image is only constrained by the axis that has a real limit.
        $limit_w = $max_w > 0 ? $max_w : 65535;
        $limit_h = $max_h > 0 ? $max_h : 65535;

        // Already within limits — nothing to do.
        if ($orig_w <= $limit_w && $orig_h <= $limit_h) return true;

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR
             . 'lum_resize_' . bin2hex(random_bytes(6)) . '.' . $ext;

        // Quality 92 for high-quality originals; strip=false to preserve EXIF.
        $ok = self::generateThumb($path, $tmp, $limit_w, $limit_h, false, 92);

        if (!$ok || !file_exists($tmp)) {
            if (file_exists($tmp)) unlink($tmp);
            lumora_log_failure('Could not create a resized version of ' . self::logPath($path));
            return false;
        }

        // Try atomic rename first (fast; works when src and dest are on the same fs).
        // Fall back to copy+unlink for cross-filesystem moves (e.g. /tmp on tmpfs).
        if (!rename($tmp, $path)) {
            if (!copy($tmp, $path)) {
                unlink($tmp);
                lumora_log_failure('Could not replace ' . self::logPath($path) . ' with its resized version.');
                return false;
            }
            unlink($tmp);
        }

        return true;
    }

    // ── Image metadata ────────────────────────────────────────────────────────

    /**
     * Read image dimensions without loading the full image.
     * Returns [width, height] or [0, 0] on failure.
     *
     * @return array{int, int}
     */
    public static function getImageDimensions(string $filepath): array
    {
        if (!is_file($filepath)) return [0, 0];
        $info = getimagesize($filepath);
        return $info !== false ? [(int) $info[0], (int) $info[1]] : [0, 0];
    }

    /**
     * Return the filesize in bytes, or 0 on failure.
     */
    public static function getFilesize(string $filepath): int
    {
        if (!is_file($filepath)) return 0;
        $size = filesize($filepath);
        return $size !== false ? (int) $size : 0;
    }

    // ── Extension validation ──────────────────────────────────────────────────

    /**
     * Return the list of allowed image extensions from config.
     *
     * @return string[]
     */
    public static function getAllowedExtensions(): array
    {
        $raw = LumoraConfig::get('allowed_extensions', 'jpg,jpeg,png,gif,webp');
        return array_map('strtolower', array_map('trim', explode(',', $raw)));
    }

    /**
     * Return true if $filename has an allowed image extension AND does not
     * embed a dangerous server-side extension anywhere in its name.
     *
     * Checking only the last extension is insufficient: a file named
     * 'shell.php.jpg' would pass a naive extension test but could be
     * executed by a misconfigured web server.  This method rejects any
     * filename where any dot-separated segment matches a known
     * server-side-executable extension list.
     */
    public static function isAllowedImage(string $filename): bool
    {
        $basename = basename($filename);

        // Reject filenames that contain any server-executable extension in any
        // segment (e.g. 'shell.php.jpg', 'evil.phar.png', 'back.php3.gif').
        $dangerous = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'shtml'];
        $segments  = array_map('strtolower', explode('.', $basename));
        foreach ($segments as $segment) {
            if (in_array($segment, $dangerous, true)) {
                return false;
            }
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, self::getAllowedExtensions(), true);
    }

    // ── Batch add helpers ─────────────────────────────────────────────────────

    /**
     * Scan an album's folder for image files that are not yet in the database.
     * Skips files whose names start with any known generated prefix.
     *
     * Returns a naturally-sorted array of bare filenames.
     *
     * @return string[]
     */
    public static function scanNewImages(string $folder, int $album_id): array
    {
        $dir = lumora_album_path($folder);
        if (!is_dir($dir)) return [];

        // Fetch filenames already in DB for this album (one indexed query).
        $existing = array_flip(array_column(
            LumoraDB::fetchAll(
                'SELECT filename FROM `{PREFIX}images` WHERE album_id = ?',
                [$album_id]
            ),
            'filename'
        ));

        $skip_prefixes = [LUMORA_THUMB_PREFIX, 'normal_', 'mid_'];
        $new           = [];

        foreach (new DirectoryIterator($dir) as $file) {
            if (!$file->isFile()) continue;

            $name = $file->getFilename();

            // Use isAllowedImage() so the dangerous-extension check is enforced
            // consistently; this also covers double-extension filenames.
            if (!self::isAllowedImage($name)) continue;

            // Skip generated variants.
            foreach ($skip_prefixes as $pfx) {
                if (str_starts_with($name, $pfx)) continue 2;
            }

            if (isset($existing[$name])) continue; // already in DB

            $new[] = $name;
        }

        natsort($new);
        return array_values($new);
    }

    /**
     * Process a single image for batch-add:
     *   0. Check file size against max_upload_size_mb (skip if exceeded)
     *   1. Downscale original in-place if it exceeds max_image_width / max_image_height
     *   2. Generate thumbnail (unless a `batch_add_generate_thumb` filter returns false)
     *   3. Read dimensions and filesize (after any resize)
     *   4. Insert into DB
     *
     * @param int $uploaded_by ID of the user performing the batch add; recorded
     *                         in the new image's uploaded_by column so the
     *                         contributor role's 'edit_own_images' permission
     *                         can scope access to only images that user
     *                         uploaded (GalleryService::imageBelongsToUser()).
     *                         0 = no recorded owner (legacy callers only).
     * @param array<string, string> $options Sanitised `batch_opt[...]` values from the Batch Add form,
     *                         passed to the `batch_add_generate_thumb` filter.
     * @param bool|null $thumb_skipped Set to true when a filter suppressed thumbnail generation.
     * Returns the new image ID on success, or false on failure.
     */
    public static function batchAddImage(
        string $filename,
        string $folder,
        int $album_id,
        int $uploaded_by = 0,
        array $options = [],
        ?bool &$thumb_skipped = null
    ): int|false {
        $thumb_skipped = false;

        $original_path = lumora_album_path($folder) . $filename;
        if (!file_exists($original_path)) {
            lumora_log('error', 'Batch add: file not found: ' . self::logPath($original_path));
            return false;
        }

        // ── 0. Max upload size check ─────────────────────────────────────────
        $max_mb = (int) LumoraConfig::get('max_upload_size_mb', 0);
        if ($max_mb > 0) {
            $file_bytes = self::getFilesize($original_path);
            if ($file_bytes > $max_mb * 1024 * 1024) {
                lumora_log_failure(sprintf(
                    'Batch add: skipped %s, file size %s exceeds the limit of %d MB.',
                    self::logPath($original_path),
                    lumora_format_bytes($file_bytes),
                    $max_mb
                ));
                return false;
            }
        }

        // ── 1. Downscale original if needed ──────────────────────────────────
        $max_img_w = (int) LumoraConfig::get('max_image_width',  0);
        $max_img_h = (int) LumoraConfig::get('max_image_height', 0);
        if ($max_img_w > 0 || $max_img_h > 0) {
            self::resizeOriginal($original_path, $max_img_w, $max_img_h);
            // Failure is non-fatal: we store the original dimensions on error.
        }

        // ── 2. Generate thumbnail ────────────────────────────────────────────
        $thumb_w = (int) LumoraConfig::get('thumb_width',  250);
        $thumb_h = (int) LumoraConfig::get('thumb_height', 250);
        $thumb_p = lumora_album_path($folder) . LUMORA_THUMB_PREFIX . $filename;

        // A filter returning exactly false skips only the thumbnail; the image is still added.
        if (HookService::applyFilters('batch_add_generate_thumb', true, $filename, $folder, $album_id, $options) === false) {
            $thumb_skipped = true;
        } else {
            // Thumbnail generation is non-fatal; dimensions are still recorded.
            self::generateThumb($original_path, $thumb_p, $thumb_w, $thumb_h);
        }

        // ── 3. Read metadata (after any in-place resize) ─────────────────────
        [$width, $height] = self::getImageDimensions($original_path);
        $filesize = self::getFilesize($original_path);

        // ── 4. Insert DB record ──────────────────────────────────────────────
        $max_pos = (int) LumoraDB::fetchValue(
            'SELECT COALESCE(MAX(pos), 0) FROM `{PREFIX}images` WHERE album_id = ?',
            [$album_id]
        );

        $image_id = (int) LumoraDB::insert('images', [
            'album_id'    => $album_id,
            'uploaded_by' => $uploaded_by,
            'filename'    => $filename,
            'title'       => '',
            'filesize'    => $filesize,
            'width'       => $width,
            'height'      => $height,
            'approved'    => 1,
            'pos'         => $max_pos + 1,
            'added_at'    => date('Y-m-d H:i:s'),
        ]);
        GalleryService::refreshAlbumCounts($album_id);

        return $image_id;
    }

    // ── Category / album cover uploads ────────────────────────────────────────

    /**
     * Validate and store an uploaded category/album cover image: checks size
     * and file type the same way regular image uploads are validated, saves
     * the original under covers/{$kind}/ with a random filename, generates
     * its thumbnail, and removes the previous cover file (if any) once the
     * new one is safely in place.
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     *        A single $_FILES entry (e.g. $_FILES['cover_image']).
     * @param string      $kind         'categories' or 'albums' — selects the
     *                                  covers/ subdirectory.
     * @param string|null $old_filename Existing cover_image filename to
     *                                  remove once the new file is stored, or
     *                                  null when there is no previous cover.
     * @return array{ok: bool, filename: string|null, error: string|null}
     *         ok=true with filename set on success; ok=false with filename
     *         and error both null when no file was submitted
     *         (UPLOAD_ERR_NO_FILE — not a failure, just nothing to do);
     *         ok=false with error set on validation/processing failure.
     */
    public static function processCoverUpload(array $file, string $kind, ?string $old_filename): array
    {
        $result = self::storeCoverUpload($file, $kind, $old_filename);
        if ($result['error'] !== null) {
            lumora_log('error', 'Cover upload (' . $kind . ') rejected for '
                . basename((string) ($file['name'] ?? '')) . ': ' . $result['error']);
        }
        return $result;
    }

    /**
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     * @return array{ok: bool, filename: string|null, error: string|null}
     */
    private static function storeCoverUpload(array $file, string $kind, ?string $old_filename): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'filename' => null, 'error' => null];
        }
        if ($error !== UPLOAD_ERR_OK) {
            return [
                'ok'       => false,
                'filename' => null,
                'error'    => 'File upload error (PHP error code ' . $error . '). Please try again.',
            ];
        }

        $tmp     = (string) ($file['tmp_name'] ?? '');
        $up_name = (string) ($file['name']     ?? '');
        $up_size = (int)   ($file['size']      ?? 0);

        $max_mb = (int) LumoraConfig::get('max_upload_size_mb', 0);
        if ($max_mb > 0 && $up_size > $max_mb * 1024 * 1024) {
            return [
                'ok'       => false,
                'filename' => null,
                'error'    => 'Cover image exceeds the configured maximum size (' . $max_mb . ' MB).',
            ];
        }

        if (!self::isAllowedImage($up_name)) {
            return [
                'ok'       => false,
                'filename' => null,
                'error'    => 'File type not allowed. Permitted extensions: '
                              . implode(', ', self::getAllowedExtensions()) . '.',
            ];
        }

        if (getimagesize($tmp) === false) {
            return ['ok' => false, 'filename' => null, 'error' => 'Uploaded file is not a valid image.'];
        }

        $ext      = strtolower(pathinfo($up_name, PATHINFO_EXTENSION));
        $filename = bin2hex(random_bytes(8)) . '.' . $ext;
        $dir      = lumora_covers_path($kind);

        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            return [
                'ok'       => false,
                'filename' => null,
                'error'    => 'Could not create the covers directory. Check folder permissions.',
            ];
        }

        $dest = $dir . $filename;
        if (!move_uploaded_file($tmp, $dest)) {
            return [
                'ok'       => false,
                'filename' => null,
                'error'    => 'Could not save the uploaded file. Check folder permissions.',
            ];
        }

        $thumb_w = max(1, (int) LumoraConfig::get('thumb_width',  250));
        $thumb_h = max(1, (int) LumoraConfig::get('thumb_height', 250));
        // Thumbnail generation is non-fatal — the original cover is already
        // stored and usable even if a thumbnail couldn't be generated.
        self::generateThumb($dest, $dir . LUMORA_THUMB_PREFIX . $filename, $thumb_w, $thumb_h);

        if ($old_filename !== null && $old_filename !== '') {
            self::deleteCoverImage($kind, $old_filename);
        }

        return ['ok' => true, 'filename' => $filename, 'error' => null];
    }

    /**
     * Delete a stored cover image and its thumbnail from disk. Safe to call
     * with a filename that no longer exists (e.g. already removed).
     *
     * @param string $kind 'categories' or 'albums'.
     */
    public static function deleteCoverImage(string $kind, string $filename): void
    {
        if ($filename === '') return;

        $dir   = lumora_covers_path($kind);
        $orig  = $dir . $filename;
        $thumb = $dir . LUMORA_THUMB_PREFIX . $filename;

        if (is_file($orig))  unlink($orig);
        if (is_file($thumb)) unlink($thumb);
    }
}
