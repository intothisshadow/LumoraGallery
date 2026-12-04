<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Visitor Stats Plugin — AJAX: Country Data Import Batch
 *
 * Runs one batch of the unfinished import and reports progress; the import
 * page calls it until done.
 *
 * POST parameters: csrf_token.
 * Response JSON: { success: bool, done: bool, imported?: int, percent?: int, message?: string }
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

header('Content-Type: application/json; charset=utf-8');

if (!lumora_has_permission('site_configuration')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'done' => true, 'message' => 'Forbidden']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(lumora_csrf_token(), (string) ($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'done' => true, 'message' => 'Invalid CSRF token']);
    exit;
}

if (!PluginService::isEnabled('lumora-visitor-stats')) {
    http_response_code(404);
    echo json_encode(['success' => false, 'done' => true, 'message' => 'Plugin is disabled.']);
    exit;
}

try {
    $result = VisitorStatsGeoIpService::step();
    if ($result['done']) {
        lum_flash('Country data imported: ' . number_format($result['imported']) . ' address ranges.');
    }
    echo json_encode(['success' => true] + $result);
} catch (RuntimeException $e) {
    echo json_encode(['success' => false, 'done' => true, 'message' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log('Lumora: Visitor Stats country import failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'done' => true, 'message' => 'The import failed. See the PHP error log.']);
}
exit;
