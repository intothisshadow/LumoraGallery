<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Core Functions
 *
 * Utility helpers and legacy forwarding wrappers for service classes. New
 * V2 code should call the service classes directly (LumoraConfig::,
 * GalleryService::) rather than these wrappers.
 *
 * @package    LumoraGallery
 * @subpackage Core
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.0.0
 * @see        GalleryService Service class the legacy query wrappers delegate to.
 * @see        LumoraConfig Service class the legacy config wrappers delegate to.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

// ── Config wrappers (delegate to LumoraConfig) ────────────────────────────────

/**
 * Load all rows from {PREFIX}config into the in-memory cache.
 * Called once per request by bootstrap.php after DB connection.
 */
function lumora_load_config(): void
{
    LumoraConfig::load();
}

/**
 * Get a config value from the in-memory cache.
 */
function lumora_config(string $key, mixed $default = null): mixed
{
    return LumoraConfig::get($key, $default);
}

/**
 * Persist a config value to DB and update the in-memory cache.
 */
function lumora_set_config(string $key, mixed $value): void
{
    LumoraConfig::set($key, $value);
}

// ── Session ────────────────────────────────────────────────────────────────────

/**
 * Start a session with hardened cookie settings if none is active.
 * Public pages call this only when session data is actually needed, so an
 * anonymous visitor's response stays cacheable.
 */
function lumora_ensure_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ── Activity logging ──────────────────────────────────────────────────────────

/**
 * Log an event according to the configured log_mode.
 *
 * 'off'    — nothing is written.
 * 'errors' — only 'error' events, to the PHP error log and {PREFIX}log.
 * 'all'    — every event, to both.
 *
 * @param string $type    Short event category: 'visit', 'error', 'info'.
 * @param string $message Human-readable description of the event.
 */
