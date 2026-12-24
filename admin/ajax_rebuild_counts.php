<?php
declare(strict_types=1);
/**
 * Lumora Gallery — AJAX: rebuild stored album image counts
 *
 * POST: csrf_token
 * Response: { "albums": N, "changed": N } or { "error": "…" }
 *
 * @package    LumoraGallery
 * @subpackage Admin
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.25.0
 */
define('LUMORA_ENTRY', true);
require_once dirname(__DIR__) . '/include/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (!lumora_has_permission('maintenance_tools')) {
    http_response_code(403);
    echo json_encode(['error' => 'Not authorised']);
    exit;
}

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !isset($_POST['csrf_token']) ||
    !hash_equals(lumora_csrf_token(), (string) $_POST['csrf_token'])
) {
    http_response_code(403);
    echo json_encode(['error' => 'CSRF validation failed']);
    exit;
}

try {
    $changed = GalleryService::rebuildAlbumCounts();
    $albums  = (int) LumoraDB::fetchValue('SELECT COUNT(*) FROM `{PREFIX}albums`');
} catch (PDOException $e) {
    lumora_log_failure('Rebuild album counts failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database error while rebuilding counts']);
    exit;
}

echo json_encode(['albums' => $albums, 'changed' => $changed]);
