<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Batch Add AJAX Handler
 *
 * Processes a chunk of new images for a given album.
 * Called repeatedly by the batch.php frontend until done=true.
 *
 * How the stateless chunking works
 * ---------------------------------
 * lumora_scan_new_images() returns only images NOT yet in the database.
 * We always slice from offset 0 and process the first $limit files.
 * After a successful chunk those files are in the DB, so the next call
 * receives a shorter list — naturally advancing through all images without
 * needing an explicit offset that would go stale as the list shrinks.
 *
 * POST params:
 *   album      int    Album ID
 *   limit      int    How many to process this call (max 100, default 50)
 *   batch_opt  array  Optional extra settings from plugins (string => string)
 *   csrf_token string
 *
 * JSON response:
 *   {
 *     "processed":      10,   // images successfully added this call
 *     "thumbs_skipped": 0,    // of those, how many had thumbnail generation skipped by a plugin
 *     "errors":         [],   // array of per-file error strings
 *     "done":           false // true when no more unprocessed images remain
 *   }
 *
 * @package    LumoraGallery
 * @subpackage Admin
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.0.0
 */
define('LUMORA_ENTRY', true);
require_once dirname(__DIR__) . '/include/bootstrap.php';

// ── Auth ──────────────────────────────────────────────────────────────────────
// The batch-add page (batch.php) itself requires the 'batch_add' permission;
// mirror that here since this AJAX handler is invoked directly by its JS.
if (!lumora_has_permission('batch_add')) {
    http_response_code(403);
    echo json_encode(['error' => 'Not authorised']);
    exit;
}

// ── CSRF ──────────────────────────────────────────────────────────────────────
if (!isset($_POST['csrf_token']) || !hash_equals(lumora_csrf_token(), $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['error' => 'CSRF validation failed']);
    exit;
}

// ── Input ─────────────────────────────────────────────────────────────────────
$album_id = lumora_int($_POST['album'] ?? 0, 0, 1);
$limit    = min(100, max(1, lumora_int($_POST['limit'] ?? 50, 50, 1, 100)));

// Plugin-supplied options: short string keys/values only, capped in count.
$batch_opts = [];
if (isset($_POST['batch_opt']) && is_array($_POST['batch_opt'])) {
    foreach (array_slice($_POST['batch_opt'], 0, 20, true) as $key => $value) {
        if (is_string($key) && is_string($value) && preg_match('/^[a-z0-9_-]{1,40}$/', $key) === 1) {
            $batch_opts[$key] = mb_substr($value, 0, 100);
        }
    }
}

if ($album_id === 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing album']);
    exit;
}

// ── Validate album ────────────────────────────────────────────────────────────
$album = LumoraDB::fetchOne('SELECT id, folder FROM `{PREFIX}albums` WHERE id = ?', [$album_id]);
if (!$album) {
    http_response_code(404);
    echo json_encode(['error' => 'Album not found']);
    exit;
}

// A contributor holds 'batch_add' but may only process albums explicitly
// assigned to them via AlbumAssignmentService — re-checked here since this
// endpoint is called directly by batch.php's JS, not just reached via a
// filtered dropdown.
$current_user    = lumora_current_user();
$current_user_id = (int) ($current_user['user_id'] ?? 0);
if (!AlbumAssignmentService::userCanAccessAlbum($current_user_id, $album_id)) {
    http_response_code(403);
    echo json_encode(['error' => 'Not authorised for this album']);
    exit;
}

// ── Scan for new images ───────────────────────────────────────────────────────
// lumora_scan_new_images() filters out files already in the DB, so the list
// shrinks naturally as each chunk is processed.  We always slice from index 0.
if (!is_dir(lumora_album_path($album['folder']))) {
    lumora_log('error', 'Batch add: album folder is missing: albums/' . $album['folder']);
}
$all_new = lumora_scan_new_images($album['folder'], $album_id);
$chunk   = array_slice($all_new, 0, $limit);
$done    = count($all_new) <= $limit; // true when this is the last (or only) chunk

// ── Process chunk ─────────────────────────────────────────────────────────────
$processed      = 0;
$thumbs_skipped = 0;
$errors         = [];

// Give shared-hosts time for large thumbnails (most allow at least 60 s).
set_time_limit(180);

foreach ($chunk as $filename) {
    try {
        $result = ThumbnailService::batchAddImage($filename, $album['folder'], $album_id, $current_user_id, $batch_opts, $skipped);
    } catch (\Throwable $e) {
        lumora_log_failure('Batch add failed for albums/' . $album['folder'] . '/' . $filename . ': ' . $e->getMessage());
        $result = false;
    }
    if ($result !== false) {
        $processed++;
        if ($skipped) $thumbs_skipped++;
    } else {
        $errors[] = 'Failed: ' . $filename;
    }
}

// Guard against an infinite loop: if we had files to process but none succeeded,
// stop immediately rather than asking the client to retry the same broken files.
if (!$done && $processed === 0 && !empty($chunk)) {
    $done = true;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'processed'      => $processed,
    'thumbs_skipped' => $thumbs_skipped,
    'errors'         => $errors,
    'done'           => $done,
]);
