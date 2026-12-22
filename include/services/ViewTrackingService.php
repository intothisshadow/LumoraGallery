<?php
declare(strict_types=1);
/**
 * Lumora Gallery — View Tracking Service
 *
 * Records page and image views posted by the small script on public pages, so
 * the pages themselves make no database writes and stay cacheable.
 *
 * @package    LumoraGallery
 * @subpackage Core
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.25.0
 * @see        ThemeRenderer::renderViewBeacon() The script that posts to ajax_hit.php.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class ViewTrackingService
{
    /** Page types the beacon may report. */
    public const PAGE_TYPES = ['site', 'category', 'album'];

    /** Case-insensitive User-Agent fragments treated as crawlers. */
    private const BOT_PATTERNS = [
        'bot', 'crawl', 'spider', 'slurp', 'archive.org', 'facebookexternalhit',
        'preview', 'headless', 'monitor', 'pingdom', 'uptime',
    ];

    /** True for an empty User-Agent or one matching a known crawler pattern. */
    public static function isBot(string $userAgent): bool
    {
        if ($userAgent === '') return true;

        $ua = strtolower($userAgent);
        foreach (self::BOT_PATTERNS as $pattern) {
            if (str_contains($ua, $pattern)) return true;
        }
        return false;
    }

    /** True when the current request should not be counted: a crawler or signed-in staff. */
    public static function shouldSkip(): bool
    {
        return self::isBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) || lumora_is_logged_in();
    }

    /**
     * Seconds between online-list refreshes for one visitor; the page script
     * waits this long before reporting the visitor again.
     */
    public static function onlineRefreshSeconds(): int
    {
        $minutes = max(1, (int) LumoraConfig::get('who_is_online_duration', '5'));
        return max(30, intdiv($minutes * 60, 2));
    }

    /**
     * Record one page view: the album hit counter (when enabled), the Visitor
     * Stats pageview hook, and optionally the visitor's online entry.
     *
     * @param string $type     One of self::PAGE_TYPES.
     * @param int    $id       Album or category ID; 0 for 'site'.
     * @param string $referrer The visitor's original referrer, as seen by the page script.
     * @param bool   $hit      Also increment the album's view counter.
     * @param bool   $online   Also refresh the visitor's online-list entry.
     * @return bool False when the type or item is not valid.
     */
    public static function recordPageView(string $type, int $id, string $referrer, bool $hit, bool $online): bool
    {
        if (!in_array($type, self::PAGE_TYPES, true)) return false;

        if ($type === 'album') {
            if (GalleryService::getAlbum($id, true) === null) return false;
            if ($hit && LumoraConfig::get('count_album_views', '1') === '1') {
                GalleryService::incrementAlbumHits($id);
            }
        } elseif ($type === 'category') {
            if (GalleryService::getCategory($id) === null) return false;
        } else {
            $id = 0;
        }

        HookService::doAction('lumora_pageview', $type, $id, substr($referrer, 0, 2048));

        if ($online) {
            GalleryService::trackVisitor();
        }
        return true;
    }
}