function lumora_log(string $type, string $message): void
{
    $mode = lumora_config('log_mode', 'off');
    if ($mode === 'off') return;

    if ($mode === 'errors' && $type !== 'error') return;

    error_log('Lumora [' . $type . ']: ' . $message);

    LogService::writeSystemLog($type, $message, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

/**
 * Log a failed operation. Unlike lumora_log(), it still reaches the PHP error
 * log when logging is off.
 */
function lumora_log_failure(string $message): void
{
    if (lumora_config('log_mode', 'off') === 'off') {
        error_log('Lumora: ' . $message);
        return;
    }
    lumora_log('error', $message);
}

// ── Output helpers ────────────────────────────────────────────────────────────

/**
 * HTML-escape a value for safe output.
 */
function h(mixed $str): string
{
    return htmlspecialchars((string) $str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Redirect and exit.
 */
function lumora_redirect(string $url, int $code = 302): never
{
    header('Location: ' . $url, true, $code);
    exit;
}

/**
 * Validate a user-supplied "redirect back to" path and return a safe
 * destination: either the validated path itself, or $default when the
 * supplied value is empty or unsafe.
 *
 * A path is considered safe only when it starts with exactly one '/'
 * (a same-site absolute path) and not two or more — "//evil.com" or
 * "/\evil.com" also begin with '/' but browsers resolve them as a
 * protocol-relative URL to an external host, which a naive
 * `str_starts_with($redirect, '/')` check does not catch.
 *
 * @psalm-taint-specialize
 * @psalm-taint-escape redirect
 * @psalm-taint-escape header
 * @psalm-taint-escape url_scheme
 * @psalm-taint-escape url_component
 * @psalm-taint-escape url_path
 */
function lumora_safe_redirect_target(string $redirect, string $default): string
{
    if (
        $redirect !== ''
        && str_starts_with($redirect, '/')
        && !str_starts_with($redirect, '//')
        && !str_starts_with($redirect, '/\\')
    ) {
        return $redirect;
    }
    return $default;
}

// ── Integer input validation ──────────────────────────────────────────────────

/**
 * Cast and clamp an untrusted value to int. Returns $default if out of range.
 */
function lumora_int(mixed $value, int $default = 0, int $min = 0, int $max = PHP_INT_MAX): int
{
    $v = (int) $value;
    return ($v >= $min && $v <= $max) ? $v : $default;
}

// ── ZIP archive helpers ───────────────────────────────────────────────────────

/**
 * Check whether a ZIP entry name could escape the extraction directory:
 * a path-traversal sequence, an absolute path, a Windows-style backslash,
 * or a null byte.
 */
function lumora_is_unsafe_zip_entry_name(string $name): bool
{
    return str_contains($name, '..')
        || str_starts_with($name, '/')
        || str_contains($name, '\\')
        || str_contains($name, "\0");
}

// ── Path & URL helpers ────────────────────────────────────────────────────────

/**
 * Gallery base URL with trailing slash.
 */
function lumora_base_url(): string
{
    return rtrim((string) lumora_config('base_url', ''), '/') . '/';
}

/**
 * Absolute filesystem path to an album folder, with trailing separator.
 */
function lumora_album_path(string $folder): string
{
    return LUMORA_ALBUMS_PATH . $folder . DIRECTORY_SEPARATOR;
}

/**
 * Public URL to an album folder, with trailing slash.
 * Each path segment is percent-encoded individually; forward slashes are
 * preserved as path separators so nested folders resolve correctly.
 */
function lumora_album_url(string $folder): string
{
    $encoded = implode('/', array_map('rawurlencode', explode('/', $folder)));
    return lumora_base_url() . 'albums/' . $encoded . '/';
}

/**
 * Absolute filesystem path to a covers/ subdirectory, with trailing separator.
 *
 * @param string $kind 'categories' or 'albums' — selects the subdirectory
 *                      uploaded category/album cover images are stored under.
 */
function lumora_covers_path(string $kind): string
{
    return LUMORA_COVERS_PATH . $kind . DIRECTORY_SEPARATOR;
}

/**
 * Public URL to a covers/ subdirectory, with trailing slash.
 *
 * @param string $kind 'categories' or 'albums'.
 */
function lumora_covers_url(string $kind): string
{
    return lumora_base_url() . 'covers/' . rawurlencode($kind) . '/';
}

/**
 * Resolve the admin-only `?theme=` preview for the current request.
 * The configured theme is never changed.
 *
 * @return array{theme: string, requested: string|null, valid: bool}
 */
function lumora_theme_preview_state(): array
{
    static $state = null;
    if ($state !== null) return $state;

    $configured = (string) (lumora_config('theme', ThemeService::BUNDLED_THEME) ?: ThemeService::BUNDLED_THEME);
    $requested  = $_GET['theme'] ?? null;

    if (is_string($requested) && $requested !== '' && lumora_is_admin()) {
        $valid = in_array($requested, lumora_list_themes(), true);
        $state = [
            'theme'     => $valid ? $requested : $configured,
            'requested' => $requested,
            'valid'     => $valid,
        ];
        return $state;
    }

    $state = ['theme' => $configured, 'requested' => null, 'valid' => false];
    return $state;
}

/** Get the active theme for the current request. */
function lumora_active_theme(): string
{
    return lumora_theme_preview_state()['theme'];
}

/**
 * Admin-only notice banner for the current theme-preview state, or ''
 * when there is nothing to show.
 */
function lumora_theme_preview_notice(): string
{
    $s = lumora_theme_preview_state();
    if ($s['requested'] === null) return '';

    if (!$s['valid']) {
        return '<div class="alert alert-warning lum-theme-preview-notice py-2 px-3 mb-3">'
            . 'Theme preview: <code>' . h($s['requested']) . '</code> was not found &mdash; showing the active theme instead.'
            . '</div>';
    }

    return '<div class="alert alert-info lum-theme-preview-notice py-2 px-3 mb-3">'
        . 'Previewing theme: <strong>' . h($s['theme']) . '</strong> &mdash; only visible to you; the active theme is unchanged for everyone else.'
        . '</div>';
}

/**
 * Preserve the active theme-preview parameter in internal gallery URLs.
 */
function lumora_theme_preview_link(string $url): string
{
    $s = lumora_theme_preview_state();
    if (!$s['valid']) {
        return $url;
    }

    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . 'theme=' . rawurlencode($s['theme']);
}

/**
 * URL to a theme's directory, with trailing slash.
 */
function lumora_theme_url(string $theme = ''): string
{
    if ($theme === '') $theme = lumora_active_theme();
    return lumora_base_url() . 'themes/' . rawurlencode($theme) . '/';
}

/**
 * Filesystem path to a theme's directory, with trailing separator.
 */
function lumora_theme_path(string $theme = ''): string
{
    if ($theme === '') $theme = lumora_active_theme();
    return LUMORA_THEMES_PATH . $theme . DIRECTORY_SEPARATOR;
}

/**
 * List installed theme names (directories containing a template.html).
 * Returns a sorted array of theme name strings.
 */
function lumora_list_themes(): array
{
    if (!is_dir(LUMORA_THEMES_PATH)) return [];
    $themes = [];
    foreach (new DirectoryIterator(LUMORA_THEMES_PATH) as $item) {
        if ($item->isDir() && !$item->isDot()) {
            $name = $item->getFilename();
            if (file_exists($item->getPathname() . DIRECTORY_SEPARATOR . 'template.html')) {
                $themes[] = $name;
            }
        }
    }
    sort($themes);
    return $themes;
}

/**
 * Find the theme's primary stylesheet from its template.html.
 * Theme metadata is read from this stylesheet's header.
 *
 * @return string|null Absolute filesystem path, or null if none could be found.
 */
function lumora_theme_primary_stylesheet(string $theme): ?string
{
    $tpl_path = lumora_theme_path($theme) . 'template.html';
    if (!is_readable($tpl_path)) return null;

    // The theme name is the configured theme or one from the installed-theme list.
    /** @psalm-suppress TaintedInput */
    $html = file_get_contents($tpl_path, false, null, 0, 16384);
    if ($html === false) return null;

    if (!preg_match('/\{THEME_URL\}([A-Za-z0-9_\-.]+\.css)/', $html, $m)) {
        return null;
    }

    $css_path = lumora_theme_path($theme) . $m[1];
    return is_readable($css_path) ? $css_path : null;
}

/**
 * Read WordPress-style theme metadata from the primary stylesheet.
 *
 * `version`/`requires` come from optional `Version:` / `Requires at least:`
 * headers; empty when absent (an "unversioned" theme).
 *
 * @return array{name: string, author: string, design_uri: string, version: string, requires: string}
 */
function lumora_get_theme_meta(string $theme): array
{
    $meta = [
        'name'       => $theme,
        'author'     => '',
        'design_uri' => '',
        'version'    => '',
        'requires'   => '',
    ];

    $css_path = lumora_theme_primary_stylesheet($theme);
    if ($css_path === null) return $meta;

    // The theme name is the configured theme or one from the installed-theme list.
    /** @psalm-suppress TaintedInput */
    $head = file_get_contents($css_path, false, null, 0, 8192);
    if ($head === false) return $meta;

    if (!preg_match('#/\*(.*?)\*/#s', $head, $m)) return $meta;
    $comment = $m[1];

    $fields = [
        'name' => 'Theme Name', 'author' => 'Author', 'design_uri' => 'Design URI',
        'version' => 'Version', 'requires' => 'Requires at least',
    ];
    foreach ($fields as $key => $label) {
        if (preg_match('/^[ \t*]*' . preg_quote($label, '/') . '\s*:\s*(.+)$/mi', $comment, $mm)) {
            $value = trim($mm[1]);
            if ($value !== '') $meta[$key] = $value;
        }
    }

    return $meta;
}

// ── Formatting ────────────────────────────────────────────────────────────────

/**
 * Format bytes to a human-readable string (B / KB / MB / GB).
 */
function lumora_format_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)   return number_format($bytes / 1048576,   1) . ' MB';
    if ($bytes >= 1024)      return number_format($bytes / 1024,      1) . ' KB';
    return $bytes . ' B';
}

/**
 * Return a human-readable duration string for a past Unix timestamp.
 *
 * Produces strings suitable for appending " ago" at the call site:
 * "less than a minute", "3 minutes", "2 hours", "4 days".
 *
 * @param int $timestamp Unix timestamp of the past moment.
 */
function human_time_diff(int $timestamp): string
{
    $diff = max(0, time() - $timestamp);
    if ($diff < 60) {
        return 'less than a minute';
    }
    $mins = (int) ($diff / 60);
    if ($diff < 3600) {
        return $mins . ' minute' . ($mins !== 1 ? 's' : '');
    }
    $hours = (int) ($diff / 3600);
    if ($diff < 86400) {
        return $hours . ' hour' . ($hours !== 1 ? 's' : '');
    }
    $days = (int) ($diff / 86400);
    return $days . ' day' . ($days !== 1 ? 's' : '');
}

/**
 * Generate a zero-padded album folder name from an album ID, e.g. "00042".
 */
function lumora_generate_folder(int $id): string
{
    return sprintf('%05d', $id);
}

/**
 * Sanitize a user-supplied album folder path.
 *
 * Allowed per-segment characters: letters, digits, hyphens, underscores, dots.
 * Strips path traversal (. and ..) and hidden-directory segments (leading dot).
 *
 * Invalid characters become path separators rather than being removed,
 * preventing adjacent segments from being accidentally joined into a new
 * ".." sequence that the traversal filter wouldn't otherwise catch.
 *
 * @return string Clean relative path, or '' if nothing safe remains.
 *
 * @psalm-taint-specialize
 * @psalm-taint-escape file
 */
function lumora_sanitize_folder(string $raw): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_\-\.\/]/', '/', $raw);
    $clean = (string) preg_replace('#/+#', '/', (string) $clean);
    $clean = trim((string) $clean, '/');
    $segments = array_filter(
        explode('/', $clean),
        static fn(string $s): bool => $s !== '' && $s !== '.' && $s !== '..' && !str_starts_with($s, '.')
    );
    return implode('/', $segments);
}

