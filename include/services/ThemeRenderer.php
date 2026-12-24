<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Theme Renderer
 *
 * All HTML-generation functions: full-page rendering, navigation, breadcrumbs,
 * thumbnail grids, category/album card and list grids, pagination, sort
 * controls, stats, who-is-online strip, and the PhotoSwipe lightbox bootstrap.
 *
 * Legacy callers use the free-function wrappers in include/template.php.
 * New V2 code should call ThemeRenderer:: directly.
 *
 * @package    LumoraGallery
 * @subpackage Themes
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.5.0
 * @see        GalleryService Data source for most rendering methods here.
 * @see        LumoraConfig Config values consumed throughout this class.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class ThemeRenderer
{
    // ── Page renderer ─────────────────────────────────────────────────────────

    /**
     * Render a complete HTML page using the active theme's template.html.
     *
     * Template tokens:
     *   {PAGE_TITLE}          - page-specific prefix, e.g. "Season 1 — "
     *   {GALLERY_NAME}        - from config
     *   {GALLERY_DESCRIPTION} - from config
     *   {THEME_URL}           - URL to active theme directory
     *   {BASE_URL}            - gallery base URL
     *   {LUMORA_VERSION}      - software version string
     *   {NAVIGATION}          - site navigation HTML
     *   {ADMIN_LINK}          - admin panel link (if admin is logged in)
     *   {POWERED_BY}          - Powered By credit HTML (empty when show_powered_by = 0)
     *   {CONTENT}             - main page content
     *   {CHARSET}             - always "utf-8"
     *   {COLOR_MODE_INIT}     - inline <script> for <head> that sets data-bs-theme
     *                           before first paint (prevents flash-of-wrong-theme)
     *   {COLOR_MODE_TOGGLE}   - toggle button (☀️/🌙/🖥️) for the nav
     *
     * Resolves through lumora_active_theme()'s admin-only `?theme=` preview,
     * so every path below follows it automatically. The preview notice is
     * prepended directly to $content rather than added as a template token,
     * so it renders under any theme with no per-theme support needed.
     *
     * @param string $content   The main page HTML.
     * @param array  $extra     Additional token => value pairs to replace.
     */
    public static function renderPage(string $content, array $extra = []): void
    {
        // ── Gallery offline mode ───────────────────────────────────────────────
        // Non-admin visitors see a maintenance page. Admins always see the real
        // content so they can verify the gallery before bringing it back online.
        if (LumoraConfig::get('gallery_offline', '0') === '1' && !lumora_is_admin()) {
            http_response_code(503);
            header('Retry-After: 3600');
            $content = '<div class="alert alert-warning text-center my-5">'
                . '<h2>Gallery Offline</h2>'
                . '<p class="mb-0">This gallery is temporarily offline for maintenance. Please check back later.</p>'
                . '</div>';
            $extra = array_merge($extra, ['{PAGE_TITLE}' => 'Gallery Offline — ']);
        }

        $theme      = lumora_active_theme();
        $theme_path = lumora_theme_path($theme);
        $tpl_file   = $theme_path . 'template.html';

        // Fall back to the bundled theme, then the pre-rename legacy folder.
        if (!file_exists($tpl_file)) {
            foreach ([ThemeService::BUNDLED_THEME, ThemeService::LEGACY_BUNDLED_THEME] as $fallback) {
                $theme      = $fallback;
                $theme_path = lumora_theme_path($fallback);
                $tpl_file   = $theme_path . 'template.html';
                if (file_exists($tpl_file)) break;
            }
        }

        // ── Admin-only theme preview notice ─────────────────────────────────────
        $preview_notice = lumora_theme_preview_notice();
        if ($preview_notice !== '') {
            $content = $preview_notice . $content;
        }

        // Allow theme to override rendering functions via theme.php.
        $theme_php = $theme_path . 'theme.php';
        // The theme name is the configured theme or an admin-only preview checked against the installed-theme list.
        /** @psalm-suppress TaintedInput */
        if (file_exists($theme_php)) {
            require_once $theme_php;
        }

        // The theme name is the configured theme or one from the installed-theme list.
        /** @psalm-suppress TaintedInput */
        $template = file_get_contents($tpl_file);
        $base_url = lumora_base_url();

        $tokens = [
            '{GALLERY_NAME}'        => h(LumoraConfig::get('gallery_name',        'Lumora Gallery')),
            '{GALLERY_DESCRIPTION}' => h(LumoraConfig::get('gallery_description', '')),
            '{THEME_URL}'           => h(lumora_theme_url($theme)),
            '{BASE_URL}'            => h($base_url),
            '{LUMORA_VERSION}'      => LUMORA_VERSION,
            '{CHARSET}'             => 'utf-8',
            '{NAVIGATION}'          => self::renderNav(),
            '{ADMIN_LINK}'          => lumora_is_admin()
                ? '<a href="' . h($base_url . 'admin/') . '" class="lum-admin-link">&#9881; Admin</a>'
                : '',
            '{POWERED_BY}'          => self::renderPoweredBy(),
            '{CONTENT}'             => $content,
            '{PAGE_TITLE}'          => '',  // caller override expected
            '{COLOR_MODE_INIT}'     => self::renderColorModeInit(),
            '{COLOR_MODE_TOGGLE}'   => self::renderColorModeToggle(),
        ];

        // Caller-supplied tokens override defaults.
        $tokens = array_merge($tokens, $extra);

        echo str_replace(array_keys($tokens), array_values($tokens), $template);
    }

    // ── Dark mode ─────────────────────────────────────────────────────────────

    /**
     * Return an inline <script> that sets data-bs-theme on <html> before the
     * first paint so Bootstrap components and custom CSS both render immediately
     * in the correct colour scheme (no "flash of wrong theme").
     *
     * Resolution order:
     *   1. User's explicit localStorage preference ('auto', 'light', 'dark').
     *   2. Per-user DB preference (read server-side for logged-in admins).
     *   3. Site-wide default_color_mode config value.
     *   4. System preference via prefers-color-scheme media query.
     *
     * Place the {COLOR_MODE_INIT} token as the first item inside <head> in
     * each theme's template.html.
     */
    private static function renderColorModeInit(): string
    {
        // Site-wide default from config.
        $raw_default  = (string) LumoraConfig::get('default_color_mode', 'auto');
        $site_default = in_array($raw_default, ['auto', 'light', 'dark'], true)
            ? $raw_default
            : 'auto';

        // Per-user DB preference for logged-in admins.
        $user_pref = 'auto';
        if (lumora_is_admin()) {
            $user = lumora_current_user();
            $uid  = (int) ($user['id'] ?? 0);
            if ($uid > 0) {
                try {
                    $cm = LumoraDB::fetchValue(
                        'SELECT `color_mode` FROM `{PREFIX}users` WHERE `id` = ?',
                        [$uid]
                    );
                    if (in_array($cm, ['auto', 'light', 'dark'], true)) {
                        $user_pref = (string) $cm;
                    }
                } catch (\Throwable) {
                    // Migration 0004 not yet applied — use 'auto' fallback.
                }
            }
        }

        // Server-side initial pref: user's DB setting overrides site default.
        $init_pref_js = json_encode($user_pref !== 'auto' ? $user_pref : $site_default);

        return '<script>'
            . '(function(){'
            . '"use strict";'
            . 'var s=' . $init_pref_js . ';'
            . 'var ls="";'
            . 'try{ls=localStorage.getItem("lum_color_mode")||"";}catch(e){}'
            . 'var p=ls||s||"auto";'
            . 'var dk;'
            . 'if(p==="dark"){dk=true;}'
            . 'else if(p==="light"){dk=false;}'
            . 'else{try{dk=window.matchMedia("(prefers-color-scheme: dark)").matches;}catch(e){dk=false;}}'
            . 'document.documentElement.setAttribute("data-bs-theme",dk?"dark":"light");'
            . '})();'
            . '</script>';
    }

    /**
     * Return the colour-mode toggle button HTML and its associated <script>.
     *
     * The toggle cycles Auto → Dark → Light → Auto and persists the choice to
     * localStorage.  (The admin panel additionally syncs to the database via
     * ajax_color_mode.php; the public gallery uses localStorage only.)
     *
     * Place the {COLOR_MODE_TOGGLE} token wherever you want the button to appear
     * in the theme template — typically alongside {ADMIN_LINK} in the nav area.
     */
    private static function renderColorModeToggle(): string
    {
        return '<button type="button" id="lum-color-toggle" class="lum-color-toggle"'
            . ' title="Toggle colour mode" aria-label="Toggle colour mode">'
            . '<span id="lum-color-icon">\ud83d\udda5\ufe0f</span>'
            . '</button>'
            . '<script>'
            . 'document.addEventListener("DOMContentLoaded",function(){'
            . '"use strict";'
            . 'var toggle=document.getElementById("lum-color-toggle");'
            . 'var icon=document.getElementById("lum-color-icon");'
            . 'if(!toggle)return;'
            . 'var icons={auto:"\ud83d\udda5\ufe0f",light:"\u2600\ufe0f",dark:"\ud83c\udf19"};'
            . 'var labels={"auto":"Colour mode: Auto \u2014 click for dark","dark":"Colour mode: Dark \u2014 click for light","light":"Colour mode: Light \u2014 click for auto"};'
            . 'function cur(){try{return localStorage.getItem("lum_color_mode")||"auto";}catch(e){return"auto";}}'
            . 'function apply(p){'
            . 'var dk;'
            . 'if(p==="dark"){dk=true;}'
            . 'else if(p==="light"){dk=false;}'
            . 'else{try{dk=window.matchMedia("(prefers-color-scheme: dark)").matches;}catch(e){dk=false;}}'
            . 'document.documentElement.setAttribute("data-bs-theme",dk?"dark":"light");'
            . 'if(icon)icon.textContent=icons[p]||icons.auto;'
            . 'if(toggle)toggle.setAttribute("title",labels[p]||labels.auto);'
            . '}'
            . 'apply(cur());'
            . 'try{window.matchMedia("(prefers-color-scheme: dark)").addEventListener("change",function(){if(cur()==="auto")apply("auto");});}catch(e){}'
            . 'toggle.addEventListener("click",function(){'
            . 'var c=cur();'
            . 'var n=c==="auto"?"dark":c==="dark"?"light":"auto";'
            . 'try{localStorage.setItem("lum_color_mode",n);}catch(e){}'
            . 'document.documentElement.style.transition="background-color .25s ease,color .25s ease,border-color .25s ease";'
            . 'apply(n);'
            . '});'
            . '});'
            . '</script>';
    }

    // ── Navigation ────────────────────────────────────────────────────────────

    /**
     * @param int|null $album_id When set, the "Most Viewed" link is scoped to
     *                           this album — pass when rendering the
     *                           nav on an album page.
     * @param int|null $cat_id   When set (and $album_id is not), the "Most
     *                           Viewed", "Latest", and "Random" links are
     *                           scoped to this category — pass when
     *                           rendering the nav on a category page.
     */
    public static function renderNav(?int $album_id = null, ?int $cat_id = null): string
    {
        $u = self::navUrls($album_id, $cat_id);
        $nav = <<<HTML
<ul class="navbar-nav me-auto mb-2 mb-lg-0">
  <li class="nav-item"><a class="nav-link" href="{$u['home']}">Home</a></li>
  <li class="nav-item"><a class="nav-link" href="{$u['latest']}">Latest</a></li>
  <li class="nav-item"><a class="nav-link" href="{$u['most_viewed']}">Most Viewed</a></li>
  <li class="nav-item"><a class="nav-link" href="{$u['random']}">Random</a></li>
</ul>
HTML;
        return $nav;
    }

    /**
     * Compute the four primary nav destination URLs (Home / Latest /
     * Most Viewed / Random) used by renderNav(), each already
     * theme-preview-link-wrapped and HTML-escaped. Most Viewed optionally
     * carries album/category context forward; Latest and Random carry
     * category context forward (they have no album-level scoping). Split
     * out purely to keep renderNav()'s own markup readable.
     *
     * @return array{home: string, latest: string, most_viewed: string, random: string}
     */
    private static function navUrls(?int $album_id = null, ?int $cat_id = null): array
    {
        $base    = lumora_base_url();
        $most_qs = $album_id !== null ? '&album=' . $album_id : ($cat_id !== null ? '&cat=' . $cat_id : '');
        $cat_qs  = $cat_id !== null ? '&cat=' . $cat_id : '';

        return [
            'home'        => h(lumora_theme_preview_link($base)),
            'latest'      => h(lumora_theme_preview_link($base . '?view=latest' . $cat_qs)),
            'most_viewed' => h(lumora_theme_preview_link($base . '?view=most_viewed' . $most_qs)),
            'random'      => h(lumora_theme_preview_link($base . '?view=random' . $cat_qs)),
        ];
    }

    // ── Powered by ────────────────────────────────────────────────────────────

    public static function renderPoweredBy(): string
    {
        if (LumoraConfig::get('show_powered_by', '1') !== '1') {
            return '';
        }
        return '<small>Powered by '
            . '<a href="https://coding.unloved-heart.net/scripts/lumoragallery" rel="noopener">Lumora Gallery</a>'
            . '</small>';
    }

    // ── Breadcrumb ────────────────────────────────────────────────────────────

    /**
     * Render a Bootstrap breadcrumb trail.
     *
     * @param array       $cat_trail  Output of get_category_breadcrumb().
     * @param array|null  $album      Optional ['id'=>int,'title'=>string]
     * @param array|null  $image      Optional ['id'=>int,'title'=>string]
     */
    public static function renderBreadcrumb(
        array  $cat_trail,
        ?array $album = null,
        ?array $image = null
    ): string {
        $base = lumora_base_url();
        $html = '<nav aria-label="breadcrumb"><ol class="breadcrumb">';
        $html .= '<li class="breadcrumb-item"><a href="' . h(lumora_theme_preview_link($base)) . '">Home</a></li>';

        foreach ($cat_trail as $crumb) {
            $html .= '<li class="breadcrumb-item"><a href="'
                . h(lumora_theme_preview_link($base . '?cat=' . (int) $crumb['id'])) . '">'
                . h($crumb['name']) . '</a></li>';
        }

        if ($album && !$image) {
            $html .= '<li class="breadcrumb-item active" aria-current="page">' . h($album['title']) . '</li>';
        } elseif ($album) {
            $html .= '<li class="breadcrumb-item"><a href="'
                . h(lumora_theme_preview_link($base . 'album.php?album=' . (int) $album['id'])) . '">'
                . h($album['title']) . '</a></li>';
        }

        if ($image) {
            $html .= '<li class="breadcrumb-item active" aria-current="page">' . h($image['title']) . '</li>';
        }

        $html .= '</ol></nav>';
        return $html;
    }

    // ── Gallery stats ─────────────────────────────────────────────────────────

    /**
     * @param array{categories: int, albums: int, images: int, total_hits: int} $stats
     */
    public static function renderStats(array $stats): string
    {
        $c = number_format($stats['categories']);
        $a = number_format($stats['albums']);
        $i = number_format($stats['images']);
        $v = number_format($stats['total_hits']);
        return <<<HTML
<div class="lum-stats row text-center g-2 mb-4">
  <div class="col-6 col-md-3">
    <div class="lum-stat-box">
      <div class="lum-stat-num">{$c}</div>
      <div class="lum-stat-lbl">Categories</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="lum-stat-box">
      <div class="lum-stat-num">{$a}</div>
      <div class="lum-stat-lbl">Albums</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="lum-stat-box">
      <div class="lum-stat-num">{$i}</div>
      <div class="lum-stat-lbl">Images</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="lum-stat-box">
      <div class="lum-stat-num">{$v}</div>
      <div class="lum-stat-lbl">Total Views</div>
    </div>
  </div>
</div>
HTML;
    }

    /**
     * Render the "Who Is Online" strip for the home page bottom.
     *
     * Returns an empty string when the {PREFIX}online table is absent (pre-v5
     * installs) so the home page degrades gracefully without errors.
     */
    public static function renderWhoIsOnline(): string
    {
        $stats    = GalleryService::getOnlineStats();
        $count    = (int) $stats['online'];
        $record   = (int) $stats['record_count'];
        $rec_date = (string) $stats['record_date'];
        $duration = max(1, (int) LumoraConfig::get('who_is_online_duration', '5'));

        $label = $count === 1 ? 'visitor' : 'visitors';
        $c     = number_format($count);
        $r     = number_format($record);
        $d_str = $duration === 1 ? '1 min' : $duration . ' min';

        $rec_html = '';
        if ($record > 0 && $rec_date !== '') {
            $rec_html = ' &mdash; record: <strong>' . $r . '</strong> on '
                . h(date('j M Y', (int) strtotime($rec_date)));
        } elseif ($record > 0) {
            $rec_html = ' &mdash; record: <strong>' . $r . '</strong>';
        }

        return <<<HTML
<div class="lum-who-is-online text-center text-muted small mb-4">
  <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="currentColor" viewBox="0 0 16 16" class="me-1" style="vertical-align:-1px" aria-hidden="true">
    <path d="M7 14s-1 0-1-1 1-4 5-4 5 3 5 4-1 1-1 1zm4-6a3 3 0 1 0 0-6 3 3 0 0 0 0 6m-5.784 6A2.24 2.24 0 0 1 5 13c0-1.355.68-2.75 1.936-3.72A6.3 6.3 0 0 0 5 9c-4 0-5 3-5 4s1 1 1 1zM4.5 8a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5"/>
  </svg>
  <strong>{$c}</strong> {$label} online (last {$d_str}{$rec_html})
</div>
HTML;
    }

    // ── Thumbnail grid ────────────────────────────────────────────────────────

    /**
     * Render a responsive CSS-Grid thumbnail gallery with PhotoSwipe data attributes.
     *
     * Each image links directly to the full-size original; PhotoSwipe intercepts
     * the click and opens the lightbox without an intermediate page.
     *
     * @param array $images     Rows from get_album_images() or similar (must include 'folder').
     * @param array $pagination Optional output of lumora_pagination().
     */
    public static function renderThumbgrid(array $images, array $pagination = []): string
    {
        if (empty($images)) {
            return '<div class="lum-empty alert alert-secondary">No images to display.</div>';
        }

        $html = '<div class="lum-thumbgrid" id="lum-gallery">';

        foreach ($images as $img) {
            $orig_url  = image_original_url($img);
            $thumb_url = image_thumb_url($img);
            $title     = ($img['title'] !== '') ? $img['title'] : pathinfo($img['filename'], PATHINFO_FILENAME);
            $res       = ((int) $img['width'] > 0 && (int) $img['height'] > 0)
                ? (int) $img['width'] . '×' . (int) $img['height']
                : '';
            $views     = number_format((int) $img['hits']);
            $w         = (int) $img['width'];
            $h         = (int) $img['height'];
            $img_id    = (int) $img['id'];
            $added_str = '';
            if (!empty($img['added_at'])) {
                $added_ts = strtotime((string) $img['added_at']);
                if ($added_ts !== false) $added_str = date('j M Y', $added_ts);
            }

            // Plugin-supplied shortcode text (e.g. lumora-press-shortcodes)
            // shown in the lightbox info panel — logged-in users only, same
            // gate as the panel itself (see renderLightboxJs()).
            $shortcode_attr = '';
            if (lumora_is_logged_in()) {
                $shortcode = HookService::applyFilters('public_image_shortcode', '', $img);
                if ($shortcode !== '') $shortcode_attr = ' data-shortcode="' . h($shortcode) . '"';
            }

            $html .= '<figure class="lum-thumb-item">';
            $html .= '<a href="' . h($orig_url) . '"'
                . ' data-pswp-width="' . $w . '"'
                . ' data-pswp-height="' . $h . '"'
                . ' data-download-url="' . h($orig_url) . '"'
                . ' data-image-id="' . $img_id . '"'
                . $shortcode_attr
                . ' target="_blank">';
            $html .= '<img src="' . h($thumb_url) . '" alt="' . h($title) . '" loading="lazy">';
            $html .= '</a>';
            $html .= '<figcaption class="lum-thumb-caption">';
            if ($res) $html .= '<span class="lum-resolution">' . $res . '</span>';
            $html .= '<span class="lum-views">' . $views . ' views</span>';
            if ($added_str) $html .= '<span class="lum-thumb-date">' . h($added_str) . '</span>';
            $html .= '</figcaption>';
            $html .= '</figure>';
        }

        $html .= '</div>'; // .lum-thumbgrid

        if (!empty($pagination) && $pagination['total_pages'] > 1) {
            $html .= self::renderPagination($pagination);
        }

        return $html;
    }

    // ── Pagination ────────────────────────────────────────────────────────────

    public static function renderPagination(array $p): string
    {
        if ($p['total_pages'] <= 1) return '';

        $html  = '<nav class="lum-pagination" aria-label="Page navigation">';
        $html .= '<ul class="pagination justify-content-center flex-wrap">';

        if ($p['has_prev']) {
            $html .= '<li class="page-item"><a class="page-link" href="' . h($p['prev_url']) . '">&laquo;</a></li>';
        }

        $start = max(1, $p['current_page'] - 4);
        $end   = min($p['total_pages'], $p['current_page'] + 5);

        if ($start > 1) {
            $html .= '<li class="page-item"><a class="page-link" href="' . h(sprintf($p['url_pattern'], 1)) . '">1</a></li>';
            if ($start > 2) $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
        }

        for ($i = $start; $i <= $end; $i++) {
            $active = ($i === $p['current_page']) ? ' active" aria-current="page' : '';
            $html .= '<li class="page-item' . $active . '">'
                . '<a class="page-link" href="' . h(sprintf($p['url_pattern'], $i)) . '">' . $i . '</a></li>';
        }

        if ($end < $p['total_pages']) {
            if ($end < $p['total_pages'] - 1) $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
            $html .= '<li class="page-item"><a class="page-link" href="' . h(sprintf($p['url_pattern'], $p['total_pages'])) . '">' . $p['total_pages'] . '</a></li>';
        }

        if ($p['has_next']) {
            $html .= '<li class="page-item"><a class="page-link" href="' . h($p['next_url']) . '">&raquo;</a></li>';
        }

        $html .= '</ul>';
        $html .= '<p class="text-center text-muted small mt-1">Showing '
            . number_format($p['start_item']) . '–' . number_format($p['end_item'])
            . ' of ' . number_format($p['total']) . ' images</p>';
        $html .= '</nav>';
        return $html;
    }

    // ── Category / album card grid ────────────────────────────────────────────

    /**
     * Render a Bootstrap card grid for categories or albums.
     *
     * Each item's meta (image count, views, album count, sub-categories) is
     * rendered as individually coloured stacked rows via .lum-card-meta spans
     * so themes can style each piece of info independently.
     *
     * @param array  $items  Rows from get_categories() or get_albums().
     * @param string $type   'category' or 'album'.
     */
    public static function renderCatgrid(array $items, string $type = 'category'): string
    {
        if (empty($items)) {
            return '<div class="lum-empty alert alert-secondary">No ' . h($type) . 's found.</div>';
        }

        self::preloadCovers($items, $type === 'album' ? 'album' : 'category');

        $base = lumora_base_url();
        $html = '<div class="lum-catgrid row row-cols-2 row-cols-md-3 row-cols-xl-4 g-3">';

        foreach ($items as $item) {
            if ($type === 'album') {
                $url      = h(lumora_theme_preview_link($base . 'album.php?album=' . (int) $item['id']));
                $title    = h($item['title']);
                $img_n    = isset($item['image_count']) ? (int) $item['image_count'] : null;
                $hits_val = (int) ($item['hits'] ?? 0);

                $meta_html  = '<div class="lum-card-meta">';
                if ($img_n !== null) {
                    $meta_html .= '<span class="lum-card-images">'
                        . number_format($img_n) . ' image' . ($img_n !== 1 ? 's' : '')
                        . '</span>';
                }
                $meta_html .= '<span class="lum-card-views">'
                    . number_format($hits_val) . ' view' . ($hits_val !== 1 ? 's' : '')
                    . '</span>';
                $updated_raw = $item['latest_added_at'] ?? $item['created_at'] ?? null;
                if (!empty($updated_raw)) {
                    $updated_ts = strtotime((string) $updated_raw);
                    if ($updated_ts !== false) {
                        $meta_html .= '<span class="lum-card-date">Updated '
                            . h(date('j M Y', $updated_ts))
                            . '</span>';
                    }
                }
                $meta_html .= '</div>';
            } else {
                $url   = h(lumora_theme_preview_link($base . '?cat=' . (int) $item['id']));
                $title = h($item['name']);

                $meta_html = '<div class="lum-card-meta">';
                if (!empty($item['subcategory_count']) && (int) $item['subcategory_count'] > 0) {
                    $n = (int) $item['subcategory_count'];
                    $meta_html .= '<span class="lum-card-subcats">'
                        . $n . ' sub-' . ($n !== 1 ? 'categories' : 'category')
                        . '</span>';
                }
                if (!empty($item['album_count'])) {
                    $n = (int) $item['album_count'];
                    $meta_html .= '<span class="lum-card-albums">'
                        . number_format($n) . ' album' . ($n !== 1 ? 's' : '')
                        . '</span>';
                }
                $meta_html .= '</div>';
            }

            $thumb_html = self::renderItemThumb($item, $type, $url);
            $desc_class = $type === 'album' ? 'lum-album-desc' : 'lum-cat-desc';
            $desc_html  = !empty($item['description'])
                ? '<p class="' . $desc_class . '">' . h($item['description']) . '</p>'
                : '';

            $html .= <<<HTML
<div class="col">
  <div class="card h-100 lum-catcard">
    {$thumb_html}
    <div class="card-body p-2">
      <h6 class="card-title mb-0"><a href="{$url}">{$title}</a></h6>
      {$meta_html}
      {$desc_html}
    </div>
  </div>
</div>
HTML;
        }

        $html .= '</div>';
        self::$coverRows = [];
        return $html;
    }

    /**
     * Render a row-based category list (Coppermine-style list layout).
     *
     * @param array $items  Rows from get_categories().
     */
    public static function renderCatlist(array $items): string
    {
        if (empty($items)) {
            return '<div class="lum-empty alert alert-secondary">No categories found.</div>';
        }

        $cat_ids     = array_map(fn(array $item): int => (int) $item['id'], $items);
        $tree_counts = GalleryService::getCategorySubtreeCounts($cat_ids);

        self::preloadCovers($items, 'category');

        $base = lumora_base_url();
        $html = '<div class="lum-catlist">';

        $html .= '<div class="lum-catlist-header">';
        $html .= '<div class="lum-catlist-header-cell lum-catlist-header-cell--thumb"></div>';
        $html .= '<div class="lum-catlist-header-cell lum-catlist-header-cell--name">Category</div>';
        $html .= '<div class="lum-catlist-header-cell lum-catlist-header-cell--albums">Albums</div>';
        $html .= '<div class="lum-catlist-header-cell lum-catlist-header-cell--images">Images</div>';
        $html .= '</div>';

        foreach ($items as $item) {
            $cat_id = (int) $item['id'];
            $url    = h(lumora_theme_preview_link($base . '?cat=' . $cat_id));
            $title  = h($item['name']);
            $desc   = !empty($item['description'])
                ? '<div class="lum-catlist-desc">' . nl2br(h($item['description'])) . '</div>'
                : '';

            $tc     = $tree_counts[$cat_id] ?? ['album_count' => 0, 'image_count' => 0];
            $albums = number_format($tc['album_count']);
            $images = number_format($tc['image_count']);

            $thumb_html = self::renderItemThumb($item, 'category', $url);

            $html .= '<div class="lum-catlist-row">';
            $html .= '<div class="lum-catlist-col-thumb">' . $thumb_html . '</div>';
            $html .= '<div class="lum-catlist-col-name"><a href="' . $url . '">' . $title . '</a>' . $desc . '</div>';
            $html .= '<div class="lum-catlist-col-albums">' . $albums . '</div>';
            $html .= '<div class="lum-catlist-col-images">' . $images . '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        self::$coverRows = [];
        return $html;
    }

    /**
     * Render categories using the layout configured in `category_layout` config key.
     *
     * 'grid' (default) → renderCatgrid()
     * 'list'           → renderCatlist()
     */
    public static function renderCategories(array $items): string
    {
        if (LumoraConfig::get('category_layout', 'grid') === 'list') {
            return self::renderCatlist($items);
        }
        return self::renderCatgrid($items, 'category');
    }

    /** @var array<string, array{filename: string, folder: string}|null> Resolved auto covers, keyed "type:id". */
    private static array $coverRows = [];

    /**
     * Resolve the picked or auto-selected cover image for every tile in a
     * single batch (at most two queries), so a page's query count does not
     * grow with its tile count. Tiles with an uploaded cover are skipped.
     *
     * @param list<array<string, mixed>> $items
     */
    private static function preloadCovers(array $items, string $type): void
    {
        $todo = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            if (empty($item['cover_image']) && !array_key_exists($type . ':' . $id, self::$coverRows)) {
                $todo[$id] = (int) ($item['thumb_image_id'] ?? 0);
            }
        }
        if ($todo === []) return;

        $picked = [];
        $pick_ids = array_values(array_unique(array_filter($todo)));
        if ($pick_ids !== []) {
            $ph = implode(',', array_fill(0, count($pick_ids), '?'));
            foreach (LumoraDB::fetchAll(
                "SELECT i.id, i.filename, a.folder FROM `{PREFIX}images` i
                 JOIN `{PREFIX}albums` a ON a.id = i.album_id
                 WHERE i.id IN ({$ph}) AND i.approved = 1",
                $pick_ids
            ) as $row) {
                $picked[(int) $row['id']] = ['filename' => $row['filename'], 'folder' => $row['folder']];
            }
        }

        $need_auto = [];
        foreach ($todo as $id => $pid) {
            if ($pid > 0 && isset($picked[$pid])) {
                self::$coverRows[$type . ':' . $id] = $picked[$pid];
            } else {
                $need_auto[] = $id;
            }
        }
        if ($need_auto === []) return;

        $ph = implode(',', array_fill(0, count($need_auto), '?'));
        if ($type === 'album') {
            $sql = "SELECT o.id AS owner_id, i.filename, a.folder
                    FROM `{PREFIX}albums` o
                    JOIN `{PREFIX}images` i ON i.id = (
                        SELECT i2.id FROM `{PREFIX}images` i2
                        WHERE i2.album_id = o.id AND i2.approved = 1
                        ORDER BY i2.pos ASC, i2.id ASC LIMIT 1)
                    JOIN `{PREFIX}albums` a ON a.id = i.album_id
                    WHERE o.id IN ({$ph})";
        } else {
            $sql = "SELECT o.id AS owner_id, i.filename, a.folder
                    FROM `{PREFIX}categories` o
                    JOIN `{PREFIX}images` i ON i.id = (
                        SELECT i2.id FROM `{PREFIX}images` i2
                        JOIN `{PREFIX}albums` a2 ON a2.id = i2.album_id
                        WHERE a2.category_id = o.id AND a2.visibility = 0 AND i2.approved = 1
                        ORDER BY i2.pos ASC, i2.id ASC LIMIT 1)
                    JOIN `{PREFIX}albums` a ON a.id = i.album_id
                    WHERE o.id IN ({$ph})";
        }
        $auto = [];
        foreach (LumoraDB::fetchAll($sql, $need_auto) as $row) {
            $auto[(int) $row['owner_id']] = ['filename' => $row['filename'], 'folder' => $row['folder']];
        }
        foreach ($need_auto as $id) {
            self::$coverRows[$type . ':' . $id] = $auto[$id] ?? null;
        }
    }

    /**
     * Return the cover thumbnail HTML for a category or album card.
     *
     * Cover resolution order: an admin-uploaded cover_image (covers/{kind}/,
     * see ThumbnailService::processCoverUpload()) takes priority, then
     * thumb_image_id (an existing gallery image picked by ID), then
     * auto-pick the first image, then a placeholder icon.
     */
    public static function renderItemThumb(array $item, string $type, string $url): string
    {
        $thumb_url = null;

        if (!empty($item['cover_image'])) {
            $kind      = $type === 'album' ? 'albums' : 'categories';
            $thumb_url = lumora_covers_url($kind) . rawurlencode(LUMORA_THUMB_PREFIX . $item['cover_image']);
        }

        if (!$thumb_url && ($type === 'album' || $type === 'category')) {
            $key      = $type . ':' . (int) $item['id'];
            $one_off  = !array_key_exists($key, self::$coverRows);
            if ($one_off) {
                self::preloadCovers([$item], $type);
            }
            if (self::$coverRows[$key] !== null) {
                $thumb_url = image_thumb_url(self::$coverRows[$key]);
            }
            if ($one_off) {
                unset(self::$coverRows[$key]);
            }
        }

        if ($thumb_url) {
            return '<a href="' . $url . '">'
                . '<img src="' . h($thumb_url) . '" class="card-img-top lum-catcard-img" alt="" loading="lazy">'
                . '</a>';
        }

        return '<a href="' . $url . '" class="lum-catcard-placeholder d-flex align-items-center justify-content-center">'
            . '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" fill="currentColor" viewBox="0 0 16 16">'
            . '<path d="M6.002 5.5a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0"/>'
            . '<path d="M2.002 1a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V3a2 2 0 0 0-2-2zm12 1a1 1 0 0 1 1 1v6.5l-3.777-1.947a.5.5 0 0 0-.577.093l-3.71 3.71-2.66-1.772a.5.5 0 0 0-.63.062L1.002 12V3a1 1 0 0 1 1-1z"/>'
            . '</svg></a>';
    }

    // ── Sort controls ─────────────────────────────────────────────────────────

    /**
     * Render a "Sort by" button group for album views.
     *
     * @param string $current   Current sort key.
     * @param string $base_url  URL prefix to append sort value to.
     */
    public static function renderSortControls(string $current, string $base_url): string
    {
        $sorts = [
            'pos'         => 'Default',
            'newest'      => 'Newest',
            'oldest'      => 'Oldest',
            'most_viewed' => 'Most Viewed',
            'filename'    => 'Filename',
        ];

        $html = '<div class="lum-sort-bar d-flex align-items-center gap-2 mb-3 flex-wrap">';
        $html .= '<span class="text-muted small">Sort:</span>';
        $html .= '<div class="btn-group btn-group-sm">';

        foreach ($sorts as $key => $label) {
            $active = ($key === $current) ? ' active' : '';
            $html .= '<a href="' . h(lumora_theme_preview_link($base_url . $key)) . '" class="btn btn-outline-secondary' . $active . '">' . $label . '</a>';
        }

        $html .= '</div></div>';
        return $html;
    }

    // ── View counting ──────────────────────────────────────────────────────────

    /**
     * Return the inline <script> that reports this page view to ajax_hit.php,
     * so the page itself makes no database writes and can be served from a
     * cache. The album view counts once per tab session and the online-list
     * entry refreshes at most once per interval, both throttled in the browser.
     *
     * @param string $type 'site' | 'category' | 'album'
     * @param int    $id   Album or category ID; 0 for 'site'.
     */
    public static function renderViewBeacon(string $type, int $id = 0): string
    {
        $cfg = json_encode([
            'url'   => lumora_base_url() . 'ajax_hit.php',
            'type'  => $type,
            'id'    => $id,
            'every' => ViewTrackingService::onlineRefreshSeconds(),
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        return '<script>window.__lumView = ' . $cfg . ";\n" . <<<'BEACON'
(function () {
  var c = window.__lumView, hit = '1', online = '1';
  try {
    if (c.type === 'album') {
      var k = 'lum_hit_album_' + c.id;
      if (sessionStorage.getItem(k)) hit = '0'; else sessionStorage.setItem(k, '1');
    } else {
      hit = '0';
    }
    var views = document.querySelector('.lum-album-views[data-count]');
    if (hit === '1' && views) {
      views.textContent = (parseInt(views.dataset.count, 10) + 1).toLocaleString('en-US');
    }
    var last = parseInt(localStorage.getItem('lum_online_at') || '0', 10);
    if (Date.now() - last < c.every * 1000) online = '0'; else localStorage.setItem('lum_online_at', String(Date.now()));
  } catch (e) {}
  var body = 'type=' + encodeURIComponent(c.type) + '&id=' + c.id + '&hit=' + hit
    + '&online=' + online + '&ref=' + encodeURIComponent(document.referrer || '');
  if (navigator.sendBeacon) {
    navigator.sendBeacon(c.url, new Blob([body], {type: 'application/x-www-form-urlencoded'}));
  } else {
    var x = new XMLHttpRequest();
    x.open('POST', c.url, true);
    x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    x.send(body);
  }
}());
</script>
BEACON;
    }

    // ── PhotoSwipe lightbox init ───────────────────────────────────────────────

    /**
     * Return the inline <script> that initialises PhotoSwipe 5 on #lum-gallery.
     *
     * @param string $base_url  Gallery base URL with trailing slash.
     */
    public static function renderLightboxJs(string $base_url = ''): string
    {
        $hit_url_js  = json_encode($base_url . 'ajax_hit.php');
        $show_info_js = json_encode(lumora_is_logged_in());
        $setup = '<script>window.__lumHitUrl = ' . $hit_url_js
            . ';window.__lumShowInfoBox = ' . $show_info_js . ';</script>' . "\n";

        return $setup . <<<'LIGHTBOX'
<script type="module">
(async function () {
  'use strict';

  const { default: PhotoSwipe } = await import(
    'https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.esm.min.js'
  );

  const gallery = document.getElementById('lum-gallery');
  if (!gallery) return;

  const links = Array.from(gallery.querySelectorAll('a[data-pswp-width]'));
  if (!links.length) return;

  gallery.addEventListener('click', function (e) {
    const link = e.target.closest('a[data-pswp-width]');
    if (!link) return;
    e.preventDefault();

    const items = links.map(function (a) {
      var thumbEl = a.querySelector('img');
      return {
        src:         a.href,
        width:       parseInt(a.dataset.pswpWidth,  10) || 800,
        height:      parseInt(a.dataset.pswpHeight, 10) || 600,
        alt:         thumbEl ? thumbEl.alt : '',
        downloadUrl: a.dataset.downloadUrl || a.href,
        imageId:     parseInt(a.dataset.imageId, 10) || 0,
        thumbUrl:    thumbEl ? thumbEl.src : (a.dataset.downloadUrl || a.href),
        shortcode:   a.dataset.shortcode || '',
      };
    });

    const showInfoBox = !!window.__lumShowInfoBox;

    const pswp = new PhotoSwipe({
      dataSource:            items,
      index:                 links.indexOf(link),
      showHideAnimationType: 'zoom',
      bgOpacity:             0.9,
      paddingFn: function (viewportSize) {
        return {
          top:    Math.round(viewportSize.y * 0.05),
          bottom: Math.round(viewportSize.y * 0.05),
          left:   Math.round(viewportSize.x * 0.05),
          right:  Math.round(viewportSize.x * 0.05),
        };
      },
    });

    pswp.on('uiRegister', function () {
      pswp.ui.registerElement({
        name:     'download-button',
        title:    'Download original',
        order:    8,
        isButton: true,
        tagName:  'a',
        html:     '<svg aria-hidden="true" class="pswp__icn" viewBox="0 0 24 24" width="32" height="32"><path d="M12 16l-5-5 1.4-1.4 2.6 2.6V4h2v8.2l2.6-2.6L17 11zm-8 4h16v2H4z" fill="currentColor"/></svg>',
        onInit: function (el, pswp) {
          el.setAttribute('download', '');
          el.setAttribute('rel', 'noopener');
          pswp.on('change', function () {
            el.href = pswp.currSlide.data.downloadUrl || pswp.currSlide.data.src;
          });
        },
      });

      if (showInfoBox) {
        pswp.ui.registerElement({
          name:     'lum-info-button',
          title:    'Copy image HTML',
          order:    9,
          isButton: true,
          tagName:  'button',
          html:     '<svg aria-hidden="true" class="pswp__icn" viewBox="0 0 24 24" width="32" height="32"><path d="M9.4 16.6 4.8 12l4.6-4.6L8 6l-6 6 6 6zm5.2 0L19.2 12l-4.6-4.6L16 6l6 6-6 6z" fill="currentColor"/></svg>',
          onInit: function (el) {
            el.classList.add('lum-lightbox-info-btn');
            el.addEventListener('click', function (e) {
              e.preventDefault();
              lumToggleInfoPanel(pswp);
            });
          },
        });
      }
    });

    function lumBuildSnippet(fullUrl, thumbUrl, w, h) {
      var dims = (w && h) ? ' width="' + w + '" height="' + h + '"' : '';
      return '<a href="' + fullUrl + '"><img class="alignnone size-full" src="' + thumbUrl + '"' + dims + ' /></a>';
    }

    function lumBuildMarkdownSnippet(fullUrl, thumbUrl, altText) {
      return '[![' + (altText || '') + '](' + thumbUrl + ')](' + fullUrl + ')';
    }

    function lumFallbackCopy(text, cb) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); } catch (e) {}
      document.body.removeChild(ta);
      cb();
    }

    function lumCopyFieldValue(panel, fieldSelector) {
      var feedback = panel.querySelector('.lum-lightbox-info-feedback');
      var value    = panel.querySelector(fieldSelector).value;
      var done = function () {
        feedback.textContent = 'Copied!';
        setTimeout(function () { feedback.textContent = ''; }, 2000);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(value).then(done).catch(function () {
          lumFallbackCopy(value, done);
        });
      } else {
        lumFallbackCopy(value, done);
      }
    }

    function lumEnsureInfoPanel(pswp) {
      var panel = pswp.element.querySelector('.lum-lightbox-info');
      if (panel) return panel;

      panel = document.createElement('div');
      panel.className = 'lum-lightbox-info';
      panel.innerHTML =
        '<div class="lum-lightbox-info-inner">' +
          '<span class="lum-lightbox-info-label">Direct image URL</span>' +
          '<input type="text" class="lum-lightbox-info-url" readonly>' +
          '<span class="lum-lightbox-info-label">Embed HTML</span>' +
          '<textarea class="lum-lightbox-info-html" readonly rows="2"></textarea>' +
          '<span class="lum-lightbox-info-label">Embed Markdown</span>' +
          '<textarea class="lum-lightbox-info-markdown" readonly rows="2"></textarea>' +
          '<span class="lum-lightbox-info-label lum-lightbox-info-shortcode-label" hidden>Shortcode</span>' +
          '<input type="text" class="lum-lightbox-info-url lum-lightbox-info-shortcode" readonly hidden>' +
          '<span class="lum-lightbox-info-label lum-lightbox-info-image-id-label" hidden>Image ID</span>' +
          '<input type="text" class="lum-lightbox-info-url lum-lightbox-info-image-id" readonly hidden>' +
          '<div class="lum-lightbox-info-actions">' +
            '<button type="button" class="lum-lightbox-info-copy">Copy HTML</button>' +
            '<button type="button" class="lum-lightbox-info-copy-md">Copy Markdown</button>' +
            '<span class="lum-lightbox-info-feedback" aria-live="polite"></span>' +
          '</div>' +
        '</div>';
      pswp.element.appendChild(panel);

      panel.querySelector('.lum-lightbox-info-copy').addEventListener('click', function () {
        lumCopyFieldValue(panel, '.lum-lightbox-info-html');
      });
      panel.querySelector('.lum-lightbox-info-copy-md').addEventListener('click', function () {
        lumCopyFieldValue(panel, '.lum-lightbox-info-markdown');
      });

      return panel;
    }

    function lumUpdateInfoPanel(pswp) {
      var panel = pswp.element.querySelector('.lum-lightbox-info');
      if (!panel || !panel.classList.contains('is-open')) return;
      var data = pswp.currSlide.data;

      panel.querySelector('.lum-lightbox-info-url').value = data.src;

      var htmlField = panel.querySelector('.lum-lightbox-info-html');
      htmlField.value = lumBuildSnippet(data.src, data.thumbUrl, 0, 0);

      var mdField = panel.querySelector('.lum-lightbox-info-markdown');
      mdField.value = lumBuildMarkdownSnippet(data.src, data.thumbUrl, data.alt);

      var scLabel = panel.querySelector('.lum-lightbox-info-shortcode-label');
      var scField = panel.querySelector('.lum-lightbox-info-shortcode');
      var hasShortcode = !!data.shortcode;
      scLabel.hidden = !hasShortcode;
      scField.hidden = !hasShortcode;
      if (hasShortcode) scField.value = data.shortcode;

      var idLabel = panel.querySelector('.lum-lightbox-info-image-id-label');
      var idField = panel.querySelector('.lum-lightbox-info-image-id');
      var hasId = data.imageId > 0;
      idLabel.hidden = !hasId;
      idField.hidden = !hasId;
      if (hasId) idField.value = String(data.imageId);

      var probe = new Image();
      probe.onload = function () {
        // Only apply if the panel is still showing this same slide.
        if (pswp.currSlide.data === data) {
          htmlField.value = lumBuildSnippet(data.src, data.thumbUrl, probe.naturalWidth, probe.naturalHeight);
        }
      };
      probe.src = data.thumbUrl;
    }

    function lumToggleInfoPanel(pswp) {
      var panel   = lumEnsureInfoPanel(pswp);
      var willOpen = !panel.classList.contains('is-open');
      panel.classList.toggle('is-open', willOpen);
      if (willOpen) lumUpdateInfoPanel(pswp);
    }

    pswp.on('change', function () {
      var imgId = pswp.currSlide && pswp.currSlide.data
        ? pswp.currSlide.data.imageId
        : 0;
      if (imgId && window.__lumHitUrl) {
        var seen = false;
        try {
          seen = !!sessionStorage.getItem('lum_img_' + imgId);
          if (!seen) sessionStorage.setItem('lum_img_' + imgId, '1');
        } catch (e) {}
        if (!seen) {
          var xh = new XMLHttpRequest();
          xh.open('POST', window.__lumHitUrl, true);
          xh.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
          xh.send('image_id=' + encodeURIComponent(imgId));
        }
      }
      if (showInfoBox) lumUpdateInfoPanel(pswp);
    });

    pswp.init();
  });
}());
</script>
LIGHTBOX;
    }
}
