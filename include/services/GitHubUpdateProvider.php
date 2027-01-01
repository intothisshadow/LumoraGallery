<?php
declare(strict_types=1);
/**
 * Lumora Gallery — GitHub Update Provider
 *
 * Fetches release metadata from the GitHub Releases API and constructs archive
 * download URLs using the standard GitHub archive format.
 *
 * Stable channel:     GET /repos/{owner}/{repo}/releases/latest
 *                     (GitHub excludes prereleases and drafts from this endpoint)
 * Prerelease channel: GET /repos/{owner}/{repo}/releases  (most recent
 *                     non-draft entry, whether marked prerelease or not)
 *
 * The active channel is selected via the `update_channel` config key
 * ('stable' default, or 'prerelease'). The repository is configurable via
 * `update_github_repo` so forks and self-hosted mirrors can point to their
 * own release source without code changes.
 *
 * An optional `update_github_token` raises the unauthenticated API rate
 * limit (60/hour) to the authenticated limit; sent as a Bearer token on
 * every request. Never required for public repos under normal usage.
 *
 * SHA-256 checksum: if the release contains `LumoraGallery-v{version}.zip.sha256`
 * (or, failing that, `sha256sums.txt`/`checksums.txt`), its content is fetched
 * and parsed to supply `sha256` in the returned metadata.  When absent,
 * `sha256` is null and `UpdaterService` skips the checksum verification step
 * (logged as a warning).
 *
 * Bundled plugin packages (`plugin-{id}-v{version}.zip` + `.sha256`) attached
 * to the same release are exposed as `plugins` — see parsePluginAssets() —
 * and bundled theme packages (`theme-{folder}-v{version}.zip`) as `themes`.
 *
 * @package    LumoraGallery
 * @subpackage Core
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.9.0
 * @see        AbstractUpdateProvider Interface this class implements.
 * @see        UpdaterService Consumes this provider for release downloads.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class GitHubUpdateProvider extends AbstractUpdateProvider
{
    /** Default repository identifier (owner/repo). */
    private const DEFAULT_REPO = 'intothisshadow/LumoraGallery';

    /** GitHub REST API v3 base URL. */
    private const API_BASE = 'https://api.github.com';

    /** GitHub base URL for source archive downloads. */
    private const ARCHIVE_BASE = 'https://github.com';

    // ── AbstractUpdateProvider interface ──────────────────────────────────────

    public function getName(): string
    {
        return 'GitHub Releases';
    }

    /**
     * Return the configured repository identifier (owner/repo), e.g.
     * "intothisshadow/LumoraGallery".
     */
    public function getSourceLabel(): string
    {
        return $this->repo();
    }

    /**
     * Return the GitHub releases listing page URL for the configured repository.
     */
    public function getReleasesUrl(): string
    {
        return self::ARCHIVE_BASE . '/' . $this->repo() . '/releases';
    }

    /**
     * Fetch the latest release metadata from the GitHub Releases API.
     *
     * GitHub API response fields mapped to the canonical metadata shape:
     *   tag_name     → latest_version  (leading 'v' stripped)
     *   published_at → release_date    (date portion only, YYYY-MM-DD)
     *   body         → release_notes   (Markdown; trimmed to 2 000 chars)
     *   html_url     → changelog_url   (GitHub release page)
     *   name         → release_name    (release title, may differ from tag)
     *   prerelease   → prerelease      (bool)
     *
     * `minimum_php` and `minimum_db` are extracted via simple regex from the
     * release body when present (e.g. "Minimum PHP: 8.3" or "minimum_db: 8").
     *
     * The release channel (`update_channel` config key) determines which
     * endpoint is queried — see class docblock.
     *
     * @return array{
     *   latest_version: string,
     *   release_date:   string|null,
     *   release_notes:  string|null,
     *   release_name:   string|null,
     *   download_url:   string|null,
     *   changelog_url:  string|null,
     *   minimum_php:    string|null,
     *   minimum_db:     int|null,
     *   sha256:         string|null,
     *   prerelease:     bool
     * }|null
     */
    public function fetchMetadata(): ?array
    {
        $data = $this->channel() === 'prerelease'
            ? $this->fetchLatestFromList()
            : $this->fetchLatestStable();

        if ($data === null) return null;

        return $this->mapRelease($data);
    }

    /**
     * Build the GitHub source archive download URL for a specific version.
     *
     * Format: https://github.com/{repo}/archive/refs/tags/v{version}.zip
     *
     * The `v` prefix is always added; any leading `v` in $version is stripped first
     * so both '1.9.0' and 'v1.9.0' produce the same URL.
     */
    public function buildArchiveUrl(string $version): string
    {
        $repo = $this->repo();
        $ver  = ltrim($version, 'v');
        return self::ARCHIVE_BASE . '/' . $repo . '/archive/refs/tags/v' . $ver . '.zip';
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    /** Return the configured repository identifier (owner/repo). */
    private function repo(): string
    {
        return (string) LumoraConfig::get('update_github_repo', self::DEFAULT_REPO);
    }

    /** Return the configured release channel: 'stable' (default) or 'prerelease'. */
    private function channel(): string
    {
        $channel = (string) LumoraConfig::get('update_channel', 'stable');
        return $channel === 'prerelease' ? 'prerelease' : 'stable';
    }

    /**
     * Standard GitHub API request headers, including an optional Bearer
     * token from the `update_github_token` config key.
     *
     * @return list<string>
     */
    private function apiHeaders(): array
    {
        $headers = [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ];

        $token = trim((string) LumoraConfig::get('update_github_token', ''));
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * Fetch the latest stable release via GitHub's /releases/latest endpoint.
     * This endpoint already excludes prereleases and drafts.
     *
     * @return array<string, mixed>|null
     */
    private function fetchLatestStable(): ?array
    {
        $url = self::API_BASE . '/repos/' . $this->repo() . '/releases/latest';
        $raw = $this->httpGet($url, $this->apiHeaders());
        if ($raw === null) return null;

        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return (is_array($data) && !empty($data['tag_name'])) ? $data : null;
    }

    /**
     * Fetch the most recent non-draft release (stable or prerelease) via
     * GitHub's /releases listing endpoint, for the 'prerelease' channel.
     *
     * @return array<string, mixed>|null
     */
    private function fetchLatestFromList(): ?array
    {
        $url = self::API_BASE . '/repos/' . $this->repo() . '/releases?per_page=10';
        $raw = $this->httpGet($url, $this->apiHeaders());
        if ($raw === null) return null;

        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data)) return null;

        foreach ($data as $release) {
            if (is_array($release) && empty($release['draft']) && !empty($release['tag_name'])) {
                return $release;
            }
        }

        return null;
    }

    /**
     * Map a raw GitHub API release object to the canonical metadata shape.
     *
     * @param array<string, mixed> $data
     * @return array{
     *   latest_version: string,
     *   release_date:   string|null,
     *   release_notes:  string|null,
     *   release_name:   string|null,
     *   download_url:   string|null,
     *   changelog_url:  string|null,
     *   minimum_php:    string|null,
     *   minimum_db:     int|null,
     *   sha256:         string|null,
     *   prerelease:     bool,
     *   plugins:        array<string, array{version: string, download_url: string, sha256_url: string|null}>,
     *   themes:         array<string, array{version: string, download_url: string, sha256_url: string|null}>
     * }
     */
    private function mapRelease(array $data): array
    {
        $tag         = trim((string) $data['tag_name']);
        $version     = ltrim($tag, 'v');
        $releaseDate = null;

        if (!empty($data['published_at'])) {
            // ISO 8601 "2026-07-01T12:00:00Z" — keep only the date part.
            $releaseDate = substr((string) $data['published_at'], 0, 10);
        }

        $notes = isset($data['body']) ? trim((string) $data['body']) : null;
        if ($notes === '') $notes = null;

        // Read the requirements before the notes are shortened, so their position doesn't matter.
        $minPhp = null;
        $minDb  = null;
        if ($notes !== null) {
            if (preg_match('/minimum[_ ]php[:\s]+([0-9]+\.[0-9]+)/i', $notes, $m)) {
                $minPhp = $m[1];
            }
            if (preg_match('/minimum[_ ]db[:\s]+([0-9]+)/i', $notes, $m)) {
                $minDb = (int) $m[1];
            }
        }

        // Truncate very long release notes for storage in the config table.
        // mb_strcut() (not substr()) — a byte-based cut can land in the middle
        // of a multi-byte UTF-8 character (release notes commonly contain
        // emoji), producing an invalid UTF-8 tail that makes json_encode()
        // return false for the whole payload, silently emptying the AJAX
        // update-check response.
        if ($notes !== null && strlen($notes) > 2000) {
            $notes = mb_strcut($notes, 0, 1997, 'UTF-8') . '…';
        }

        $releaseName  = isset($data['name']) ? trim((string) $data['name']) : null;
        if ($releaseName === '') $releaseName = null;

        $changelogUrl = isset($data['html_url']) ? trim((string) $data['html_url']) : null;
        $prerelease   = (bool) ($data['prerelease'] ?? false);

        // Prefer the curated release ZIP asset (LumoraGallery-v{version}.zip) when
        // present; it excludes .git* files, dev-only content, and runtime data that
        // GitHub's raw tag archive includes. Fall back to the raw tag archive URL
        // for releases cut without a curated asset.
        $downloadUrl = $this->findAssetUrl($data, 'lumoragallery-v' . $version . '.zip')
            ?? $this->buildArchiveUrl($version);

        // Core checksum: the exact companion of the curated ZIP first, then a
        // combined checksums file. Plugin/theme packages carry their own
        // .sha256 assets, which must never be mistaken for core's.
        $sha256    = null;
        $sumAssets = [
            'lumoragallery-v' . $version . '.zip.sha256',
            'sha256sums.txt',
            'checksums.txt',
        ];
        foreach ($sumAssets as $sumName) {
            $assetUrl = $this->findAssetUrl($data, $sumName);
            if ($assetUrl !== null) {
                $sha256 = $this->parseChecksumAsset($assetUrl, 'lumoragallery-v' . $version);
                break;
            }
        }

        $assets  = is_array($data['assets'] ?? null) ? $data['assets'] : [];
        $plugins = self::parsePluginAssets($assets);
        $themes  = self::parseThemeAssets($assets);

        return [
            'latest_version' => $version,
            'release_date'   => $releaseDate,
            'release_notes'  => $notes,
            'release_name'   => $releaseName,
            'download_url'   => $downloadUrl,
            'changelog_url'  => $changelogUrl,
            'minimum_php'    => $minPhp,
            'minimum_db'     => $minDb,
            'sha256'         => $sha256,
            'prerelease'     => $prerelease,
            'plugins'        => $plugins,
            'themes'         => $themes,
        ];
    }

    /**
     * Search a release's assets for one whose name matches exactly (case-insensitive),
     * returning its `browser_download_url`, or null when no such asset exists.
     *
     * @param array<string, mixed> $data
     */
    private function findAssetUrl(array $data, string $assetName): ?string
    {
        if (empty($data['assets']) || !is_array($data['assets'])) return null;

        $target = strtolower($assetName);
        foreach ($data['assets'] as $asset) {
            if (strtolower((string) ($asset['name'] ?? '')) === $target) {
                $url = $asset['browser_download_url'] ?? null;
                return $url !== null ? (string) $url : null;
            }
        }

        return null;
    }

    /**
     * Fetch a checksum asset file and extract the SHA-256 hash for the release archive.
     *
     * Handles two formats:
     *   Single-hash:  A 64-character lowercase hex string (possibly with a newline).
     *   Multi-entry:  sha256sum output — "{hash}  {filename}" one entry per line;
     *                 the line containing the archive filename is matched.
     *
     * $nameFragment is the archive filename (or a prefix of it) a multi-entry
     * line must contain. Returns the lowercase hex hash string, or null when
     * it cannot be found.
     */
    private function parseChecksumAsset(string $url, string $nameFragment): ?string
    {
        $raw = $this->httpGet($url);
        if ($raw === null) return null;

        $raw = trim($raw);

        // Single-hash file: exactly a 64-char hex string.
        if (preg_match('/^[a-f0-9]{64}$/i', $raw)) {
            return strtolower($raw);
        }

        // Multi-entry file: match the line containing the archive name.
        $archiveFragment = $nameFragment;
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if (str_contains(strtolower($line), strtolower($archiveFragment))
                && preg_match('/^([a-f0-9]{64})\s/i', $line, $m)) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    // ── Bundled plugin packages ───────────────────────────────────────────────

    /**
     * Pair up `plugin-{id}-v{version}.zip` assets with their `.sha256`
     * companions. When a release carries several versions for one id, the
     * highest wins. `sha256_url` is null when no companion asset exists.
     *
     * @param list<array<string, mixed>> $assets Raw GitHub release assets.
     * @return array<string, array{version: string, download_url: string, sha256_url: string|null}>
     */
    public static function parsePluginAssets(array $assets): array
    {
        return self::parsePackageAssets($assets, 'plugin');
    }

    /**
     * Same as parsePluginAssets() for `theme-{folder}-v{version}.zip` assets.
     *
     * @param list<array<string, mixed>> $assets
     * @return array<string, array{version: string, download_url: string, sha256_url: string|null}>
     */
    public static function parseThemeAssets(array $assets): array
    {
        return self::parsePackageAssets($assets, 'theme');
    }

    /**
     * @param list<array<string, mixed>> $assets
     * @return array<string, array{version: string, download_url: string, sha256_url: string|null}>
     */
    private static function parsePackageAssets(array $assets, string $kind): array
    {
        $urls = [];
        foreach ($assets as $asset) {
            if (!is_array($asset)) continue;
            $name = strtolower((string) ($asset['name'] ?? ''));
            $url  = (string) ($asset['browser_download_url'] ?? '');
            if ($name !== '' && $url !== '') $urls[$name] = $url;
        }

        $packages = [];
        foreach ($urls as $name => $url) {
            if (!preg_match('/^' . $kind . '-([a-z0-9_-]+?)-v([0-9]+(?:\.[0-9]+)*)\.zip$/', $name, $m)) continue;

            [, $id, $version] = $m;
            if (isset($packages[$id]) && version_compare($packages[$id]['version'], $version, '>=')) continue;

            $packages[$id] = [
                'version'      => $version,
                'download_url' => $url,
                'sha256_url'   => $urls[$name . '.sha256'] ?? null,
            ];
        }

        ksort($packages);
        return $packages;
    }

    /**
     * Download a release asset (a package ZIP) as a string, capped at
     * $maxBytes. Returns null on failure or when the cap is exceeded.
     */
    public function downloadAsset(string $url, int $maxBytes): ?string
    {
        $ctx = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 60,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'user_agent'      => 'Lumora Gallery/' . LUMORA_VERSION,
                'ignore_errors'   => false,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        set_error_handler(static fn(): bool => true);
        try {
            $data = file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
        } finally {
            restore_error_handler();
        }

        return ($data === false || $data === '' || strlen($data) > $maxBytes) ? null : $data;
    }

    /**
     * Fetch a small text asset (a checksum file) and extract the SHA-256 for
     * $filename, in the same single-hash / sha256sum formats core uses.
     */
    public function fetchChecksumFor(string $url, string $filename): ?string
    {
        return $this->parseChecksumAsset($url, $filename);
    }

    /** True when $url is an https download URL under the configured repository's releases. */
    public function isTrustedAssetUrl(string $url): bool
    {
        $prefix = self::ARCHIVE_BASE . '/' . $this->repo() . '/releases/download/';
        return str_starts_with($url, $prefix);
    }
}
