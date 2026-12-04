<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Visitor Stats Plugin — Uninstall
 *
 * Removes the pageview log, the imported country data and the plugin's
 * setting. Required only when an admin deletes the plugin with its data.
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

require_once __DIR__ . '/VisitorStatsGeoIpService.php';

VisitorStatsGeoIpService::clear();
UpdaterService::removeDirectory(VisitorStatsGeoIpService::directory());

LumoraDB::query('DROP TABLE IF EXISTS `{PREFIX}stats_hits`');
LumoraConfig::delete('visitor_stats_schema');
