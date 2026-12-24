<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Admin: Cache
 *
 * Installs and removes the managed static-asset cache headers and the
 * optional LiteSpeed page-cache rule in the site's root .htaccess.
 *
 * @package    LumoraGallery
 * @subpackage Admin
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.25.0
 * @see        CacheHeaderService Writes the managed .htaccess blocks.
 */
define('LUMORA_ENTRY', true);
require_once dirname(__DIR__) . '/include/bootstrap.php';
require_once __DIR__ . '/includes/admin_helpers.php';
lumora_require_permission('site_configuration');

$self   = lumora_base_url() . 'admin/cache.php';
$self_h = h($self);
$csrf   = h(lumora_csrf_token());

// ── POST handling ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    lumora_csrf_validate();

    $act = isset($_POST['action']) ? (string) $_POST['action'] : '';

    if ($act === 'save_cache_purge') {
        $on = LumoraConfig::sanitizeValue('litespeed_cache_purge', $_POST['litespeed_cache_purge'] ?? '0');
        InstallationService::saveSetting('litespeed_cache_purge', $on);
        lum_flash($on === '1' ? 'LiteSpeed Cache Purge enabled.' : 'LiteSpeed Cache Purge disabled.');
        lumora_redirect($self);
    }

    if ($act === 'write_cache_headers') {
        $result = CacheHeaderService::writeRules();
        lum_flash(
            $result['success'] ? 'Cache-control rules written to .htaccess.' : $result['error'],
            $result['success'] ? 'success' : 'danger'
        );
        lumora_redirect($self);
    }

    if ($act === 'remove_cache_headers') {
        $result = CacheHeaderService::removeRules();
        lum_flash(
            $result['success'] ? 'Cache-control rules removed from .htaccess.' : $result['error'],
            $result['success'] ? 'success' : 'danger'
        );
        lumora_redirect($self);
    }

    if ($act === 'write_page_cache') {
        $ttl = (int) LumoraConfig::sanitizeValue('litespeed_page_cache_ttl', $_POST['page_cache_ttl'] ?? '0');
        if ($ttl <= 0) {
            lum_flash('Enter a TTL greater than 0 seconds to enable page caching.', 'danger');
            lumora_redirect($self);
        }
        $result = CacheHeaderService::writePageCacheRules($ttl);
        if ($result['success']) {
            InstallationService::saveSetting('litespeed_page_cache_ttl', (string) $ttl);
        }
        lum_flash(
            $result['success'] ? 'Page caching enabled (' . $ttl . 's TTL).' : $result['error'],
            $result['success'] ? 'success' : 'danger'
        );
        lumora_redirect($self);
    }

    if ($act === 'remove_page_cache') {
        $result = CacheHeaderService::removePageCacheRules();
        if ($result['success']) {
            InstallationService::saveSetting('litespeed_page_cache_ttl', '0');
        }
        lum_flash(
            $result['success'] ? 'Page caching disabled.' : $result['error'],
            $result['success'] ? 'success' : 'danger'
        );
        lumora_redirect($self);
    }
}

// ── Data preparation ──────────────────────────────────────────────────────────
$server_env = ServerEnvironmentService::detect();
$cache_hdrs = CacheHeaderService::status();
$page_cache = CacheHeaderService::pageCacheStatus();

$v_server_name = h($server_env['name']);

$cache_hdrs_badge = $cache_hdrs['managed_present']
    ? '<span class="badge bg-success ms-2">✓ installed</span>'
    : '<span class="badge bg-secondary ms-2">not installed</span>';
$v_cache_hdrs_path = h($cache_hdrs['path']);
$cache_hdrs_action_label    = $cache_hdrs['managed_present'] ? '↻ Update' : '⬇ Install';
$cache_hdrs_remove_disabled = $cache_hdrs['managed_present'] ? '' : ' disabled';

$page_cache_badge = $page_cache['managed_present']
    ? '<span class="badge bg-success ms-2">✓ enabled</span>'
    : '<span class="badge bg-secondary ms-2">disabled</span>';
$stored_page_cache_ttl = (int) lumora_config('litespeed_page_cache_ttl', '0');
$v_page_cache_ttl = h((string) ($stored_page_cache_ttl > 0 ? $stored_page_cache_ttl : 600));
$page_cache_action_label    = $page_cache['managed_present'] ? '↻ Update' : '⚡ Enable';
$page_cache_remove_disabled = $page_cache['managed_present'] ? '' : ' disabled';

$litespeed_badge = $server_env['is_litespeed']
    ? '<span class="badge bg-success ms-2">LiteSpeed detected</span>'
    : '<span class="badge bg-secondary ms-2">Not LiteSpeed</span>';
$chk_purge = lumora_config('litespeed_cache_purge', '0') === '1' ? ' checked' : '';
$purge_note_h = $server_env['is_litespeed']
    ? '<span class="text-success">✓ LiteSpeed/OpenLiteSpeed detected on this server — this toggle is active.</span>'
    : '<span class="text-muted">Detected web server: ' . $v_server_name . ' — this toggle has no effect until Lumora is served by LiteSpeed or OpenLiteSpeed.</span>';

// ── Page content ──────────────────────────────────────────────────────────────
$content = <<<HTML
<p class="text-muted small mb-3">
  Web server: <strong>{$v_server_name}</strong>{$litespeed_badge}.
  Both options below write a clearly marked block into the site's root <code>.htaccess</code>
  and never touch anything else in that file. Updates to Lumora keep these blocks.
