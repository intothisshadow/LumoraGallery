<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Homepage / Category browser
 *
 * Routes:
 *   /              → gallery home: recently updated albums + categories + latest additions + stats + who is online
 *   /?cat=N        → browse a category (sub-categories + albums + latest
 *                    additions from the whole subtree)
 *   /?view=latest      → most recently added images
 *   /?view=latest&cat=N        → most recently added images within category N
 *   /?view=most_viewed → all-time most viewed images (gallery-wide)
 *   /?view=most_viewed&album=N → most viewed images within album N
 *   /?view=most_viewed&cat=N   → most viewed images within category N
 *   /?view=random      → random selection
 *   /?view=random&cat=N        → random selection within category N
 *   Each of the above also takes &page=N for pagination.
 *
 * @package    LumoraGallery
 * @subpackage Routing
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.0.0
 */

define('LUMORA_ENTRY', true);
require_once __DIR__ . '/include/bootstrap.php';

// ── Input sanitisation ────────────────────────────────────────────────────────
$cat_id   = lumora_int($_GET['cat']   ?? 0, 0, 0);
$album_id = lumora_int($_GET['album'] ?? 0, 0, 0);
$view     = in_array($_GET['view'] ?? '', ['latest', 'most_viewed', 'random'], true)
    ? $_GET['view']
    : '';
$per_page = max(12, (int) lumora_config('per_page', 48));
$page    = lumora_int($_GET['page'] ?? 1, 1, 1);

// Nav context override: set when the current page is scoped to a
// single album or category, so {NAVIGATION}'s "Most Viewed" link can carry
// that context forward instead of always pointing at the gallery-wide view.
$nav_album_id = null;
$nav_cat_id   = null;

// ── Route ─────────────────────────────────────────────────────────────────────
$content    = '';
$page_title = '';

$beacon_type = 'site';
$beacon_id   = 0;
$cacheable   = true;