// ── Image URL helpers (require 'folder' column from album join) ────────────────

/** Public URL to the original image. */
function image_original_url(array $image): string
{
    return lumora_album_url($image['folder']) . rawurlencode($image['filename']);
}

/** Public URL to the thumbnail. */
function image_thumb_url(array $image): string
{
    return lumora_album_url($image['folder']) . rawurlencode(LUMORA_THUMB_PREFIX . $image['filename']);
}

/** Filesystem path to the original image. */
function image_original_path(array $image): string
{
    return lumora_album_path($image['folder']) . $image['filename'];
}

/** Filesystem path to the thumbnail. */
function image_thumb_path(array $image): string
{
    return lumora_album_path($image['folder']) . LUMORA_THUMB_PREFIX . $image['filename'];
}

/**
 * Build a new filename from a Bulk Rename pattern template.
 *
 * Supported tokens: {name} — the original filename without its extension;
 * {num} — a sequential number zero-padded to $pad digits. The original file
 * extension is always preserved and appended automatically; it is never
 * part of the template itself, so a rename can never change a file's type.
 *
 * The built basename is sanitized to a safe, flat filename: path separators,
 * control characters, and other filesystem-unsafe characters are stripped,
 * and a result that would be empty (or only "." / "..") falls back to the
 * original name instead. The basename is also capped at 200 characters
 * (before the extension) to avoid filesystem path-length failures.
 */
