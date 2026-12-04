<?php
declare(strict_types=1);
/**
 * Lumora Gallery — On-Demand Thumbnails Plugin — Uninstall
 *
 * Removes the albums/.htaccess rewrite rule, the plugin's settings and its
 * cache files. Required only when an admin deletes the plugin with its data.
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

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

require_once __DIR__ . '/version.php';
require_once __DIR__ . '/OnDemandThumbnailService.php';

// First, so a rule that cannot be removed aborts before anything else is lost.
$removed = OnDemandThumbnailService::removeHtaccess();
if ($removed !== true) {
    throw new RuntimeException($removed);
}

foreach (['odt_rate_limit_enabled', 'odt_rate_limit_max_requests', 'odt_batch_default_mode'] as $key) {
    LumoraConfig::delete($key);
}

$rate_limit_file = LUMORA_ROOT . 'cache' . DIRECTORY_SEPARATOR . '.odt_ratelimit.json';
if (is_file($rate_limit_file)) {
    unlink($rate_limit_file);
}
UpdaterService::removeDirectory(LUMORA_ROOT . 'cache' . DIRECTORY_SEPARATOR . '.odt_delete');