if ($view !== '') {
    // Random order must differ on every load, so it is never cached.
    $cacheable = $view !== 'random';

    // ── Special gallery-wide views ──────────────────────────────────────────
    $view_titles = [
        'latest'      => 'Latest Images',
        'most_viewed' => 'Most Viewed',
        'random'      => 'Random Images',
    ];

    // Most Viewed respects the current album/category context, if any —
    // album takes precedence when both are present. Latest and Random
    // respect a category context too, but have no album-level scoping.
    if ($view === 'most_viewed') {
        $view_titles['most_viewed'] = match (true) {
            $album_id > 0 => 'Most Viewed in This Album',
            $cat_id   > 0 => 'Most Viewed in This Category',
            default       => 'Most Viewed in Gallery',
        };
        if ($album_id > 0) {
            $nav_album_id = $album_id;
        } elseif ($cat_id > 0) {
            $nav_cat_id = $cat_id;
        }
    } elseif ($cat_id > 0) {
        $view_titles[$view] .= ' in This Category';
        $nav_cat_id = $cat_id;
    }

    $page_title = $view_titles[$view] . ' — ';
    $offset     = ($page - 1) * $per_page;

    // Random's ordering must stay fixed across paginated requests (a fresh
    // shuffle on every page load would duplicate/skip images between
    // pages), so a seed is generated once and carried in the pagination
    // URLs; reloading the base ?view=random URL (no seed) reshuffles.
    $seed = 0;
    if ($view === 'random') {
        $seed = lumora_int($_GET['seed'] ?? 0, 0, 1, 2147483647);
        if ($seed === 0) {
            $seed = random_int(1, 2147483647);
        }
    }

    if ($view === 'latest' && $cat_id > 0) {
        $images = GalleryService::getLatestImagesInCategorySubtree($cat_id, $per_page, $offset);
        $total  = GalleryService::countLatestImagesInCategorySubtree($cat_id);
    } else {
        $images = match ($view) {
            'latest'      => get_latest_images($per_page, $offset),
            'most_viewed' => get_most_viewed_images(
                $per_page,
                $album_id > 0 ? $album_id : null,
                $cat_id   > 0 ? $cat_id   : null,
                $offset
            ),
            default       => get_random_images($per_page, $offset, $seed, $cat_id > 0 ? $cat_id : null),
        };
        $total = match ($view) {
            'latest'      => count_latest_images(),
            'most_viewed' => count_most_viewed_images(
                $album_id > 0 ? $album_id : null,
                $cat_id   > 0 ? $cat_id   : null
            ),
            default       => count_random_images($cat_id > 0 ? $cat_id : null),
        };
    }

    $qs = 'view=' . $view;
    if ($view === 'most_viewed' && $album_id > 0) {
        $qs .= '&album=' . $album_id;
    } elseif ($cat_id > 0) {
        $qs .= '&cat=' . $cat_id;
    }
    if ($view === 'random') {
        $qs .= '&seed=' . $seed;
    }
    $url_pat = lumora_base_url() . '?' . $qs . '&page=%d';
    $pag     = lumora_pagination($total, $per_page, $page, $url_pat);

    $content = '<h2 class="lum-section-title">' . h($view_titles[$view]) . '</h2>'
        . lumora_render_thumbgrid($images, $pag)
        . lumora_render_lightbox_js(lumora_base_url());

} elseif ($cat_id > 0) {
    // ── Category page ─────────────────────────────────────────────────────
    $cat = get_category($cat_id);
    if (!$cat) {
        http_response_code(404);
        $content = '<div class="alert alert-warning">Category not found.</div>';
    } else {
        $page_title = h($cat['name']) . ' — ';
        $nav_cat_id  = $cat_id;
        $beacon_type = 'category';
        $beacon_id   = $cat_id;
        $breadcrumb = lumora_render_breadcrumb(get_category_breadcrumb($cat_id));

        // Sub-categories
        $subcats = get_categories($cat_id);
        $albums  = get_albums($cat_id);

        $content = $breadcrumb;

        if (!empty($cat['description'])) {
            $content .= '<p class="lum-cat-desc">' . nl2br(h($cat['description'])) . '</p>';
        }

        if (!empty($albums)) {
            $content .= '<h2 class="lum-section-title">Albums</h2>'
                . lumora_render_catgrid($albums, 'album');
        }

        if (!empty($subcats)) {
            $mt = !empty($albums) ? ' mt-4' : '';
            $content .= '<h2 class="lum-section-title' . $mt . '">Sub-categories</h2>'
                . lumora_render_categories($subcats);
        }

        // Latest Additions — recent images from this category's own albums
        // and every descendant sub-category's albums, at any depth. Shares
        // latest_images_count with the home page's own Latest Additions
        // section, so an admin only has to tune one setting.
        $latest_images_count = max(0, (int) lumora_config('latest_images_count', '8'));
        $latest_in_cat = $latest_images_count > 0
            ? GalleryService::getLatestImagesInCategorySubtree($cat_id, $latest_images_count)
            : [];
        if (!empty($latest_in_cat)) {
            $mt = (!empty($albums) || !empty($subcats)) ? ' mt-4' : '';
            $view_all_url = h(lumora_theme_preview_link(lumora_base_url() . '?view=latest&cat=' . $cat_id));
            $content .= '<div class="d-flex justify-content-between align-items-center' . $mt . ' mb-2">'
                . '<h2 class="lum-section-title mb-0">Latest Additions</h2>'
                . '<a href="' . $view_all_url . '" class="btn btn-sm btn-outline-primary">View all</a>'
                . '</div>'
                . lumora_render_thumbgrid($latest_in_cat)
                . lumora_render_lightbox_js(lumora_base_url());
        }

        if (empty($subcats) && empty($albums)) {
            $content .= '<div class="alert alert-secondary">This category is empty.</div>';
        }
    }
} else {
    // ── Home page ─────────────────────────────────────────────────────────
    $stats               = get_gallery_stats();
    $root_cats           = get_categories(0);
    $latest_images_count = max(0, (int) lumora_config('latest_images_count', '8'));
    $latest              = $latest_images_count > 0 ? get_latest_images($latest_images_count) : [];
    $latest_albums_count = max(0, (int) lumora_config('latest_albums_count', '5'));
    $latest_albums       = $latest_albums_count > 0 ? get_latest_updated_albums($latest_albums_count) : [];

    // 1. Recently Updated Albums (above categories)
    if (!empty($latest_albums)) {
        $content .= '<h2 class="lum-section-title">Recently Updated</h2>'
            . lumora_render_catgrid($latest_albums, 'album');
    }

    // 2. Root categories
    if (!empty($root_cats)) {
        $mt = !empty($latest_albums) ? ' mt-4' : '';
        $content .= '<h2 class="lum-section-title' . $mt . '">Categories</h2>'
            . lumora_render_categories($root_cats);
    }

    // 3. Latest Additions (thumbnail grid)
    if (!empty($latest)) {
        $view_all_url = h(lumora_theme_preview_link(lumora_base_url() . '?view=latest'));
        $content .= '<div class="d-flex justify-content-between align-items-center mt-4 mb-2">'
            . '<h2 class="lum-section-title mb-0">Latest Additions</h2>'
            . '<a href="' . $view_all_url . '" class="btn btn-sm btn-outline-primary">View all</a>'
            . '</div>'
            . lumora_render_thumbgrid($latest)
            . lumora_render_lightbox_js(lumora_base_url());
    }

    // Empty gallery notice
    if (empty($root_cats) && empty($latest)) {
        $content .= '<div class="alert alert-info">The gallery is empty. '
            . '<a href="' . h(lumora_base_url() . 'admin/') . '">Add some content</a> to get started.</div>';
    }

    // 4. Stats (moved to bottom)
    $content .= '<hr class="mt-4">'
        . lumora_render_stats($stats);

    // 5. Who Is Online
    $content .= lumora_render_who_is_online();
}

if (http_response_code() === 200) {
    $content .= ThemeRenderer::renderViewBeacon($beacon_type, $beacon_id);
    $cacheable ? CacheHeaderService::markPublicPageCacheable() : CacheHeaderService::markPageUncacheable();
}

$extra_tokens = ['{PAGE_TITLE}' => $page_title];
if ($nav_album_id !== null || $nav_cat_id !== null) {
    $extra_tokens['{NAVIGATION}'] = ThemeRenderer::renderNav($nav_album_id, $nav_cat_id);
}

lumora_render_page($content, $extra_tokens);
