<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Coppermine Importer Plugin — Uninstall
 *
 * Removes the importer's rows from the shared migration status and log
 * tables. Imported gallery content is kept. Required only when an admin
 * deletes the plugin with its data.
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

// Queried directly: MigrationService swallows errors, and a failure here must keep the files.
foreach (['migration_status', 'migration_log'] as $table) {
    LumoraDB::query(
        "DELETE FROM `{PREFIX}{$table}` WHERE source IN (?, ?)",
        [LUMORA_CPG_IMPORTER_SOURCE, LUMORA_CPG_IMPORTER_SYNC_SOURCE]
    );
}