function lumora_build_rename_filename(string $template, string $original_filename, int $num, int $pad): string
{
    $ext  = pathinfo($original_filename, PATHINFO_EXTENSION);
    $name = pathinfo($original_filename, PATHINFO_FILENAME);
    $pad  = max(1, min(10, $pad));

    $built = strtr($template, [
        '{name}' => $name,
        '{num}'  => str_pad((string) max(0, $num), $pad, '0', STR_PAD_LEFT),
    ]);

    $built = (string) preg_replace('/[\/\\\\\x00-\x1F<>:"|?*]/', '', $built);
    $built = trim($built);
    if ($built === '' || $built === '.' || $built === '..') {
        $built = $name;
    }
    if (strlen($built) > 200) {
        $built = substr($built, 0, 200);
    }

    return $built . ($ext !== '' ? '.' . $ext : '');
}

// ── Pagination ────────────────────────────────────────────────────────────────

/**
 * Build a pagination descriptor array.
 *
 * @param string $url_pattern A printf pattern with one %d placeholder for the page number.
 *                            Example: 'album.php?album=5&page=%d'
 */
function lumora_pagination(int $total, int $per_page, int $current_page, string $url_pattern): array
{
    $total_pages  = max(1, (int) ceil($total / $per_page));
    $current_page = max(1, min($current_page, $total_pages));

    // Preserve the active theme preview in all pagination URLs.
    $url_pattern = lumora_theme_preview_link($url_pattern);

    return [
        'total'        => $total,
        'per_page'     => $per_page,
        'current_page' => $current_page,
        'total_pages'  => $total_pages,
        'has_prev'     => $current_page > 1,
        'has_next'     => $current_page < $total_pages,
        'prev_url'     => $current_page > 1             ? sprintf($url_pattern, $current_page - 1) : null,
        'next_url'     => $current_page < $total_pages  ? sprintf($url_pattern, $current_page + 1) : null,
        'url_pattern'  => $url_pattern,
        'start_item'   => ($current_page - 1) * $per_page + 1,
        'end_item'     => min($current_page * $per_page, $total),
    ];
}

