<?php
declare(strict_types=1);
/**
 * Lumora Gallery — View Counter (AJAX)
 *
 * Receives the views reported by the script on public pages and by the
 * PhotoSwipe lightbox, so the pages themselves stay free of database writes.
 * Crawlers and signed-in staff are ignored. Repeat views are throttled by the
 * script in the visitor's browser, not by a server session.
 *
 * No CSRF token is required: incrementing a public view counter is not a
 * sensitive or destructive action.
 *
 * POST params:
 *   image_id  int     An image view (lightbox).
 *   type      string  A page view: site | category | album.
 *   id        int     Album or category ID for a page view.
 *   hit       0|1     Count the album view itself (the script sends 1 once per tab session).
 *   online    0|1     Refresh the visitor's Who Is Online entry.
 *   ref       string  document.referrer of the page, for Visitor Stats.
 *
 * JSON response:
 *   { "ok": true }   — recorded, or deliberately ignored (bot, staff, gallery offline)
 *   { "ok": false }  — missing or invalid parameters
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

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

// Answer success without counting so the script never logs console errors.
if (lumora_config('gallery_offline', '0') === '1' || ViewTrackingService::shouldSkip()) {
    echo json_encode(['ok' => true]);
    exit;
}

$image_id = lumora_int($_POST['image_id'] ?? 0, 0, 1);
$type     = (string) ($_POST['type'] ?? '');

if ($image_id > 0) {
    increment_image_hits($image_id);
    HookService::doAction('lumora_pageview', 'image', $image_id);
    echo json_encode(['ok' => true]);
    exit;
}

$ok = $type !== '' && ViewTrackingService::recordPageView(
    $type,
    lumora_int($_POST['id'] ?? 0, 0, 0),
    (string) ($_POST['ref'] ?? ''),
    ($_POST['hit'] ?? '0') === '1',
    ($_POST['online'] ?? '0') === '1'
);

if (!$ok) {
    http_response_code(400);
}
echo json_encode(['ok' => $ok]);
