<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Migration 0012
 *
 * Stores each album's approved-image count and newest image date on the album
 * row, and adds two images indexes: (approved, added_at) for the latest-images
 * lists and (album_id, approved, pos) for album pages (DB version 18). Idempotent.
 *
 * @package    LumoraGallery
 * @subpackage Database
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.25.0
 * @see        AbstractMigration Base class every migration extends.
 * @see        GalleryService::rebuildAlbumCounts() Fills and repairs the stored counts.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class Migration0012_AddStoredAlbumCounts extends AbstractMigration
{
    public function up(): void
    {
        $prefix = LumoraDB::prefix();

        if (!$this->columnExists('albums', 'image_count')) {
            LumoraDB::query(
                "ALTER TABLE `{$prefix}albums`
                    ADD COLUMN `image_count` int UNSIGNED NOT NULL DEFAULT 0
                        COMMENT 'Approved images in this album (stored count)'
                    AFTER `hits`,
                    ADD COLUMN `latest_added_at` datetime NULL DEFAULT NULL
                        COMMENT 'Newest approved image added_at, NULL = none'
                    AFTER `image_count`"
            );
        }

        if (!$this->indexExists('images', 'approved_added')) {
            LumoraDB::query(
                "ALTER TABLE `{$prefix}images` ADD KEY `approved_added` (`approved`, `added_at`)"
            );
        }

        if (!$this->indexExists('images', 'album_approved_pos')) {
            LumoraDB::query(
                "ALTER TABLE `{$prefix}images` ADD KEY `album_approved_pos` (`album_id`, `approved`, `pos`)"
            );
        }

        // Refresh index statistics so the optimizer uses the new keys straight away.
        LumoraDB::query("ANALYZE TABLE `{$prefix}images`")->fetchAll();

        LumoraDB::query(
            "UPDATE `{$prefix}albums` a
             LEFT JOIN (SELECT album_id, COUNT(*) AS c, MAX(added_at) AS m
                        FROM `{$prefix}images` WHERE approved = 1 GROUP BY album_id) s
                    ON s.album_id = a.id
             SET a.image_count = COALESCE(s.c, 0), a.latest_added_at = s.m"
        );
    }

    public function down(): void
    {
        $prefix = LumoraDB::prefix();

        if ($this->indexExists('images', 'album_approved_pos')) {
            LumoraDB::query("ALTER TABLE `{$prefix}images` DROP KEY `album_approved_pos`");
        }
        if ($this->indexExists('images', 'approved_added')) {
            LumoraDB::query("ALTER TABLE `{$prefix}images` DROP KEY `approved_added`");
        }
        if ($this->columnExists('albums', 'image_count')) {
            LumoraDB::query(
                "ALTER TABLE `{$prefix}albums` DROP COLUMN `latest_added_at`, DROP COLUMN `image_count`"
            );
        }
    }
}