// ── Category wrappers (delegate to GalleryService) ────────────────────────────

/** @return list<array{id: int, name: string, parent_id: int, pos: int, description: string,
 *                     thumb_image_id: int, album_count: int, subcategory_count: int, image_count: int}> */
function get_categories(int $parent_id = 0): array          { return GalleryService::getCategories($parent_id); }

/** Get a single category row, or null. */
function get_category(int $id): ?array                       { return GalleryService::getCategory($id); }

/** Get a flat list of all categories for admin dropdowns. */
function get_all_categories_flat(): array                    { return GalleryService::getAllCategoriesFlat(); }

/** Build the breadcrumb trail for a category, from root to $cat_id. */
function get_category_breadcrumb(int $cat_id): array         { return GalleryService::getCategoryBreadcrumb($cat_id); }

/**
 * Return combined album and image counts for a set of categories, including
 * all descendant subcategories at any depth.
 *
 * @param list<int> $cat_ids
 * @return array<int, array{album_count: int, image_count: int}>
 */
function get_category_subtree_counts(array $cat_ids): array  { return GalleryService::getCategorySubtreeCounts($cat_ids); }

// ── Album wrappers ────────────────────────────────────────────────────────────

function get_albums(int $category_id, string $sort = 'pos'): array { return GalleryService::getAlbums($category_id, $sort); }
function get_album(int $id, bool $public_only = false): ?array          { return GalleryService::getAlbum($id, $public_only); }
function increment_album_hits(int $album_id): void                  { GalleryService::incrementAlbumHits($album_id); }

// ── Image wrappers ────────────────────────────────────────────────────────────

function get_album_images(int $album_id, int $page = 1, int $per_page = 48, string $sort = 'pos'): array
{
    return GalleryService::getAlbumImages($album_id, $page, $per_page, $sort);
}

function count_album_images(int $album_id): int              { return GalleryService::countAlbumImages($album_id); }
function get_image(int $id): ?array                          { return GalleryService::getImage($id); }
function increment_image_hits(int $image_id): void           { GalleryService::incrementImageHits($image_id); }

/** @return array{prev: int|null, next: int|null} */
function get_image_neighbours(int $image_id, int $album_id, string $sort = 'pos'): array
{
    return GalleryService::getImageNeighbours($image_id, $album_id, $sort);
}

// ── Gallery-wide image query wrappers ─────────────────────────────────────────

function get_latest_updated_albums(int $limit = 5): array    { return GalleryService::getLatestUpdatedAlbums($limit); }
function get_most_viewed_images(int $limit = 48, ?int $album_id = null, ?int $cat_id = null, int $offset = 0): array
{
    return GalleryService::getMostViewedImages($limit, $album_id, $cat_id, $offset);
}
function count_most_viewed_images(?int $album_id = null, ?int $cat_id = null): int
{
    return GalleryService::countMostViewedImages($album_id, $cat_id);
}
function get_latest_images(int $limit = 48, int $offset = 0): array
{
    return GalleryService::getLatestImages($limit, $offset);
}
function count_latest_images(): int                          { return GalleryService::countLatestImages(); }
function get_random_images(int $limit = 48, int $offset = 0, int $seed = 0, ?int $cat_id = null): array
{
    return GalleryService::getRandomImages($limit, $offset, $seed, $cat_id);
}
function count_random_images(?int $cat_id = null): int       { return GalleryService::countRandomImages($cat_id); }

// ── Stats wrappers ────────────────────────────────────────────────────────────

/** @return array{categories: int, albums: int, images: int, total_hits: int} */
function get_gallery_stats(): array                          { return GalleryService::getGalleryStats(); }

// ── Visitor-tracking wrappers ─────────────────────────────────────────────────

function lumora_track_visitor(): void                        { GalleryService::trackVisitor(); }

/** @return array{online: int, record_count: int, record_date: string} */
function get_online_stats(): array                           { return GalleryService::getOnlineStats(); }
