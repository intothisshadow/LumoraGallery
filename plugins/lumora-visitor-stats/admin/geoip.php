<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Visitor Stats Plugin — Country Data Admin Page
 *
 * Imports a GeoLite2 Country download (upload, or a path on the server) and
 * removes it again. Batches run by AJAX; without a script the Continue button
 * runs them one at a time.
 *
 * @package    LumoraGallery
 * @subpackage Plugins
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.24.0
 */
define('LUMORA_ENTRY', true);

$_lumora_root = dirname(dirname(dirname(__DIR__)));
require_once $_lumora_root . '/include/bootstrap.php';
require_once $_lumora_root . '/admin/includes/admin_helpers.php';
require_once dirname(__DIR__) . '/VisitorStatsGeoIpService.php';

lumora_require_permission('site_configuration');

if (!PluginService::isEnabled('lumora-visitor-stats')) {
    http_response_code(404);
    exit('Not found.');
}

$base       = lumora_base_url() . 'plugins/lumora-visitor-stats/admin/';
$page_url   = $base . 'geoip.php';
$path_value = '';

// PHP discards the whole POST body, CSRF token included, when it exceeds post_max_size.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    lum_flash('That upload is larger than this server accepts. Put the file on the server and use its path instead.', 'danger');
    lumora_redirect($page_url);
}

/** Temporary path of an uploaded file, or an explanation of why there is none. */
$uploaded = static function (string $field): string {
    $file  = $_FILES[$field] ?? null;
    $error = is_array($file) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('That upload is larger than this server accepts. Put the file on the server and use its path instead.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        throw new RuntimeException('Choose every file the form asks for, then try again.');
    }
    return (string) $file['tmp_name'];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    lumora_csrf_validate();
    $action = (string) ($_POST['action'] ?? '');

    try {
        switch ($action) {
            case 'upload_zip':
                VisitorStatsGeoIpService::stageZip($uploaded('zip'));
                lumora_redirect($page_url);

            case 'upload_csv':
                VisitorStatsGeoIpService::stageCsv($uploaded('blocks'), $uploaded('locations'));
                lumora_redirect($page_url);

            case 'path':
                $path_value = (string) ($_POST['path'] ?? '');
                VisitorStatsGeoIpService::stageFromPath($path_value);
                lumora_redirect($page_url);

            case 'discover':
                $found = VisitorStatsGeoIpService::discover();
                if ($found === null) {
                    lum_flash('No GeoLite2 ZIP file was found next to the gallery or in the folders beside it.', 'warning');
                    lumora_redirect($page_url);
                }
                $path_value = $found;
                lum_flash('Found a download and filled in its path below. Nothing has been imported yet.', 'info');
                break;

            case 'continue':
                $result = VisitorStatsGeoIpService::step();
                if ($result['done']) {
                    lum_flash('Country data imported: ' . number_format($result['imported']) . ' address ranges.');
                }
                lumora_redirect($page_url);

            case 'cancel':
                VisitorStatsGeoIpService::cancel();
                lum_flash('The unfinished import was discarded.', 'info');
                lumora_redirect($page_url);

            case 'remove':
                VisitorStatsGeoIpService::clear();
                lum_flash('The country data was removed.');
                lumora_redirect($page_url);

            default:
                lumora_redirect($page_url);
        }
    } catch (RuntimeException $e) {
        lum_flash($e->getMessage(), 'danger');
        if ($action !== 'path') {
            lumora_redirect($page_url);
        }
    }
}

$page_h = h($page_url);
$csrf   = lumora_csrf_field();

// ── Current data ──────────────────────────────────────────────────────────────
$count = VisitorStatsGeoIpService::rangeCount();
$at    = VisitorStatsGeoIpService::importedAt();

if ($count > 0 && $at !== null) {
    $status = '<p class="mb-2">' . number_format($count) . ' IPv4 address ranges, imported on ' . h(date('j F Y', $at)) . '.</p>';
    if (VisitorStatsGeoIpService::isStale()) {
        $status .= '<div class="alert alert-warning py-2">This data was imported more than six months ago. Import a newer download to keep the numbers accurate.</div>';
    }
    $status .= '<form method="post" action="' . $page_h . '">' . $csrf
        . '<input type="hidden" name="action" value="remove">'
        . '<button type="submit" class="btn btn-sm btn-outline-danger">Remove the country data</button></form>';
} else {
    $status = '<p class="mb-0 text-muted">No country data is loaded.</p>';
}