</p>

<!-- ── Static Asset Cache Headers ────────────────────────────────── -->
<div class="lum-adm-card mb-4">
  <h5 class="mb-1">🚀 Static Asset Cache Headers{$cache_hdrs_badge}</h5>
  <p class="text-muted small mb-3">
    Images, thumbnails, and theme CSS/JS are served directly by the web server rather than
    through PHP, so their browser-caching headers have to come from the web server itself.
    This installs a clearly-marked, removable block of standard <code>mod_expires</code> /
    <code>mod_headers</code> directives, read identically by Apache and LiteSpeed/OpenLiteSpeed.
    It sets long-lived immutable caching for images/thumbnails/fonts and a shorter cache window
    for CSS/JS. Has no effect on nginx or Caddy, which don't read <code>.htaccess</code>
    files — configure caching at the server level on those instead.
  </p>
  <p class="text-muted small mb-3">Managed file: <code class="small">{$v_cache_hdrs_path}</code></p>
  <div class="d-flex gap-2 flex-wrap">
    <form method="post" action="{$self_h}" class="d-inline">
      <input type="hidden" name="action"     value="write_cache_headers">
      <input type="hidden" name="csrf_token" value="{$csrf}">
      <button type="submit" class="btn btn-sm btn-outline-primary">
        {$cache_hdrs_action_label} Recommended Rules
      </button>
    </form>
    <form method="post" action="{$self_h}" class="d-inline">
      <input type="hidden" name="action"     value="remove_cache_headers">
      <input type="hidden" name="csrf_token" value="{$csrf}">
      <button type="submit" class="btn btn-sm btn-outline-secondary"{$cache_hdrs_remove_disabled}>
        ✕ Remove Rules
      </button>
    </form>
  </div>
</div>

<!-- ── LiteSpeed Page Caching, opt-in ──────────────────── -->
<div class="lum-adm-card mb-4">
  <h5 class="mb-1">⚡ LiteSpeed Page Caching (Advanced){$page_cache_badge}</h5>
  <p class="text-muted small mb-3">
    Turns on LiteSpeed Cache page caching for the public gallery via a <code>CacheEnable</code>
    directive — for hosts where server-level LSCache configuration isn't available to you
    (e.g. some DirectAdmin/shared-hosting LiteSpeed setups with no WebAdmin console access).
    LiteSpeed-only (<code>&lt;IfModule LiteSpeed&gt;</code>); a no-op block on Apache, nginx, or
    Caddy. Public pages send no session cookie to anonymous visitors, and the admin panel is
    excluded via <code>admin/.htaccess</code>. The home, category, album, latest and most-viewed
    pages are marked cacheable for visitors who are not signed in; the random page never is.
  </p>
  <div class="alert alert-info py-2 small mb-3">
    <strong>Counting:</strong> views are reported by a small script on the page, so album and
    image view counts and Visitor Stats still count visits served from cache. The view numbers
    and the Who Is Online strip shown on a cached page can be up to the TTL below out of date.
    To refresh cached pages immediately after you change content, turn on LiteSpeed Cache Purge
    below.
  </div>
  <form method="post" action="{$self_h}" class="d-flex gap-2 align-items-end flex-wrap mb-0">
    <input type="hidden" name="csrf_token" value="{$csrf}">
    <div>
      <label class="form-label small mb-1" for="page_cache_ttl">Cache TTL (seconds)</label>
      <input type="number" name="page_cache_ttl" id="page_cache_ttl" min="1" max="86400"
             value="{$v_page_cache_ttl}" class="form-control form-control-sm" style="width:140px">
    </div>
    <button type="submit" name="action" value="write_page_cache" class="btn btn-sm btn-outline-primary">
      {$page_cache_action_label}
    </button>
    <button type="submit" name="action" value="remove_page_cache"
            class="btn btn-sm btn-outline-secondary"{$page_cache_remove_disabled}>
      ✕ Disable
    </button>
  </form>
</div>

<!-- ── LiteSpeed Cache Purge ───────────────────────────── -->
<div class="lum-adm-card mb-4">
  <h5 class="mb-1">🧹 LiteSpeed Cache Purge</h5>
  <form method="post" action="{$self_h}" class="mb-0">
    <input type="hidden" name="action"     value="save_cache_purge">
    <input type="hidden" name="csrf_token" value="{$csrf}">
    <input type="hidden" name="litespeed_cache_purge" value="0">
    <div class="form-check form-switch mb-2">
      <input class="form-check-input" type="checkbox" id="litespeed_cache_purge"
             name="litespeed_cache_purge" value="1"{$chk_purge}>
      <label class="form-check-label fw-semibold" for="litespeed_cache_purge">Purge the cache after changes</label>
    </div>
    <div class="form-text">
      <strong>Off by default.</strong> When enabled, Lumora sends an LSCache purge-all header
      after content-changing admin actions (image uploads/edits/deletes, album and category
      changes, theme changes, and configuration saves) so LiteSpeed Cache never serves a stale
      page after you make a change. It has no effect on Apache, nginx, Caddy, or any server
      without LiteSpeed Cache active — safe to leave on regardless of your hosting.
    </div>
    <div class="form-text mt-1 mb-3">{$purge_note_h}</div>
    <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
  </form>
</div>
HTML;

lum_admin_page('Cache', $content, 'cache');