// ── Unfinished import ─────────────────────────────────────────────────────────
$pending      = VisitorStatsGeoIpService::pending();
$pending_html = '';
if ($pending !== null) {
    $percent  = $pending['percent'];
    $imported = number_format($pending['imported']);
    $ajax_js  = json_encode($base . 'ajax_geoip_step.php');
    $token_js = json_encode(lumora_csrf_token());
    $done_js  = json_encode($page_url);

    $pending_html = <<<HTML
<div class="lum-adm-stat mb-4">
  <h5 class="mb-2">Import in progress</h5>
  <div class="progress mb-2" style="height:1rem">
    <div class="progress-bar" id="lum-geo-bar" role="progressbar" style="width:{$percent}%" aria-valuenow="{$percent}" aria-valuemin="0" aria-valuemax="100"></div>
  </div>
  <p class="small text-muted" id="lum-geo-status" aria-live="polite">{$percent}% read, {$imported} ranges so far. The data already loaded stays in use until this finishes.</p>
  <div class="d-flex gap-2">
    <form method="post" action="{$page_h}">{$csrf}<input type="hidden" name="action" value="continue">
      <button type="submit" class="btn btn-sm btn-primary" id="lum-geo-continue">Continue</button></form>
    <form method="post" action="{$page_h}">{$csrf}<input type="hidden" name="action" value="cancel">
      <button type="submit" class="btn btn-sm btn-outline-secondary">Cancel import</button></form>
  </div>
</div>
<script>
(function () {
  var bar = document.getElementById('lum-geo-bar');
  var status = document.getElementById('lum-geo-status');
  var button = document.getElementById('lum-geo-continue');
  button.disabled = true;

  function stop(message) {
    status.textContent = message;
    button.disabled = false;
  }

  function step() {
    var body = new FormData();
    body.append('csrf_token', {$token_js});
    fetch({$ajax_js}, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(function (data) {
        if (!data.success) {
          stop(data.message || 'The import failed.');
          return;
        }
        if (data.done) {
          window.location.replace({$done_js});
          return;
        }
        bar.style.width = data.percent + '%';
        bar.setAttribute('aria-valuenow', data.percent);
        status.textContent = data.percent + '% read, ' + data.imported.toLocaleString('en') + ' ranges so far.';
        window.setTimeout(step, 100);
      })
      .catch(function () { stop('The server did not answer. Use Continue to carry on.'); });
  }

  step();
}());
</script>
HTML;
}

// ── Import forms ──────────────────────────────────────────────────────────────
$path_h     = h($path_value);
$max_upload = h((string) ini_get('upload_max_filesize'));
$max_post   = h((string) ini_get('post_max_size'));

$content = <<<HTML
<p><a href="{$base}stats.php">&larr; Back to Visitor Stats</a></p>
<div class="lum-adm-stat mb-4">
  <h5 class="mb-2">Country data</h5>
  {$status}
</div>
{$pending_html}
<div class="lum-adm-stat mb-4">
  <h5 class="mb-2">Import GeoLite2 Country</h5>
  <p>Sign up for a free account at <a href="https://www.maxmind.com/en/geolite2/signup" rel="noopener noreferrer" target="_blank">MaxMind</a>, then download <strong>GeoLite2 Country</strong> in <strong>CSV</strong> format. Lumora does not download anything itself, and your use of the data is governed by MaxMind's licence.</p>

  <h6 class="mt-3">From a file on the server</h6>
  <form method="post" action="{$page_h}" class="mb-2">{$csrf}
    <input type="hidden" name="action" value="path">
    <label class="form-label" for="lum-geo-path">Full path of the ZIP file, or of the folder holding the two CSV files</label>
    <div class="input-group">
      <input type="text" class="form-control" id="lum-geo-path" name="path" value="{$path_h}">
      <button type="submit" class="btn btn-primary">Import</button>
    </div>
  </form>
  <form method="post" action="{$page_h}">{$csrf}
    <input type="hidden" name="action" value="discover">
    <button type="submit" class="btn btn-sm btn-outline-secondary">Discover GeoLite2 download</button>
  </form>

  <h6 class="mt-4">Upload the ZIP</h6>
  <p class="small text-muted">This server accepts files up to {$max_upload} ({$max_post} per form).</p>
  <form method="post" action="{$page_h}" enctype="multipart/form-data">{$csrf}
    <input type="hidden" name="action" value="upload_zip">
    <div class="input-group">
      <input type="file" class="form-control" name="zip" accept=".zip" required aria-label="GeoLite2 Country CSV ZIP">
      <button type="submit" class="btn btn-primary">Import</button>
    </div>
  </form>

  <h6 class="mt-4">Upload the two CSV files</h6>
  <form method="post" action="{$page_h}" enctype="multipart/form-data">{$csrf}
    <input type="hidden" name="action" value="upload_csv">
    <label class="form-label" for="lum-geo-blocks">GeoLite2-Country-Blocks-IPv4.csv</label>
    <input type="file" class="form-control mb-2" id="lum-geo-blocks" name="blocks" accept=".csv" required>
    <label class="form-label" for="lum-geo-locations">GeoLite2-Country-Locations-en.csv</label>
    <input type="file" class="form-control mb-2" id="lum-geo-locations" name="locations" accept=".csv" required>
    <button type="submit" class="btn btn-primary">Import</button>
  </form>
</div>
HTML;

lum_admin_page('Visitor Stats — Country Data', $content, 'lumora_visitor_stats');
