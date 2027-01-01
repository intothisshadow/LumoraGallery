<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Updater Service
 *
 * Orchestrates the multi-step in-dashboard update process.  Each public stage
 * method performs one discrete unit of work and returns a standardised result
 * array so the AJAX controller can report granular progress.
 *
 * ── Stage flow ────────────────────────────────────────────────────────────────
 *
 *   preflight → download → verify → backup → maintenance
 *             → extract → validate → replace → migrate → cleanup
 *
 * The stages preflight through backup are non-destructive and purely prepare
 * artefacts in the working directory.  From maintenance onward, live application
 * state is modified; any failure in those stages triggers rollback().
 *
 * ── State persistence ─────────────────────────────────────────────────────────
 *
 * A JSON lock file at {LUMORA_ROOT}cache/.updates/lock.json is held for the
 * duration of the update.  It stores the target version, download URL, SHA-256
 * checksum, paths to the archive/extract/backup directories, the currently active
 * stage, and whether maintenance mode has been enabled.  Subsequent AJAX calls
 * read this file so no state needs to travel as POST parameters.
 *
 * ── Rollback ──────────────────────────────────────────────────────────────────
 *
 * Before the replace stage overwrites anything, the files it will touch are
 * copied to the backup directory. rollback() restores config.php, the database
 * and those files, confirms the restored version.php matches the pre-update
 * version, then calls stageCleanup(false) to disable maintenance mode and
 * release the lock. If any restore step fails, maintenance mode and the lock
 * stay in place so the site is never reopened in a mismatched state.
 *
 * ── Hosting compatibility ──────────────────────────────────────────────────────
 *
 * The entire update workflow uses only standard PHP filesystem functions.
 * No SSH, shell_exec, or CLI tools are required.  FTP credentials support
 * is a planned future enhancement.
 *
 * @package    LumoraGallery
 * @subpackage Core
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.9.0
 * @see        AbstractUpdateProvider Supplies the release/download metadata this class consumes.
 * @see        BackupService Distinct sibling — the manual "Full Backups" feature, not the automatic update backup.
 * @see        SchemaService The migrate stage delegates to runPendingMigrations().
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class UpdaterService
{
    // ── Stage constants ───────────────────────────────────────────────────────

    public const STAGE_PREFLIGHT   = 'preflight';
    public const STAGE_DOWNLOAD    = 'download';
    public const STAGE_VERIFY      = 'verify';
    public const STAGE_BACKUP      = 'backup';
    public const STAGE_MAINTENANCE = 'maintenance';
    public const STAGE_EXTRACT     = 'extract';
    public const STAGE_VALIDATE    = 'validate';
    public const STAGE_REPLACE     = 'replace';
    public const STAGE_MIGRATE     = 'migrate';
    public const STAGE_CLEANUP     = 'cleanup';

    /**
     * Ordered stage sequence used by the progress UI.
     *
     * @var list<string>
     */
    public const STAGE_SEQUENCE = [
        self::STAGE_PREFLIGHT,
        self::STAGE_DOWNLOAD,
        self::STAGE_VERIFY,
        self::STAGE_BACKUP,
        self::STAGE_MAINTENANCE,
        self::STAGE_EXTRACT,
        self::STAGE_VALIDATE,
        self::STAGE_REPLACE,
        self::STAGE_MIGRATE,
        self::STAGE_CLEANUP,
    ];

    /**
     * Human-readable labels for each stage, keyed by STAGE_* constant.
     *
     * @var array<string, string>
     */
    public const STAGE_LABELS = [
        self::STAGE_PREFLIGHT   => 'Pre-flight checks',
        self::STAGE_DOWNLOAD    => 'Download archive',
        self::STAGE_VERIFY      => 'Verify integrity',
        self::STAGE_BACKUP      => 'Create update backup (config + database)',
        self::STAGE_MAINTENANCE => 'Maintenance mode',
        self::STAGE_EXTRACT     => 'Extract archive',
        self::STAGE_VALIDATE    => 'Validate files',
        self::STAGE_REPLACE     => 'Replace application files',
        self::STAGE_MIGRATE     => 'Run database migrations',
        self::STAGE_CLEANUP     => 'Cleanup & finish',
    ];

    /**
     * Top-level paths (relative to LUMORA_ROOT) that removeObsoleteFiles()
     * must never delete, independent of whatever $preserve it was called
     * with — belt-and-braces on top of stageReplace()'s own $preserve list,
     * specifically so a mistake computing $preserve elsewhere can never
     * put user-uploaded album content, the runtime cache, or config.php at
     * risk. albums/ in particular holds user-uploaded gallery content and
     * must never be touched by any part of the update pipeline.
     *
     * @var list<string>
     */
    private const ALWAYS_PROTECTED = ['config.php', 'albums', 'cache'];

    /**
     * Max ZIP entries / total uncompressed bytes accepted from an
     * administrator-uploaded release package — a provider-fetched
     * release has no such cap since it comes from a trusted, configured
     * source, but a manual upload is arbitrary admin-supplied input and
     * needs its own sanity limits before anything is extracted.
     */
    private const MAX_UPLOAD_ENTRIES = 20000;
    private const MAX_UPLOAD_UNCOMPRESSED_SIZE = 500 * 1024 * 1024;

    // ── Path helpers ──────────────────────────────────────────────────────────

    /** Working directory for all update artefacts. */
    public static function updatesDir(): string
    {
        return LUMORA_ROOT . 'cache' . DIRECTORY_SEPARATOR . '.updates' . DIRECTORY_SEPARATOR;
    }

    /** JSON lock file. */
    private static function lockFile(): string
    {
        return self::updatesDir() . 'lock.json';
    }

    /** Downloaded archive path for a given version. */
    public static function archivePath(string $version): string
    {
        return self::updatesDir() . 'lumora-v' . ltrim($version, 'v') . '.zip';
    }

    /** Directory where the archive is extracted. */
    private static function extractDir(): string
    {
        return self::updatesDir() . 'extract' . DIRECTORY_SEPARATOR;
    }

    /** Directory where the backup is written. */
    private static function backupDir(): string
    {
        return self::updatesDir() . 'backup' . DIRECTORY_SEPARATOR;
    }

    /** Copies of the application files the Replace stage overwrites. */
    private static function filesBackupDir(): string
    {
        return self::backupDir() . 'files' . DIRECTORY_SEPARATOR;
    }

    /** Index of which files were backed up and which were newly added. */
    private static function filesIndexPath(): string
    {
        return self::backupDir() . 'files-index.json';
    }

    /** Append-only update log file. */
    private static function logFile(): string
    {
        return self::updatesDir() . 'update.log';
    }

    /** Presence of this file indicates maintenance mode is active. */
    private static function maintenanceFlagFile(): string
    {
        return self::updatesDir() . '.maintenance_active';
    }

    /**
     * Durable record of every file installed by the last successful
     * Replace stage, used by removeObsoleteFiles() to detect files a newer
     * release no longer ships. Unlike lock.json, this is never deleted by
     * releaseLock() — it must survive across update sessions to be useful.
     */
    private static function fileManifestPath(): string
    {
        return self::updatesDir() . 'file-manifest.json';
    }

    // ── Lock file management ──────────────────────────────────────────────────

    /**
     * Return true when an update lock is currently held.
     */
    public static function isUpdateRunning(): bool
    {
        return file_exists(self::lockFile());
    }

    /**
     * Acquire the update lock for the given version.
     *
     * Creates the updates working directory on first use.
     * Returns false when a lock is already held.
     *
     * @param string               $version Target version string (e.g. '1.9.0').
     * @param array<string, mixed> $extra   Additional fields to merge into the lock.
     */
    public static function acquireLock(string $version, array $extra = []): bool
    {
        if (self::isUpdateRunning()) {
            return false;
        }

        self::ensureUpdatesDir();

        $lock = array_merge([
            'version'            => $version,
            'stage'              => self::STAGE_PREFLIGHT,
            'started_at'         => time(),
            'archive_path'       => self::archivePath($version),
            'extract_dir'        => self::extractDir(),
            'backup_dir'         => self::backupDir(),
            'extracted_app_root' => null,
            'download_url'       => null,
            'sha256'             => null,
            'provider'           => '',
            'maintenance'        => false,
        ], $extra);

        return file_put_contents(
            self::lockFile(),
            json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        ) !== false;
    }

    /**
     * Delete the update lock file.
     */
    public static function releaseLock(): void
    {
        $path = self::lockFile();
        if (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * Return the current lock data as an array, or null when no lock is held.
     *
     * @return array<string, mixed>|null
     */
    public static function getLockInfo(): ?array
    {
        $path = self::lockFile();
        if (!file_exists($path)) return null;

        $raw = file_get_contents($path);
        if ($raw === false) return null;

        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Merge updated fields into the existing lock file.
     *
     * @param array<string, mixed> $updates
     */
    public static function updateLock(array $updates): void
    {
        $lock = self::getLockInfo() ?? [];
        $lock = array_merge($lock, $updates);
        file_put_contents(
            self::lockFile(),
            json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    // ── Stage dispatcher ──────────────────────────────────────────────────────

    /**
     * Run the named update stage and return a result array.
     *
     * The $version parameter is required only for STAGE_PREFLIGHT; all
     * subsequent stages read state from the lock file.
     *
     * @param string $stage   One of the STAGE_* constants.
     * @param string $version Target version (required for STAGE_PREFLIGHT).
     *
     * @return array{
     *   success: bool,
     *   stage:   string,
     *   message: string,
     *   next:    string|null,
     *   details: list<string>
     * }
     */
    public static function runStage(string $stage, string $version = '', array $options = []): array
    {
        // Allow long-running stages without hitting PHP's default 30-second limit.
        set_time_limit(180);

        try {
            return match ($stage) {
                self::STAGE_PREFLIGHT   => self::stagePreflight($version, $options),
                self::STAGE_DOWNLOAD    => self::stageDownload(),
                self::STAGE_VERIFY      => self::stageVerify(),
                self::STAGE_BACKUP      => self::stageBackup(),
                self::STAGE_MAINTENANCE => self::stageMaintenance(),
                self::STAGE_EXTRACT     => self::stageExtract(),
                self::STAGE_VALIDATE    => self::stageValidate(),
                self::STAGE_REPLACE     => self::stageReplace(),
                self::STAGE_MIGRATE     => self::stageMigrate(),
                self::STAGE_CLEANUP     => self::stageCleanup(true),
                default => self::fail($stage, "Unknown update stage: {$stage}"),
            };
        } catch (\Throwable $e) {
            self::logUpdate('error', "Stage {$stage} threw unexpectedly: " . $e->getMessage());
            return self::fail($stage, 'Unexpected error: ' . $e->getMessage());
        }
    }

    // ── Stage implementations ─────────────────────────────────────────────────

    /**
     * Stage 1 — Pre-flight checks.
     *
     * Verifies prerequisites, acquires the update lock, and fetches release
     * metadata (download URL + optional SHA-256) from the configured provider.
     */
    private static function stagePreflight(string $version, array $options = []): array
    {
        if ($version === '') {
            return self::fail(self::STAGE_PREFLIGHT, 'Target version not specified.');
        }

        // Resume: lock already held for this version means preflight passed.
        if (self::isUpdateRunning()) {
            $lock = self::getLockInfo();
            if ($lock !== null && $lock['version'] === $version) {
                return self::ok(
                    self::STAGE_PREFLIGHT,
                    'Pre-flight checks already completed.',
                    self::STAGE_DOWNLOAD,
                    ['Resuming existing update session for v' . $version . '.']
                );
            }
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Another update is already in progress. ' .
                'If no update is running, the previous session may have been interrupted. ' .
                'Use the Abort button to reset.'
            );
        }

        // Early PHP check against the minimum named in the release notes, which may
        // be missing. The verify stage checks the package's own LUMORA_MIN_PHP.
        $cached = UpdateService::getCachedStatus();
        $infra  = self::runInfraChecks($cached['minimum_php']);
        $details = $infra['details'];

        if (!empty($infra['errors'])) {
            return self::fail(self::STAGE_PREFLIGHT, 'Pre-flight checks failed.', $infra['errors']);
        }

        // Fetch provider metadata for download URL + optional checksum.
        $provider = AbstractUpdateProvider::createFromConfig();
        $meta     = null;
        $sha256   = null;
        $dlUrl    = null;

        try {
            $meta = $provider->fetchMetadata();
        } catch (\Throwable) {
            // Non-fatal: fall back to cached URL below.
        }

        if ($meta !== null) {
            $sha256 = $meta['sha256'] ?? null;
            $dlUrl  = $meta['download_url'] ?? null;
        }

        // Fall back to the URL already in the update check cache.
        if ($dlUrl === null) {
            $dlUrl = $cached['download_url'];
        }

        // Last resort: construct URL from the provider's build method.
        if ($dlUrl === null) {
            $dlUrl = $provider->buildArchiveUrl($version);
        }

        // Acquire the lock.
        $acquired = self::acquireLock($version, [
            'download_url'    => $dlUrl,
            'sha256'          => $sha256,
            'provider'        => $provider->getName(),
            'replace_plugins' => (bool) ($options['replace_plugins'] ?? false),
            'replace_themes'  => (bool) ($options['replace_themes']  ?? false),
        ]);

        if (!$acquired) {
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Could not create the update working directory. '
                . 'Ensure the cache/ directory is writable.'
            );
        }

        $details[] = '✓ Update lock acquired';
        $details[] = '✓ Provider: ' . $provider->getName();
        $details[] = $sha256 !== null
            ? '✓ SHA-256 checksum available for integrity verification'
            : '⚠ No SHA-256 checksum found — integrity verification will be skipped';

        self::logUpdate('info', "Preflight passed for v{$version} via {$provider->getName()}");

        return self::ok(
            self::STAGE_PREFLIGHT,
            'Pre-flight checks passed.',
            self::STAGE_DOWNLOAD,
            $details
        );
    }

    /**
     * Error message when the connected database server is below the minimum a
     * package declares in its version.php, or null when it passes or the
     * package declares none (or the server version can't be read).
     */
    private static function databaseMinimumError(string $versionPhpContent): ?string
    {
        $min = DatabaseRequirementService::extractMinimums($versionPhpContent);
        if ($min['mysql'] === null && $min['mariadb'] === null) {
            return null;
        }

        try {
            $info = DatabaseRequirementService::serverInfo();
        } catch (\Throwable) {
            return null;
        }

        $mysql   = $min['mysql']   ?? '0';
        $mariadb = $min['mariadb'] ?? '0';
        if (DatabaseRequirementService::meetsMinimum($info, $mysql, $mariadb) !== false) {
            return null;
        }

        return 'This release needs a newer database server. '
            . DatabaseRequirementService::unsupportedMessage($info, $mysql, $mariadb);
    }

    /**
     * The minimum PHP version a package declares in its version.php, or null
     * when it declares none. Parsed as text: the package may use syntax this
     * server cannot run, so its code must not be executed to find out.
     */
    private static function packageMinimumPhp(string $versionPhpContent): ?string
    {
        $pattern = "/define\\(\\s*'LUMORA_MIN_PHP'\\s*,\\s*'([0-9]+(?:\\.[0-9]+)*)'\\s*\\)/";
        return preg_match($pattern, $versionPhpContent, $m) ? $m[1] : null;
    }

    /** Error message when this server's PHP is older than $minPhp, or null when it is new enough. */
    private static function phpMinimumError(?string $minPhp): ?string
    {
        if ($minPhp === null || version_compare(PHP_VERSION, $minPhp, '>=')) {
            return null;
        }

        return 'This release requires PHP ' . $minPhp
            . '. Your server is running PHP ' . PHP_VERSION
            . '. Please upgrade PHP before installing this update.';
    }

    /**
     * Shared hosting-environment checks — ZipArchive extension, PHP version
     * (against a caller-supplied minimum, which comes from a different
     * source depending on the caller), free disk space, and filesystem
     * writability. Used by both stagePreflight() (a provider-fetched
     * release's minimum_php from the release-check cache) and
     * acquireLockFromUpload() (an uploaded package's own LUMORA_MIN_PHP,
     * read directly out of its version.php — see that method's docblock).
     *
     * @return array{errors: list<string>, details: list<string>}
     */
    private static function runInfraChecks(?string $minPhp): array
    {
        $details = [];
        $errors  = [];

        // PHP ZipArchive extension.
        if (!class_exists('ZipArchive')) {
            $errors[] = 'PHP ZipArchive extension is required. Enable ext-zip on your server.';
        } else {
            $details[] = '✓ PHP ZipArchive available';
        }

        // PHP version compatibility.
        $phpError = self::phpMinimumError($minPhp);
        if ($phpError !== null) {
            $errors[] = $phpError;
        } else {
            $details[] = '✓ PHP ' . PHP_VERSION . ' is compatible';
        }

        // Disk space (require at least 80 MB free for download + extract + backup).
        $cacheDir   = LUMORA_ROOT . 'cache';
        $freeBytes  = disk_free_space(is_dir($cacheDir) ? $cacheDir : LUMORA_ROOT);
        if ($freeBytes === false) {
            $details[] = '⚠ Could not determine available disk space; proceeding with caution';
        } elseif ($freeBytes < 83886080) {
            $errors[] = 'Insufficient disk space: '
                . lumora_format_bytes((int) $freeBytes) . ' available; '
                . 'at least 80 MB is recommended for the update process.';
        } else {
            $details[] = '✓ ' . lumora_format_bytes((int) $freeBytes) . ' disk space available';
        }

        // Write permission.
        if (!is_writable(LUMORA_ROOT)) {
            $errors[] = 'The Lumora root directory is not writable by the web server. '
                . 'Please adjust file permissions and try again.';
        } else {
            $details[] = '✓ File system is writable';
        }

        return ['errors' => $errors, 'details' => $details];
    }

    /**
     * Validate an administrator-uploaded ZIP archive and initialize an
     * update session for it exactly as stagePreflight() does for a
     * provider-fetched release — except the target version is read
     * directly out of the uploaded archive's own version.php
     * (LUMORA_VERSION) instead of the release-check cache, and the
     * minimum-PHP requirement is likewise read from the archive's own
     * LUMORA_MIN_PHP rather than provider metadata, since a manually
     * uploaded package may not correspond to any GitHub release at all.
     *
     * Once accepted, the uploaded file is moved to the exact same
     * archivePath($version) a downloaded release would occupy —
     * stageDownload() already skips re-fetching when a non-empty archive
     * is already present there, so every stage from Download onward runs
     * completely unmodified via the normal run_stage AJAX flow; no other
     * stage needs to know or care that this update came from an upload
     * rather than a network fetch.
     *
     * @param array<string,mixed> $options Same shape stagePreflight() accepts
     *                                     (replace_plugins/replace_themes).
     * @return array{success: bool, stage: string, message: string, next: string|null, details: list<string>}
     */
    public static function acquireLockFromUpload(string $uploadedTmpPath, array $options = []): array
    {
        if (self::isUpdateRunning()) {
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Another update is already in progress. '
                . 'If no update is running, the previous session may have been interrupted. '
                . 'Use the Abort button to reset.'
            );
        }

        if (!is_file($uploadedTmpPath)) {
            return self::fail(self::STAGE_PREFLIGHT, 'The uploaded file could not be found.');
        }

        if (!class_exists('ZipArchive')) {
            return self::fail(self::STAGE_PREFLIGHT, 'PHP ZipArchive extension is required. Enable ext-zip on your server.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($uploadedTmpPath, \ZipArchive::RDONLY) !== true) {
            return self::fail(self::STAGE_PREFLIGHT, 'The uploaded file is not a valid ZIP archive.');
        }

        $numFiles = $zip->count();
        if ($numFiles === 0) {
            $zip->close();
            return self::fail(self::STAGE_PREFLIGHT, 'The uploaded archive is empty.');
        }
        if ($numFiles > self::MAX_UPLOAD_ENTRIES) {
            $zip->close();
            return self::fail(self::STAGE_PREFLIGHT, 'The archive contains too many files to be a valid Lumora Gallery release package.');
        }

        $names             = [];
        $totalUncompressed = 0;
        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) continue;

            $name = (string) $stat['name'];
            if (lumora_is_unsafe_zip_entry_name($name)) {
                $zip->close();
                return self::fail(
                    self::STAGE_PREFLIGHT,
                    'Archive contains an unsafe path entry: ' . $name . '. Aborting for security.'
                );
            }

            $names[]            = $name;
            $totalUncompressed += (int) $stat['size'];
        }

        if ($totalUncompressed > self::MAX_UPLOAD_UNCOMPRESSED_SIZE) {
            $zip->close();
            return self::fail(self::STAGE_PREFLIGHT, 'The archive is too large to be processed safely.');
        }

        $versionEntry = self::findZipVersionEntry($names);
        if ($versionEntry === null) {
            $zip->close();
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Could not locate version.php inside the uploaded archive. '
                . 'The archive may not be a valid Lumora Gallery release package.'
            );
        }

        $versionContent = $zip->getFromName($versionEntry);
        $zip->close();

        if ($versionContent === false) {
            return self::fail(self::STAGE_PREFLIGHT, 'Could not read version.php from the uploaded archive.');
        }

        if (!preg_match("/define\\(\\s*'LUMORA_VERSION'\\s*,\\s*'([0-9]+(?:\\.[0-9]+)*)'\\s*\\)/", $versionContent, $vm)) {
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Could not determine the version of the uploaded package (LUMORA_VERSION not found in version.php).'
            );
        }
        $version = $vm[1];

        $infra = self::runInfraChecks(self::packageMinimumPhp($versionContent));
        $dbError = self::databaseMinimumError($versionContent);
        if ($dbError !== null) {
            $infra['errors'][] = $dbError;
        }
        if (!empty($infra['errors'])) {
            return self::fail(self::STAGE_PREFLIGHT, 'Pre-flight checks failed.', $infra['errors']);
        }

        self::ensureUpdatesDir();
        $archivePath = self::archivePath($version);

        // Move (not copy) — PHP's upload tmp file is single-use for this request.
        if (!@rename($uploadedTmpPath, $archivePath)) {
            // rename() can fail across filesystem boundaries (e.g. a tmp dir on
            // a different mount than cache/); fall back to copy + delete.
            if (!copy($uploadedTmpPath, $archivePath)) {
                return self::fail(
                    self::STAGE_PREFLIGHT,
                    'Could not store the uploaded archive. Check permissions on cache/.updates/.'
                );
            }
            @unlink($uploadedTmpPath);
        }

        $acquired = self::acquireLock($version, [
            'download_url'    => null,
            'sha256'          => null,
            'provider'        => 'Manual Upload',
            'replace_plugins' => (bool) ($options['replace_plugins'] ?? false),
            'replace_themes'  => (bool) ($options['replace_themes']  ?? false),
        ]);

        if (!$acquired) {
            return self::fail(
                self::STAGE_PREFLIGHT,
                'Could not create the update working directory. Ensure the cache/ directory is writable.'
            );
        }

        self::logUpdate('info', "Manual ZIP upload accepted for v{$version} ({$numFiles} entries)");

        $details = array_merge($infra['details'], [
            '✓ Archive validated (' . $numFiles . ' entries)',
            '✓ Detected version: ' . $version,
        ]);

        return self::ok(
            self::STAGE_PREFLIGHT,
            'Uploaded package accepted (v' . $version . ').',
            null,
            $details
        );
    }

    /**
     * Locate a version.php entry inside a ZIP's flat entry-name list, up to
     * two directory levels deep — mirrors findAppRoot()'s three checked
     * depths, but against zip entry names rather than an already-extracted
     * filesystem tree, so the target version can be read straight out of
     * the archive before anything is extracted.
     *
     * @param list<string> $names
     */
    private static function findZipVersionEntry(array $names): ?string
    {
        if (in_array('version.php', $names, true)) {
            return 'version.php';
        }

        $candidates = [];
        foreach ($names as $name) {
            if (!str_ends_with($name, '/version.php')) continue;
            $depth = substr_count(rtrim($name, '/'), '/');
            if ($depth <= 2 && !isset($candidates[$depth])) {
                $candidates[$depth] = $name;
            }
        }

        if (empty($candidates)) return null;

        ksort($candidates);
        return reset($candidates);
    }

    /**
     * Stage 2 — Download the release archive.
     */
    private static function stageDownload(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_DOWNLOAD, 'No active update lock. Please restart from Pre-flight.');
        }

        $version     = (string) $lock['version'];
        $dlUrl       = $lock['download_url'];
        $archivePath = self::archivePath($version);

        // Resume: if a non-empty archive already exists, skip re-download.
        // Checked before the download_url requirement below because a
        // manually uploaded package (acquireLockFromUpload()) deliberately
        // has no download_url at all: the archive is already
        // staged at this exact path, so this is the normal, expected path
        // for that flow, not a resume-after-interruption edge case.
        if (file_exists($archivePath) && filesize($archivePath) > 0) {
            self::logUpdate('info', "Archive already present at {$archivePath}; skipping download");
            return self::ok(
                self::STAGE_DOWNLOAD,
                'Archive already downloaded.',
                self::STAGE_VERIFY,
                ['Previously downloaded archive found; proceeding to verification.']
            );
        }

        if ($dlUrl === null) {
            return self::fail(self::STAGE_DOWNLOAD, 'No download URL in update lock. Please restart from Pre-flight.');
        }

        self::logUpdate('info', "Downloading v{$version} from {$dlUrl}");

        $ctx = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 120,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'user_agent'      => 'Lumora Gallery/' . LUMORA_VERSION,
                'ignore_errors'   => false,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        set_error_handler(static fn(): bool => true);
        try {
            $data = file_get_contents($dlUrl, false, $ctx);
        } finally {
            restore_error_handler();
        }

        if ($data === false || strlen($data) === 0) {
            self::logUpdate('error', "Download failed from {$dlUrl}");
            return self::fail(
                self::STAGE_DOWNLOAD,
                'Download failed. Check server connectivity and try again. '
                . 'Ensure the server can make outbound HTTPS requests.'
            );
        }

        if (file_put_contents($archivePath, $data) === false) {
            self::logUpdate('error', "Could not write archive to {$archivePath}");
            return self::fail(self::STAGE_DOWNLOAD, 'Could not write downloaded archive to disk. Check permissions.');
        }

        $size = strlen($data);
        self::logUpdate('info', "Downloaded " . lumora_format_bytes($size) . " to {$archivePath}");

        return self::ok(
            self::STAGE_DOWNLOAD,
            'Archive downloaded (' . lumora_format_bytes($size) . ').',
            self::STAGE_VERIFY,
            ['Saved as: ' . basename($archivePath)]
        );
    }

    /**
     * Stage 3 — Verify archive integrity and its PHP requirement.
     *
     * Validates SHA-256 checksum (when available), confirms the ZIP structure, and
     * refuses a package that needs a newer PHP while the site is still untouched.
     * Checksums protect against corruption; cryptographic signatures (a future
     * requirement) will protect against tampering.
     */
    private static function stageVerify(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_VERIFY, 'No active update lock.');
        }

        $version      = (string) $lock['version'];
        $archivePath  = self::archivePath($version);
        $expectedHash = $lock['sha256'];
        $details      = [];

        if (!file_exists($archivePath)) {
            return self::fail(self::STAGE_VERIFY, 'Archive not found; please re-run the Download stage.');
        }

        // SHA-256 checksum.
        if ($expectedHash !== null) {
            $actualHash = hash_file('sha256', $archivePath);
            if ($actualHash === false) {
                return self::fail(self::STAGE_VERIFY, 'Could not compute SHA-256 of the downloaded archive.');
            }
            if (!hash_equals(strtolower($expectedHash), strtolower($actualHash))) {
                self::logUpdate('error', "SHA-256 mismatch — expected {$expectedHash}, got {$actualHash}");
                return self::fail(
                    self::STAGE_VERIFY,
                    'Archive integrity check failed: SHA-256 mismatch. '
                    . 'The download may be corrupt or the archive may have been tampered with. '
                    . 'Delete the cached archive and try again.'
                );
            }
            $details[] = '✓ SHA-256 verified (' . substr($actualHash, 0, 16) . '…)';
            self::logUpdate('info', "SHA-256 verified for v{$version}");
        } else {
            $details[] = '⚠ No expected checksum available — skipping SHA-256 verification';
            self::logUpdate('warning', "No SHA-256 available for v{$version}; integrity check skipped");
        }

        // ZIP structure sanity check.
        if (!class_exists('ZipArchive')) {
            return self::fail(self::STAGE_VERIFY, 'PHP ZipArchive extension is not available.');
        }

        $zip = new \ZipArchive();
        $res = $zip->open($archivePath, \ZipArchive::RDONLY);
        if ($res !== true) {
            return self::fail(
                self::STAGE_VERIFY,
                'The downloaded file is not a valid ZIP archive (ZipArchive error code: ' . $res . ').'
            );
        }

        $numFiles = $zip->count();
        $names    = [];
        for ($i = 0; $i < $numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false) $names[] = $name;
        }
        $versionEntry   = self::findZipVersionEntry($names);
        $versionContent = $versionEntry !== null ? $zip->getFromName($versionEntry) : false;
        $zip->close();

        if ($numFiles === 0) {
            return self::fail(self::STAGE_VERIFY, 'The archive is empty.');
        }

        $details[] = '✓ ZIP structure valid (' . $numFiles . ' entries)';

        // A package without a readable version.php is refused by the validate stage.
        $minPhp   = $versionContent !== false ? self::packageMinimumPhp($versionContent) : null;
        $phpError = self::phpMinimumError($minPhp);
        if ($phpError !== null) {
            self::logUpdate('error', "v{$version} requires PHP {$minPhp}; server runs " . PHP_VERSION . ' — update refused');
            // Nothing has changed yet, so don't leave a session that has to be aborted by hand.
            self::releaseLock();
            return self::fail(self::STAGE_VERIFY, $phpError, $details);
        }
        if ($minPhp !== null) {
            $details[] = '✓ PHP ' . PHP_VERSION . ' meets the package minimum (' . $minPhp . ')';
        }

        return self::ok(self::STAGE_VERIFY, 'Archive integrity verified.', self::STAGE_BACKUP, $details);
    }

    /**
     * Stage 4 — Create the automatic "update backup" (database + config.php).
     *
     * A SQL dump of all prefixed tables is created via PDO, along with a copy
     * of config.php.  Both artefacts are stored in the backup directory and
     * used by rollback() if a later stage fails.
     *
     * This is intentionally lightweight (config + database only, no application
     * files) so it can run on every update without adding noticeable time or
     * disk usage. It is distinct from BackupService's on-demand "full backup",
     * which additionally snapshots the codebase itself.
     */
    private static function stageBackup(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_BACKUP, 'No active update lock.');
        }

        $backupDir = self::backupDir();

        if (!is_dir($backupDir) && !mkdir($backupDir, 0750, true)) {
            return self::fail(self::STAGE_BACKUP, 'Could not create backup directory.');
        }

        // A file backup left by an earlier update must never be mistaken for this one's.
        self::removeDirectory(self::filesBackupDir());
        if (file_exists(self::filesIndexPath())) {
            unlink(self::filesIndexPath());
        }

        $details = [];
        $errors  = [];

        // Config file backup.
        $configSrc  = LUMORA_ROOT . 'config.php';
        $configDest = $backupDir . 'config.php';
        if (file_exists($configSrc)) {
            if (copy($configSrc, $configDest)) {
                $details[] = '✓ config.php backed up';
                self::logUpdate('info', 'Backed up config.php');
            } else {
                $errors[] = 'Could not back up config.php — check permissions on the backup directory.';
            }
        } else {
            $details[] = '⚠ config.php not found; skipped';
        }

        // Database backup.
        $dbSql    = $backupDir . 'database.sql';
        $dbResult = self::dumpDatabase($dbSql);
        if ($dbResult['success']) {
            $verify = self::verifyDatabaseDump($dbSql, $dbResult['tables']);
            if (!$verify['success']) {
                $dbResult = ['success' => false, 'tables' => 0, 'bytes' => 0, 'error' => $verify['error']];
            }
        }
        if ($dbResult['success']) {
            $details[] = '✓ Database backed up ('
                . $dbResult['tables'] . ' tables, '
                . lumora_format_bytes($dbResult['bytes']) . ')';
            self::logUpdate('info', "Database backup: {$dbResult['tables']} tables → {$dbSql}");
        } else {
            $errors[] = 'Database backup failed: ' . $dbResult['error'];
            self::logUpdate('error', 'Database backup failed: ' . $dbResult['error']);
        }

        if (!empty($errors)) {
            return self::fail(
                self::STAGE_BACKUP,
                'Backup could not be completed. The update will not proceed without a valid backup.',
                $errors
            );
        }

        self::updateLock(['backup_dir' => $backupDir, 'previous_version' => LUMORA_VERSION]);

        return self::ok(self::STAGE_BACKUP, 'Update backup created.', self::STAGE_MAINTENANCE, $details);
    }

    /**
     * Stage 5 — Enable maintenance mode.
     *
     * Sets the gallery_offline config key and writes a maintenance flag file.
     * The flag file is only used internally, to tell rollback/cleanup whether
     * a disable attempt is needed — the actual visitor-facing gate is the
     * gallery_offline config value alone (see ThemeRenderer::renderPage()),
     * so a config write that silently fails here leaves the flag file and
     * the real state out of sync. See disableMaintenanceMode()'s docblock
     * for the equivalent failure mode on the disable side (LG-065).
     */
    private static function stageMaintenance(): array
    {
        $flagFile = self::maintenanceFlagFile();

        if (!file_exists($flagFile)) {
            file_put_contents($flagFile, (string) time());
        }

        self::updateLock(['maintenance' => true]);
        self::logUpdate('info', 'Maintenance mode enabled');

        try {
            LumoraConfig::set('gallery_offline', '1');
        } catch (\Throwable) {
            // Non-fatal: flag file is the primary indicator.
        }

        return self::ok(
            self::STAGE_MAINTENANCE,
            'Maintenance mode enabled. The gallery is offline to visitors.',
            self::STAGE_EXTRACT
        );
    }

    /**
     * Stage 6 — Extract the release archive to the working directory.
     *
     * All archive entry names are validated against path-traversal patterns
     * before extraction begins.  Any unsafe entry aborts the operation.
     */
    private static function stageExtract(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_EXTRACT, 'No active update lock.');
        }

        $version     = (string) $lock['version'];
        $archivePath = self::archivePath($version);
        $extractDir  = self::extractDir();

        if (!file_exists($archivePath)) {
            return self::fail(self::STAGE_EXTRACT, 'Archive not found. Please re-run from the Download stage.');
        }

        // Clean any existing extract directory for a fresh start.
        if (is_dir($extractDir)) {
            self::removeDirectory($extractDir);
        }

        if (!mkdir($extractDir, 0755, true)) {
            return self::fail(self::STAGE_EXTRACT, 'Could not create extraction directory.');
        }

        if (!class_exists('ZipArchive')) {
            return self::fail(self::STAGE_EXTRACT, 'PHP ZipArchive extension is not available.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($archivePath) !== true) {
            return self::fail(self::STAGE_EXTRACT, 'Could not open archive for extraction.');
        }

        // Security: pre-extraction pass — reject unsafe entry names.
        // Checks for path-traversal sequences, absolute paths, Windows-style
        // backslashes, and null bytes before a single byte is written to disk.
        $numEntries = $zip->count();
        for ($i = 0; $i < $numEntries; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) continue;
            if (lumora_is_unsafe_zip_entry_name($name)) {
                $zip->close();
                return self::fail(
                    self::STAGE_EXTRACT,
                    'Archive contains an unsafe path entry: ' . $name . '. Aborting for security.'
                );
            }
        }

        $ok = $zip->extractTo($extractDir);
        $zip->close();

        if (!$ok) {
            return self::fail(self::STAGE_EXTRACT, 'Archive extraction failed.');
        }

        // Security: post-extraction pass — verify every extracted path resolves
        // within the intended extraction directory via realpath().  This guards
        // against edge cases (OS-specific normalisation, symlinks) that the
        // string-based pre-check alone cannot catch.
        $canonExtractDir = rtrim((string) (realpath($extractDir) ?: $extractDir), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR;

        $postIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($extractDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($postIterator as $extractedItem) {
            $resolvedPath = realpath($extractedItem->getPathname());
            if (
                $resolvedPath !== false &&
                !str_starts_with($resolvedPath . DIRECTORY_SEPARATOR, $canonExtractDir)
            ) {
                // A path escaped the extraction directory — clean up and abort.
                self::removeDirectory($extractDir);
                self::logUpdate('error', 'Post-extraction realpath check: path escaped extraction directory — aborted');
                return self::fail(
                    self::STAGE_EXTRACT,
                    'Archive extraction produced a path outside the extraction directory. '
                    . 'The archive may have been tampered with. Aborting for security.'
                );
            }
        }

        self::logUpdate('info', "Extracted {$numEntries} entries to {$extractDir}");

        return self::ok(
            self::STAGE_EXTRACT,
            "Archive extracted ({$numEntries} entries).",
            self::STAGE_VALIDATE
        );
    }

    /**
     * Stage 7 — Validate the extracted files.
     *
     * Locates the Lumora application root inside the extracted archive
     * (the directory that directly contains version.php) and confirms that
     * key structural files are present.  The resolved app root path is stored
     * in the lock file for the replace stage.
     */
    private static function stageValidate(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_VALIDATE, 'No active update lock.');
        }

        $version    = (string) $lock['version'];
        $extractDir = self::extractDir();

        $appRoot = self::findAppRoot($extractDir);
        if ($appRoot === null) {
            return self::fail(
                self::STAGE_VALIDATE,
                'Could not locate version.php inside the extracted archive. '
                . 'The archive may be corrupt or have an unexpected directory structure.'
            );
        }

        $details = ['App root in archive: …' . str_replace($extractDir, '', $appRoot)];

        // Verify the declared version matches what we expect.
        $versionFile    = $appRoot . 'version.php';
        $versionContent = file_get_contents($versionFile);
        if ($versionContent === false) {
            return self::fail(self::STAGE_VALIDATE, 'Could not read version.php from the extracted archive.');
        }

        $dbError = self::databaseMinimumError($versionContent);
        if ($dbError !== null) {
            return self::fail(self::STAGE_VALIDATE, $dbError);
        }

        $vStr = "'{$version}'";
        if (!str_contains($versionContent, $vStr) && !str_contains($versionContent, '"' . $version . '"')) {
            $details[] = '⚠ version.php does not contain the expected version string ' . $version;
            self::logUpdate('warning', "version.php does not contain expected version {$version}");
        } else {
            $details[] = '✓ version.php contains v' . $version;
        }

        // Required structural entries.
        $required = ['include/bootstrap.php', 'include/services', 'admin'];
        $missing  = [];
        foreach ($required as $rel) {
            if (!file_exists($appRoot . $rel)) {
                $missing[] = $rel;
            }
        }

        if (!empty($missing)) {
            return self::fail(
                self::STAGE_VALIDATE,
                'Required paths are missing from the extracted archive: ' . implode(', ', $missing)
            );
        }

        $details[] = '✓ Required files and directories present';

        // Persist the resolved path for the replace stage.
        self::updateLock(['extracted_app_root' => $appRoot]);

        return self::ok(self::STAGE_VALIDATE, 'Extracted files validated.', self::STAGE_REPLACE, $details);
    }

    /**
     * With themes/ preserved, still deliver the bundled theme's folder when the
     * destination lacks it (e.g. the default → lumora-classic rename). An existing
     * copy is never overwritten, and other theme folders are never touched.
     *
     * @param array{copied: int, skipped: int, errors: list<string>} $stats
     */
    public static function deliverBundledTheme(string $srcRoot, string $destRoot, array &$stats): void
    {
        $sep        = DIRECTORY_SEPARATOR;
        $bundledSrc = rtrim($srcRoot, $sep) . $sep . 'themes' . $sep . ThemeService::BUNDLED_THEME . $sep;
        $bundledDst = rtrim($destRoot, $sep) . $sep . 'themes' . $sep . ThemeService::BUNDLED_THEME . $sep;

        if (!is_dir($bundledSrc) || is_file($bundledDst . 'template.html')) {
            return;
        }

        try {
            self::copyDirectory($bundledSrc, $bundledDst, [], $stats, false);
        } catch (\Throwable $e) {
            $stats['errors'][] = 'Bundled theme copy failed: ' . $e->getMessage();
        }
    }

    /**
     * Stage 8 — Replace application files.
     *
     * Copies files from the extracted archive root to LUMORA_ROOT, skipping
     * the following preserved paths:
     *
     *   Always preserved:
     *     config.php   — environment-specific credentials
     *     albums/      — user-uploaded image files
     *     cache/       — runtime cache + update working directory
     *
     *   Preserved by default (configurable):
     *     themes/      — set update_preserve_themes = 0 to overwrite
     *     plugins/     — set update_preserve_plugins = 0 to overwrite
     *
     * After copying, removeObsoleteFiles() removes any file a previous
     * version installed that this release no longer ships — see that
     * method's docblock. This is the only point in the pipeline that
     * deletes application files; it never touches anything under
     * ALWAYS_PROTECTED (config.php, albums/, cache/) regardless of what
     * an old manifest says.
     */
    private static function stageReplace(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return self::fail(self::STAGE_REPLACE, 'No active update lock.');
        }

        $srcRoot = $lock['extracted_app_root'] ?? null;

        if ($srcRoot === null || !is_dir($srcRoot)) {
            return self::fail(
                self::STAGE_REPLACE,
                'Extracted app root not set or missing. Please re-run the Validate stage.'
            );
        }

        // Paths (relative to LUMORA_ROOT) that must never be overwritten.
        $preserve = ['config.php', 'albums', 'cache'];

        // Per-update options from the lock file override the persistent config flag when the
        // administrator explicitly requested replacement via the UI checkboxes.  Config values
        // remain the fallback, keeping behaviour unchanged for API/automated updates.
        $replacingPlugins = (bool) ($lock['replace_plugins'] ?? false);
        $replacingThemes  = (bool) ($lock['replace_themes']  ?? false);

        $preserveThemes  = $replacingThemes  ? false : ((string) LumoraConfig::get('update_preserve_themes',  '1')) !== '0';
        $preservePlugins = $replacingPlugins ? false : ((string) LumoraConfig::get('update_preserve_plugins', '1')) !== '0';

        if ($preserveThemes)  $preserve[] = 'themes';
        if ($preservePlugins) $preserve[] = 'plugins';

        $stats = ['copied' => 0, 'skipped' => 0, 'errors' => []];

        // Keep the original backup if Replace is re-run after a partial failure.
        if (!file_exists(self::filesIndexPath())) {
            $incoming = self::listFilesRecursive($srcRoot, $preserve);
            if ($preserveThemes) {
                $bundled = 'themes' . DIRECTORY_SEPARATOR . ThemeService::BUNDLED_THEME;
                foreach (self::listFilesRecursive(rtrim($srcRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $bundled, []) as $rel) {
                    $incoming[] = $bundled . DIRECTORY_SEPARATOR . $rel;
                }
            }
            $obsolete = array_diff(self::readFileManifest(), $incoming);

            $backup = self::backupReplacedFiles($incoming, $obsolete, LUMORA_ROOT, self::backupDir(), $preserve);
            if (!empty($backup['errors'])) {
                self::logUpdate('error', 'File backup failed: ' . implode('; ', $backup['errors']));
                return self::fail(
                    self::STAGE_REPLACE,
                    'Could not back up the current files. Nothing was changed.',
                    $backup['errors']
                );
            }
            if (file_exists(self::fileManifestPath())) {
                copy(self::fileManifestPath(), self::backupDir() . 'file-manifest.json');
            }
            self::logUpdate('info', "Replace: {$backup['backed_up']} file(s) backed up, " . count($backup['added']) . ' new');
        }

        // The release ships its own root .htaccess; keep the cache blocks the admin installed in the old one.
        // After a partial failure the live file may already be replaced, so fall back to the backed-up copy.
        $cacheBlocks = CacheHeaderService::captureManagedBlocks();
        if ($cacheBlocks === []) {
            $cacheBlocks = CacheHeaderService::captureManagedBlocks(self::backupDir() . 'files' . DIRECTORY_SEPARATOR . '.htaccess');
        }

        try {
            self::copyDirectory($srcRoot, LUMORA_ROOT, $preserve, $stats);
        } catch (\Throwable $e) {
            $stats['errors'][] = 'Copy operation failed: ' . $e->getMessage();
        }

        if ($cacheBlocks !== []) {
            $restored = CacheHeaderService::restoreManagedBlocks($cacheBlocks);
            if (!$restored['success']) {
                self::logUpdate('warning', 'Could not restore the cache rules in .htaccess: ' . $restored['error']);
            }
        }

        if ($preserveThemes) {
            self::deliverBundledTheme($srcRoot, LUMORA_ROOT, $stats);
        }

        if (!empty($stats['errors'])) {
            self::logUpdate('error', 'Replace stage errors: ' . implode('; ', $stats['errors']));
            return self::fail(
                self::STAGE_REPLACE,
                'File replacement failed.',
                $stats['errors']
            );
        }

        self::logUpdate('info', "Replace: {$stats['copied']} files updated, {$stats['skipped']} preserved");

        // Remove files a previous version installed but this release no
        // longer ships — the only way a file can go stale under this
        // stage's copy-over-without-deleting model. Never fails the stage:
        // the core file replacement above already succeeded, so a cleanup
        // error here is logged as a warning, not treated as an update
        // failure.
        $cleanup = self::removeObsoleteFiles($srcRoot, LUMORA_ROOT, self::readFileManifest(), $preserve, ['themes' . DIRECTORY_SEPARATOR . ThemeService::LEGACY_BUNDLED_THEME . DIRECTORY_SEPARATOR]);
        self::writeFileManifest($cleanup['current']);
        if (!empty($cleanup['errors'])) {
            self::logUpdate('warning', 'Obsolete file cleanup had errors: ' . implode('; ', $cleanup['errors']));
        }
        if ($cleanup['removed'] > 0) {
            self::logUpdate('info', "Replace: {$cleanup['removed']} obsolete file(s) removed");
        }

        $details = [
            '✓ Existing files backed up for rollback',
            '✓ ' . $stats['copied'] . ' files updated',
            '✓ ' . $stats['skipped'] . ' preserved paths left untouched',
            $preserveThemes  ? '✓ themes/ preserved'
                             : ($replacingThemes  ? '✓ themes/ replaced (requested for this update)'
                                                  : '⚠ themes/ overwritten (update_preserve_themes=0)'),
            $preservePlugins ? '✓ plugins/ preserved'
                             : ($replacingPlugins ? '✓ plugins/ replaced (requested for this update)'
                                                  : '⚠ plugins/ overwritten (update_preserve_plugins=0)'),
        ];

        if ($cleanup['removed'] > 0) {
            $details[] = '✓ ' . $cleanup['removed'] . ' obsolete file(s) from a previous version removed';
        }

        if (!empty($cleanup['errors'])) {
            $details[] = '⚠ Some obsolete files could not be removed — see the update log';
        }

        return self::ok(self::STAGE_REPLACE, 'Application files updated.', self::STAGE_MIGRATE, $details);
    }

    /**
     * Stage 9 — Run pending database migrations.
     *
     * Delegates entirely to SchemaService::runPendingMigrations(), which runs
     * each migration in ascending numeric order and stops on the first failure.
     */
    private static function stageMigrate(): array
    {
        $result  = SchemaService::runPendingMigrations();
        $applied = count($result['applied']);
        $errors  = $result['errors'];

        if (!empty($errors)) {
            self::logUpdate('error', 'Migration failed: ' . implode('; ', $errors));
            // Keep migrations applied by earlier attempts so a retry doesn't hide them.
            $earlier = (array) (self::getLockInfo()['migration_failure']['applied'] ?? []);
            self::updateLock(['migration_failure' => [
                'failed'  => explode(':', $errors[0], 2)[0],
                'applied' => array_values(array_unique(array_merge($earlier, $result['applied']))),
            ]]);

            $details = array_merge(
                array_map(fn(string $m): string => '✓ Applied: ' . $m, $result['applied']),
                $errors,
                ['The gallery stays in maintenance mode. Retry the migration once the cause is fixed, or roll back to restore the previous version.']
            );
            return self::fail(self::STAGE_MIGRATE, 'Database migration failed.', $details);
        }

        self::updateLock(['migration_failure' => null]);

        $details = $applied === 0
            ? ['No pending migrations — database schema is already up to date.']
            : array_map(fn(string $m): string => '✓ Applied: ' . $m, $result['applied']);

        self::logUpdate('info', "Migrations: {$applied} applied successfully");

        $message = $applied === 0
            ? 'Database schema is up to date.'
            : "{$applied} migration(s) applied.";

        return self::ok(self::STAGE_MIGRATE, $message, self::STAGE_CLEANUP, $details);
    }

    /**
     * Disable maintenance mode and verify the write actually persisted.
     *
     * LumoraConfig::set() previously had its exceptions swallowed here with
     * no verification — every caller (stageCleanup(), forceAbort()) then
     * unconditionally reported "Maintenance mode disabled" regardless of
     * whether the database write actually succeeded, so a transient DB
     * failure could leave gallery_offline stuck at '1' — the gallery
     * offline to every visitor — with no error anywhere and every log line
     * claiming success (LG-065). This re-reads the persisted value straight
     * from the database (not the in-memory cache LumoraConfig::set() also
     * updates, which would reflect the attempt regardless of whether it
     * landed) before reporting success.
     *
     * @return bool True once gallery_offline is confirmed '0' in the database.
     */
    private static function disableMaintenanceMode(): bool
    {
        $flagFile = self::maintenanceFlagFile();
        if (file_exists($flagFile)) {
            unlink($flagFile);
        }

        try {
            LumoraConfig::set('gallery_offline', '0');
            $persisted = LumoraDB::fetchValue(
                "SELECT value FROM `{PREFIX}config` WHERE name = 'gallery_offline'"
            );
        } catch (\Throwable $e) {
            self::logUpdate('error', 'Failed to disable maintenance mode: ' . $e->getMessage());
            return false;
        }

        if ($persisted !== '0') {
            self::logUpdate(
                'error',
                "Maintenance mode disable did not persist — gallery_offline is still "
                . var_export($persisted, true) . ' in the database.'
            );
            return false;
        }

        return true;
    }

    /**
     * True when the gallery is offline for maintenance but no update session
     * is running to eventually turn it back off — an update whose disable
     * step failed (see disableMaintenanceMode()) leaves exactly this state.
     * Admin → Updates uses this to offer a manual recovery button.
     */
    public static function isMaintenanceStuck(): bool
    {
        return !self::isUpdateRunning() && ((string) LumoraConfig::get('gallery_offline', '0')) === '1';
    }

    /** True when the updater (not an admin switch) turned maintenance mode on. */
    public static function maintenanceStartedByUpdater(): bool
    {
        return file_exists(self::maintenanceFlagFile());
    }

    /**
     * Administrator-triggered manual recovery for the stuck state
     * isMaintenanceStuck() detects — used by the "Disable Maintenance Mode
     * Now" button on Admin → Updates.
     *
     * @return array{success: bool, message: string}
     */
    public static function disableMaintenanceModeManually(): array
    {
        $ok = self::disableMaintenanceMode();
        self::logUpdate(
            $ok ? 'info' : 'error',
            $ok ? 'Maintenance mode manually disabled by administrator'
                : 'Manual maintenance-mode disable failed — see the error logged above'
        );

        return [
            'success' => $ok,
            'message' => $ok
                ? 'Maintenance mode disabled. The gallery is back online.'
                : 'Could not disable maintenance mode. Check the update log and database connectivity.',
        ];
    }

    /**
     * Delete the update backup (database dump, config.php and replaced files).
     *
     * @return bool True when the backup directory is gone afterwards.
     */
    public static function removeUpdateBackup(): bool
    {
        self::removeDirectory(self::backupDir());
        return !is_dir(self::backupDir());
    }

    /**
     * Delete every downloaded/uploaded release package (lumora-v*.zip) from the
     * updates directory, including leftovers from earlier updates.
     *
     * @return int Number of packages removed.
     */
    public static function removeDownloadedArchives(): int
    {
        $dir = self::updatesDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($dir . 'lumora-v*.zip') ?: [] as $zip) {
            if (is_file($zip) && unlink($zip)) {
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Stage 10 — Cleanup: clear caches, disable maintenance mode, release lock.
     *
     * Called with $success = false during rollback to indicate that the update
     * did not complete successfully.
     */
    private static function stageCleanup(bool $success): array
    {
        $details = [];
        $lock    = self::getLockInfo();
        $version = $lock['version'] ?? 'unknown';

        // OPcache clear — important after file replacement so PHP loads the new code.
        if (function_exists('opcache_reset')) {
            opcache_reset();
            $details[] = '✓ OPcache cleared';
        }

        // Clear Lumora cache files (not subdirectories like .updates/).
        $cacheRoot = LUMORA_ROOT . 'cache' . DIRECTORY_SEPARATOR;
        $cleared   = 0;
        if (is_dir($cacheRoot)) {
            foreach (new \DirectoryIterator($cacheRoot) as $f) {
                if (!$f->isFile() || str_starts_with($f->getFilename(), '.')) continue;
                unlink($f->getPathname());
                $cleared++;
            }
        }
        if ($cleared > 0) {
            $details[] = "✓ Cleared {$cleared} cache file(s)";
        }

        // Disable maintenance mode — verified, not just attempted (LG-065).
        if (self::disableMaintenanceMode()) {
            $details[] = '✓ Maintenance mode disabled';
        } else {
            $details[] = '⚠ Maintenance mode could not be confirmed disabled — the gallery may still be offline to visitors. Check the update log, then use "Disable Maintenance Mode Now" on this page.';
        }

        // Log completion.
        if ($success) {
            self::logUpdate('info', "Update to v{$version} completed successfully");
            self::recordUpdateHistory($version, true, 'Updated to v' . $version . ' successfully.');
        } else {
            self::logUpdate('info', "Cleanup after failed update to v{$version}");
        }

        // Remove the extracted release copy — its contents were already
        // copied into LUMORA_ROOT by stageReplace(), so leaving it behind
        // just wastes disk space (a full copy of the release) until the
        // next update overwrites it. Only on success: a failed update may
        // still need the extracted files for troubleshooting.
        if ($success) {
            $extractDir = self::extractDir();
            if (is_dir($extractDir)) {
                self::removeDirectory($extractDir);
                if (!is_dir($extractDir)) {
                    $details[] = '✓ Extract folder cleaned up';
                    self::logUpdate('info', 'Extract folder removed after successful update');
                } else {
                    self::logUpdate('warning', 'Extract folder could not be fully removed after update');
                }
            }
        }

        // Downloaded or uploaded release packages are never needed again once an
        // update succeeds; a failed one keeps its package for Retry and Rollback.
        if ($success) {
            $removed = self::removeDownloadedArchives();
            if ($removed > 0) {
                $details[] = "✓ Removed {$removed} downloaded update package(s)";
                self::logUpdate('info', "Removed {$removed} downloaded update package(s) after successful update");
            }
        }

        // Rollback needs the update lock, which a successful update releases, so
        // the backup (a full database dump and config.php) has no further use.
        if ($success && is_dir(self::backupDir())) {
            if (self::removeUpdateBackup()) {
                $details[] = '✓ Update backup removed';
                self::logUpdate('info', 'Update backup removed after successful update');
            } else {
                $details[] = '⚠ Update backup could not be fully removed — delete cache/.updates/backup/ via FTP';
                self::logUpdate('warning', 'Update backup could not be fully removed after successful update');
            }
        }

        // Auto-remove the install/ directory on a successful upgrade.
        // The installer already attempts this after a fresh install; doing it here
        // also catches cases where that step was skipped, or a reinstall left the
        // directory behind.
        if ($success) {
            $installDir = LUMORA_ROOT . 'install';
            if (is_dir($installDir)) {
                if (!is_writable($installDir)) {
                    $details[] = '⚠ install/ is not writable by the web server — delete it manually via FTP';
                    self::logUpdate('warning', 'install/ directory is not writable; automatic removal skipped (check permissions)');
                } else {
                    try {
                        self::removeDirectory($installDir);
                        if (!is_dir($installDir)) {
                            $details[] = '✓ install/ directory removed';
                            self::logUpdate('info', 'install/ directory removed automatically after upgrade');
                        } else {
                            $details[] = '⚠ install/ could not be fully removed (files may be locked or permissions are insufficient) — delete it manually via FTP';
                            self::logUpdate('warning', 'install/ directory still present after removal attempt — check file permissions');
                        }
                    } catch (\Throwable $e) {
                        $details[] = '⚠ install/ removal failed: ' . $e->getMessage() . ' — delete it manually via FTP';
                        self::logUpdate('warning', 'install/ directory removal failed: ' . $e->getMessage());
                    }
                }
            }

            // Auto-remove a reappeared reset-password.php on a successful
            // upgrade, the same way install/ is handled just above — release
            // files get copied back over the live install on every update, so
            // an admin who deleted this emergency-reset script would
            // otherwise see it silently return.
            $resetScript = LUMORA_ROOT . 'reset-password.php';
            if (is_file($resetScript)) {
                if (!is_writable($resetScript)) {
                    $details[] = '⚠ reset-password.php is not writable by the web server — delete it manually via FTP';
                    self::logUpdate('warning', 'reset-password.php is not writable; automatic removal skipped (check permissions)');
                } else {
                    try {
                        unlink($resetScript);
                        $details[] = '✓ reset-password.php removed';
                        self::logUpdate('info', 'reset-password.php removed automatically after upgrade');
                    } catch (\Throwable $e) {
                        $details[] = '⚠ reset-password.php removal failed: ' . $e->getMessage() . ' — delete it manually via FTP';
                        self::logUpdate('warning', 'reset-password.php removal failed: ' . $e->getMessage());
                    }
                }
            }
        }

        // Release the update lock.
        self::releaseLock();
        $details[] = '✓ Update lock released';

        $message = $success
            ? 'Update complete! Lumora has been updated to v' . $version . '.'
            : 'Rollback complete. The previous version has been restored.';

        return self::ok(self::STAGE_CLEANUP, $message, null, $details);
    }

    // ── Rollback ──────────────────────────────────────────────────────────────

    /**
     * Attempt to roll back a failed update.
     *
     * Restores config.php and the database from the Stage 4 backup and the
     * application files saved by Stage 8, then calls stageCleanup(false) to
     * disable maintenance mode and release the lock. When any restore step
     * fails, maintenance mode and the lock are left in place.
     *
     * @return array{success: bool, message: string, details: list<string>}
     */
    public static function rollback(): array
    {
        $lock = self::getLockInfo();
        if ($lock === null) {
            return ['success' => false, 'message' => 'No active update lock found.', 'details' => []];
        }

        $backupDir = self::backupDir();
        $details   = [];
        $errors    = [];

        self::logUpdate('info', 'Rollback initiated for v' . ($lock['version'] ?? 'unknown'));

        // Restore config.php.
        $configBackup = $backupDir . 'config.php';
        if (file_exists($configBackup)) {
            if (copy($configBackup, LUMORA_ROOT . 'config.php')) {
                $details[] = '✓ config.php restored';
                self::logUpdate('info', 'config.php restored from backup');
            } else {
                $errors[] = 'Could not restore config.php from backup.';
                self::logUpdate('error', 'config.php restore failed');
            }
        } else {
            $details[] = '⚠ No config.php backup found; skipped';
        }

        // Restore database.
        $dbBackup = $backupDir . 'database.sql';
        if (file_exists($dbBackup)) {
            $r = self::restoreDatabase($dbBackup);
            if ($r['success']) {
                $details[] = '✓ Database restored (' . $r['statements'] . ' statements)';
                self::logUpdate('info', "Database restored: {$r['statements']} statements");
            } else {
                $errors[] = 'Database restore failed: ' . $r['error'];
                self::logUpdate('error', 'Database restore failed: ' . $r['error']);
            }
        } else {
            $errors[] = 'No database backup found — manual database restore may be required.';
            self::logUpdate('error', 'No database backup found for rollback');
        }

        // Restore application files saved before Replace.
        $hadFileBackup = file_exists(self::filesIndexPath());
        if ($hadFileBackup) {
            $r = self::restoreReplacedFiles(LUMORA_ROOT, self::backupDir());
            if (empty($r['errors'])) {
                $details[] = '✓ Application files restored (' . $r['restored'] . ' restored, ' . $r['removed'] . ' new file(s) removed)';
                self::logUpdate('info', "Files restored: {$r['restored']} restored, {$r['removed']} removed");
            } else {
                foreach ($r['errors'] as $e) {
                    $errors[] = $e;
                }
                self::logUpdate('error', 'File restore failed: ' . implode('; ', $r['errors']));
            }

            $manifestBackup = $backupDir . 'file-manifest.json';
            if (file_exists($manifestBackup)) {
                copy($manifestBackup, self::fileManifestPath());
            }
        } else {
            $details[] = '✓ No application files had been replaced';
        }

        // Confirm the restored code is the version the update started from.
        $previous = (string) ($lock['previous_version'] ?? '');
        if ($hadFileBackup && $previous !== '' && empty($errors)) {
            $restored = self::readInstalledVersion(LUMORA_ROOT . 'version.php');
            if ($restored !== $previous) {
                $errors[] = 'Restored version.php reports v' . ($restored ?? 'unknown') . ', expected v' . $previous . '.';
            } else {
                $details[] = '✓ Version confirmed as v' . $previous;
            }
        }

        $version = (string) ($lock['version'] ?? 'unknown');
        $failure = is_array($lock['migration_failure'] ?? null) ? $lock['migration_failure'] : null;
        $reason  = $failure !== null
            ? ' Migration ' . (string) ($failure['failed'] ?? 'unknown') . ' failed after '
                . count((array) ($failure['applied'] ?? [])) . ' applied.'
            : '';

        if (!empty($errors)) {
            self::logUpdate('error', 'Rollback encountered errors: ' . implode('; ', $errors));
            self::recordUpdateHistory($version, false, 'Update to v' . $version . ' failed; rollback incomplete.' . $reason);

            return [
                'success' => false,
                'message' => 'Rollback could not be completed. The gallery remains in maintenance mode. '
                    . 'Restore from the backup in cache/.updates/backup/ or a Full Backup, then use Abort to reopen the gallery.',
                'details' => array_merge($details, array_map(fn(string $e): string => '✗ ' . $e, $errors)),
            ];
        }

        self::recordUpdateHistory($version, false, 'Update to v' . $version . ' failed; rolled back.' . $reason);

        // Disable maintenance mode and release the lock.
        self::stageCleanup(false);

        return [
            'success' => true,
            'message' => 'Rollback completed. The previous version has been restored.',
            'details' => $details,
        ];
    }

    /**
     * Force-reset a stuck update session.
     *
     * Disables maintenance mode and deletes the lock file without any
     * restoration.  Use when an update session is stuck and no actual file
     * replacement has occurred.
     */
    public static function forceAbort(): void
    {
        if (!self::disableMaintenanceMode()) {
            self::logUpdate('error', 'Force-abort could not confirm maintenance mode was disabled — check Admin → Updates.');
        }

        self::logUpdate('warning', 'Update session force-aborted by administrator');
        self::releaseLock();
    }

    // ── Standalone download & verify ──────────────────────────────────────────

    /** Config key — JSON info about the most recent standalone download+verify. */
    private const LAST_DOWNLOAD_KEY = 'update_last_download';

    /**
     * Download and verify a release archive independently of the full
     * multi-stage update workflow — used by the "Re-download release" action
     * on the Updates admin page so an administrator can confirm a release is
     * downloadable and intact before committing to a full install.
     *
     * Reuses the same archive path the full updater's Download/Verify stages
     * use, so a standalone download here is transparently picked up (and not
     * re-downloaded) if a full update is started afterward.
     *
     * @param string $version Target version string (e.g. '1.10.0').
     * @param bool   $force   Discard any existing cached archive and re-download.
     * @return array{success: bool, message: string, details: list<string>}
     */
    public static function downloadStandalone(string $version, bool $force = false): array
    {
        if ($version === '') {
            return ['success' => false, 'message' => 'No target version known.', 'details' => []];
        }

        if (self::isUpdateRunning()) {
            return [
                'success' => false,
                'message' => 'A full update is currently in progress; cannot download separately while it runs.',
                'details' => [],
            ];
        }

        set_time_limit(180);
        self::ensureUpdatesDir();

        $archivePath = self::archivePath($version);

        if ($force && file_exists($archivePath)) {
            @unlink($archivePath);
        }

        $provider = AbstractUpdateProvider::createFromConfig();
        $meta     = null;
        try {
            $meta = $provider->fetchMetadata();
        } catch (\Throwable) {
            // Non-fatal — fall back to the constructed archive URL below.
        }

        $dlUrl  = $meta['download_url'] ?? null;
        $sha256 = $meta['sha256']       ?? null;
        if ($dlUrl === null) {
            $dlUrl = $provider->buildArchiveUrl($version);
        }

        $details = [];

        if (!file_exists($archivePath) || filesize($archivePath) === 0) {
            self::logUpdate('info', "Standalone download of v{$version} from {$dlUrl}");

            $ctx = stream_context_create([
                'http' => [
                    'method'          => 'GET',
                    'timeout'         => 120,
                    'follow_location' => 1,
                    'max_redirects'   => 5,
                    'user_agent'      => 'Lumora Gallery/' . LUMORA_VERSION,
                    'ignore_errors'   => false,
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ],
            ]);

            set_error_handler(static fn(): bool => true);
            try {
                $data = file_get_contents($dlUrl, false, $ctx);
            } finally {
                restore_error_handler();
            }

            if ($data === false || strlen($data) === 0) {
                self::logUpdate('error', "Standalone download failed from {$dlUrl}");
                return [
                    'success' => false,
                    'message' => 'Download failed. Check server connectivity and try again.',
                    'details' => [],
                ];
            }

            if (file_put_contents($archivePath, $data) === false) {
                return [
                    'success' => false,
                    'message' => 'Could not write downloaded archive to disk. Check permissions.',
                    'details' => [],
                ];
            }

            $details[] = 'Downloaded ' . lumora_format_bytes(strlen($data)) . '.';
        } else {
            $details[] = 'Archive already present on disk; re-verifying.';
        }

        $size       = (int) filesize($archivePath);
        $actualHash = hash_file('sha256', $archivePath);

        if ($sha256 !== null && $actualHash !== false) {
            if (!hash_equals(strtolower($sha256), strtolower($actualHash))) {
                self::logUpdate('error', "Standalone verify: SHA-256 mismatch for v{$version}");
                return [
                    'success' => false,
                    'message' => 'Archive integrity check failed: SHA-256 mismatch. Delete the cached archive and try again.',
                    'details' => $details,
                ];
            }
            $details[] = 'SHA-256 verified.';
        }

        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            $res = $zip->open($archivePath, \ZipArchive::RDONLY);
            if ($res !== true) {
                return [
                    'success' => false,
                    'message' => 'The downloaded file is not a valid ZIP archive.',
                    'details' => $details,
                ];
            }
            $zip->close();
        }

        $info = [
            'version'       => $version,
            'size'          => $size,
            'sha256'        => $actualHash ?: null,
            'verified'      => $sha256 !== null,
            'downloaded_at' => time(),
        ];

        try {
            LumoraConfig::set(self::LAST_DOWNLOAD_KEY, json_encode($info, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // Non-fatal — the archive itself is still on disk and usable.
        }

        self::logUpdate('info', "Standalone download+verify completed for v{$version}");

        return [
            'success' => true,
            'message' => 'Downloaded and verified (' . lumora_format_bytes($size) . ').',
            'details' => $details,
        ];
    }

    /**
     * Return metadata about the most recent standalone download+verify
     * (see downloadStandalone()), or null if none has been performed yet.
     *
     * @return array{version: string, size: int, sha256: string|null, verified: bool, downloaded_at: int}|null
     */
    public static function getLastDownloadInfo(): ?array
    {
        $raw = (string) LumoraConfig::get(self::LAST_DOWNLOAD_KEY, '');
        if ($raw === '') return null;
        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    // ── System status checks ───────────────────────────────────────────────────

    /**
     * Run the hosting-environment requirement checks shown in the Updates
     * admin page's "System status" panel. Cheap and side-effect-free (aside
     * from ensuring the updates working directory exists so its writability
     * can be tested) — safe to call on every page load.
     *
     * @return list<array{name: string, status: 'pass'|'fail', detail: string}>
     */
    public static function getSystemStatusChecks(): array
    {
        $checks = [];

        // PHP version.
        $phpOk  = version_compare(PHP_VERSION, LUMORA_MIN_PHP, '>=');
        $checks[] = [
            'name'   => 'PHP version',
            'status' => $phpOk ? 'pass' : 'fail',
            'detail' => 'Running PHP ' . PHP_VERSION . ' (minimum ' . LUMORA_MIN_PHP . ').',
        ];

        // ZIP extension.
        $zipOk = class_exists('ZipArchive');
        $checks[] = [
            'name'   => 'ZIP extension',
            'status' => $zipOk ? 'pass' : 'fail',
            'detail' => $zipOk
                ? 'The PHP zip extension is loaded.'
                : 'The PHP zip extension is not loaded — required for backups and updates.',
        ];

        // cURL availability.
        $curlOk = extension_loaded('curl');
        $checks[] = [
            'name'   => 'cURL availability',
            'status' => $curlOk ? 'pass' : 'fail',
            'detail' => $curlOk
                ? 'The cURL extension is loaded.'
                : 'The cURL extension is not loaded; downloads fall back to PHP stream contexts.',
        ];

        // File permissions.
        $writable = is_writable(LUMORA_ROOT);
        $checks[] = [
            'name'   => 'File permissions',
            'status' => $writable ? 'pass' : 'fail',
            'detail' => $writable
                ? 'The installation directory is writable.'
                : 'The installation directory is not writable by the web server.',
        ];

        // Available disk space (require at least 80 MB, matching preflight).
        $free = @disk_free_space(LUMORA_ROOT);
        if ($free === false) {
            $checks[] = [
                'name'   => 'Available disk space',
                'status' => 'fail',
                'detail' => 'Could not determine available disk space.',
            ];
        } else {
            $checks[] = [
                'name'   => 'Available disk space',
                'status' => $free >= 83886080 ? 'pass' : 'fail',
                'detail' => lumora_format_bytes((int) $free) . ' free.',
            ];
        }

        // Temporary directory (cache/.updates/).
        self::ensureUpdatesDir();
        $tmpWritable = is_writable(self::updatesDir());
        $checks[] = [
            'name'   => 'Temporary directory',
            'status' => $tmpWritable ? 'pass' : 'fail',
            'detail' => $tmpWritable
                ? 'The update staging directory is writable.'
                : 'The update staging directory is not writable.',
        ];

        return $checks;
    }

    // ── Database backup / restore ─────────────────────────────────────────────

    /**
     * Dump all Lumora tables (those matching the configured DB prefix) to a SQL file.
     *
     * Uses PDO to generate DROP TABLE IF EXISTS + CREATE TABLE + INSERT statements.
     * Rows are streamed and written in chunks so memory and time stay flat however large a table is.
     *
     * @return array{success: bool, tables: int, bytes: int, error: string}
     */
    public static function dumpDatabase(string $outputPath): array
    {
        $fh = null;
        try {
            $prefix = LumoraDB::prefix();
            $pdo    = LumoraDB::pdo();

            $stmt   = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
            $tables = $stmt ? $stmt->fetchAll(\PDO::FETCH_COLUMN) : [];

            if (empty($tables)) {
                return [
                    'success' => false,
                    'tables'  => 0,
                    'bytes'   => 0,
                    'error'   => 'No tables found with prefix \'' . $prefix . '\'.',
                ];
            }

            $fh = fopen($outputPath, 'wb');
            if ($fh === false) {
                return ['success' => false, 'tables' => 0, 'bytes' => 0, 'error' => 'Could not write backup file.'];
            }

            $bytes = 0;
            $write = static function (string $line) use ($fh, &$bytes): void {
                if (fwrite($fh, $line . "\n") === false) {
                    throw new \RuntimeException('Could not write backup file.');
                }
                $bytes += strlen($line) + 1;
            };

            $write('-- Lumora Gallery database backup');
            $write('-- Generated: ' . date('Y-m-d H:i:s') . ' UTC');
            $write('-- Version: ' . LUMORA_VERSION);
            $write('-- Tables: ' . count($tables));
            $write('');
            $write('SET FOREIGN_KEY_CHECKS=0;');
            $write('');

            // Hosts cap statement time (MariaDB max_statement_time, MySQL max_execution_time); an
            // unbuffered full-table scan stays open while rows stream to disk, so lift the cap.
            foreach (['SET SESSION max_statement_time = 0', 'SET SESSION max_execution_time = 0'] as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (\PDOException) {
                    // Variable not supported by this server flavour.
                }
            }

            $chunkSize  = 500;
            // PDO::MYSQL_ATTR_* is deprecated from PHP 8.5; Pdo\Mysql exists from 8.4.
            $bufferAttr = class_exists(\Pdo\Mysql::class)
                ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
                : \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;

            foreach ($tables as $table) {
                // Table names come from SHOW TABLES (DB-controlled), escaped defensively.
                $safe_table = str_replace('`', '``', $table);

                // Backticks are doubled above, so the name cannot leave its quoted identifier.
                /** @psalm-suppress TaintedInput */
                $create = $pdo->query("SHOW CREATE TABLE `{$safe_table}`")->fetch(\PDO::FETCH_ASSOC);
                $write("DROP TABLE IF EXISTS `{$safe_table}`;");
                $write($create['Create Table'] . ';');
                $write('');

                // Unbuffered single scan: LIMIT/OFFSET paging rescans skipped rows on every
                // page, which times out on large tables. Nothing else may query until it is drained.
                $pdo->setAttribute($bufferAttr, false);
                try {
                    // Same backtick-escaped table name as above.
                    /** @psalm-suppress TaintedInput */
                    $result = $pdo->query("SELECT * FROM `{$safe_table}`");
                    $cols   = null;
                    $values = [];
                    while (($row = $result->fetch(\PDO::FETCH_ASSOC)) !== false) {
                        $cols ??= '`' . implode('`, `', array_keys($row)) . '`';
                        $escaped = array_map(
                            fn(mixed $v): string => $v === null ? 'NULL' : $pdo->quote((string) $v),
                            array_values($row)
                        );
                        $values[] = '(' . implode(', ', $escaped) . ')';

                        if (count($values) === $chunkSize) {
                            $write("INSERT INTO `{$safe_table}` ({$cols}) VALUES");
                            $write(implode(",\n", $values) . ';');
                            $values = [];
                        }
                    }
                    if ($values !== []) {
                        $write("INSERT INTO `{$safe_table}` ({$cols}) VALUES");
                        $write(implode(",\n", $values) . ';');
                    }
                } finally {
                    $result = null;
                    $pdo->setAttribute($bufferAttr, true);
                }

                $write('');
            }

            $write('SET FOREIGN_KEY_CHECKS=1;');

            if (!fclose($fh)) {
                $fh = null;
                return ['success' => false, 'tables' => 0, 'bytes' => 0, 'error' => 'Could not write backup file.'];
            }
            $fh = null;

            return ['success' => true, 'tables' => count($tables), 'bytes' => $bytes, 'error' => ''];
        } catch (\Throwable $e) {
            if (is_resource($fh)) {
                fclose($fh);
            }
            return ['success' => false, 'tables' => 0, 'bytes' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Restore a database from a SQL dump file created by dumpDatabase().
     *
     * Uses a string-literal-aware statement splitter to avoid truncating
     * INSERT values that contain semicolons.  Statements run outside a
     * transaction: the dump's DROP/CREATE TABLE statements commit implicitly
     * in MySQL/MariaDB, so a wrapping transaction could not be rolled back
     * and its commit() would throw.
     *
     * @return array{success: bool, statements: int, error: string}
     */
    public static function restoreDatabase(string $sqlPath): array
    {
        try {
            $sql = file_get_contents($sqlPath);
            if ($sql === false) {
                return ['success' => false, 'statements' => 0, 'error' => 'Could not read backup file.'];
            }

            $pdo   = LumoraDB::pdo();
            $stmts = self::splitSql($sql);
            $count = 0;

            foreach ($stmts as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '' || str_starts_with($stmt, '--')) continue;
                $pdo->exec($stmt);
                $count++;
            }

            return ['success' => true, 'statements' => $count, 'error' => ''];
        } catch (\Throwable $e) {
            return ['success' => false, 'statements' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Split a SQL dump string into individual statements.
     *
     * State-machine walker that respects single-quoted strings, double-quoted
     * strings, and backtick-quoted identifiers so that semicolons inside
     * string literals are never treated as statement delimiters.
     *
     * @return list<string>
     */
    private static function splitSql(string $sql): array
    {
        $statements = [];
        $current    = '';
        $inSingle   = false;
        $inDouble   = false;
        $inBacktick = false;
        $len        = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $c    = $sql[$i];
            $prev = $i > 0 ? $sql[$i - 1] : '';

            if ($inSingle) {
                $current .= $c;
                if ($c === "'" && $prev !== '\\') $inSingle = false;
            } elseif ($inDouble) {
                $current .= $c;
                if ($c === '"' && $prev !== '\\') $inDouble = false;
            } elseif ($inBacktick) {
                $current .= $c;
                if ($c === '`') $inBacktick = false;
            } elseif ($c === "'") {
                $inSingle = true;
                $current .= $c;
            } elseif ($c === '"') {
                $inDouble = true;
                $current .= $c;
            } elseif ($c === '`') {
                $inBacktick = true;
                $current .= $c;
            } elseif ($c === ';') {
                $statements[] = $current;
                $current      = '';
            } else {
                $current .= $c;
            }
        }

        if (trim($current) !== '') {
            $statements[] = $current;
        }

        return $statements;
    }

    /**
     * Sanity-check a dump written by dumpDatabase(): it must end with the
     * completion marker and contain a CREATE TABLE for every table dumped.
     *
     * @return array{success: bool, error: string}
     */
    public static function verifyDatabaseDump(string $sqlPath, int $expectedTables): array
    {
        $fh = is_file($sqlPath) ? fopen($sqlPath, 'rb') : false;
        if ($fh === false || filesize($sqlPath) === 0) {
            return ['success' => false, 'error' => 'The database backup is missing or empty.'];
        }

        $tables = 0;
        $last   = '';
        while (($line = fgets($fh)) !== false) {
            if (str_starts_with($line, 'CREATE TABLE ')) {
                $tables++;
            }
            if (trim($line) !== '') {
                $last = trim($line);
            }
        }
        fclose($fh);

        if ($last !== 'SET FOREIGN_KEY_CHECKS=1;') {
            return ['success' => false, 'error' => 'The database backup is incomplete.'];
        }
        if ($tables !== $expectedTables) {
            return ['success' => false, 'error' => 'The database backup does not contain every table.'];
        }

        return ['success' => true, 'error' => ''];
    }

    /**
     * Read LUMORA_VERSION out of a version.php file without including it.
     */
    public static function readInstalledVersion(string $versionFile): ?string
    {
        $php = is_file($versionFile) ? file_get_contents($versionFile) : false;
        if ($php === false) {
            return null;
        }

        return preg_match("/define\\(\\s*'LUMORA_VERSION'\\s*,\\s*'([^']+)'/", $php, $m) === 1 ? $m[1] : null;
    }

    // ── File backup / restore ─────────────────────────────────────────────────

    /**
     * Copy every file the Replace stage is about to overwrite or delete into
     * $backupDir/files/ and write files-index.json recording which incoming
     * files did not exist yet (so a rollback can delete them again).
     *
     * @param list<string> $incoming Relative paths the release will write.
     * @param list<string> $obsolete Relative paths the release will delete.
     * @param list<string> $preserve Top-level entries Replace leaves alone.
     * @return array{backed_up: int, added: list<string>, errors: list<string>}
     */
    public static function backupReplacedFiles(array $incoming, array $obsolete, string $destRoot, string $backupDir, array $preserve = []): array
    {
        $destRoot  = rtrim($destRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $filesDir  = rtrim($backupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR;
        $result    = ['backed_up' => 0, 'added' => [], 'errors' => []];
        $newDirs   = [];
        $toBackup  = [];
        $bytes     = 0;

        foreach (array_merge($incoming, $obsolete) as $relative) {
            $top = strstr($relative, DIRECTORY_SEPARATOR, true);
            $top = $top !== false ? $top : $relative;
            if (!self::isSafeRelativePath($relative) || in_array($top, self::ALWAYS_PROTECTED, true) || in_array($top, $preserve, true)) {
                continue;
            }

            if (is_file($destRoot . $relative)) {
                $toBackup[$relative] = true;
                $bytes += (int) filesize($destRoot . $relative);
            } elseif (in_array($relative, $incoming, true)) {
                $result['added'][] = $relative;
                for ($dir = dirname($relative); $dir !== '.' && $dir !== '' && !is_dir($destRoot . $dir); $dir = dirname($dir)) {
                    $newDirs[$dir] = true;
                }
            }
        }

        if (!is_dir($filesDir) && !mkdir($filesDir, 0750, true)) {
            $result['errors'][] = 'Could not create the file backup directory.';
            return $result;
        }

        $free = @disk_free_space($filesDir);
        if ($free !== false && $free < $bytes * 1.1 + 10 * 1024 * 1024) {
            $result['errors'][] = 'Not enough free disk space to back up the current files (' . lumora_format_bytes($bytes) . ' needed).';
            return $result;
        }

        foreach (array_keys($toBackup) as $relative) {
            $target = $filesDir . $relative;
            if ((!is_dir(dirname($target)) && !mkdir(dirname($target), 0750, true)) || !copy($destRoot . $relative, $target)) {
                $result['errors'][] = 'Could not back up ' . $relative . '.';
                return $result;
            }
            $result['backed_up']++;
        }

        $index = json_encode(
            ['backed_up' => array_keys($toBackup), 'added' => $result['added'], 'new_dirs' => array_keys($newDirs)],
            JSON_UNESCAPED_SLASHES
        );
        if ($index === false || file_put_contents(rtrim($backupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'files-index.json', $index) === false) {
            $result['errors'][] = 'Could not write the file backup index.';
        }

        return $result;
    }

    /**
     * Undo backupReplacedFiles(): copy the saved files back and delete the
     * files the update added.
     *
     * @return array{restored: int, removed: int, errors: list<string>}
     */
    public static function restoreReplacedFiles(string $destRoot, string $backupDir): array
    {
        $destRoot  = rtrim($destRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $backupDir = rtrim($backupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $filesDir  = $backupDir . 'files' . DIRECTORY_SEPARATOR;
        $result    = ['restored' => 0, 'removed' => 0, 'errors' => []];

        $raw   = is_file($backupDir . 'files-index.json') ? file_get_contents($backupDir . 'files-index.json') : false;
        $index = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($index)) {
            $result['errors'][] = 'The file backup index is missing or unreadable.';
            return $result;
        }

        foreach ((array) ($index['backed_up'] ?? []) as $relative) {
            if (!is_string($relative) || !self::isSafeRelativePath($relative)) {
                continue;
            }
            $target = $destRoot . $relative;
            if (is_file($target) && filesize($target) === filesize($filesDir . $relative) && md5_file($target) === md5_file($filesDir . $relative)) {
                continue;
            }
            if ((!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true)) || !copy($filesDir . $relative, $target)) {
                $result['errors'][] = 'Could not restore ' . $relative . '.';
                continue;
            }
            $result['restored']++;
        }

        foreach ((array) ($index['added'] ?? []) as $relative) {
            if (!is_string($relative) || !self::isSafeRelativePath($relative) || !is_file($destRoot . $relative)) {
                continue;
            }
            if (unlink($destRoot . $relative)) {
                $result['removed']++;
            } else {
                $result['errors'][] = 'Could not remove ' . $relative . '.';
            }
        }

        // Deepest first, and only directories the update itself created.
        $newDirs = array_filter((array) ($index['new_dirs'] ?? []), fn($d): bool => is_string($d) && self::isSafeRelativePath($d));
        usort($newDirs, fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($newDirs as $dir) {
            if (is_dir($destRoot . $dir) && array_diff(scandir($destRoot . $dir) ?: [], ['.', '..']) === []) {
                rmdir($destRoot . $dir);
            }
        }

        return $result;
    }

    /** Reject empty, absolute, or traversing paths read from a backup index. */
    private static function isSafeRelativePath(string $relative): bool
    {
        return $relative !== ''
            && !str_starts_with($relative, '/')
            && !str_starts_with($relative, '\\')
            && !str_contains($relative, "\0")
            && !in_array('..', preg_split('#[\\\\/]#', $relative) ?: [], true);
    }

    // ── File utilities ────────────────────────────────────────────────────────

    /**
     * Recursively copy $src into $dst, skipping top-level entries listed in $preserve.
     *
     * $preserve entries are matched against the immediate children of $src root only.
     * All deeper paths are always copied.
     *
     * @param string               $src      Source directory (with trailing separator).
     * @param string               $dst      Destination directory (with trailing separator).
     * @param list<string>         $preserve Top-level entry names to skip entirely.
     * @param array{copied: int, skipped: int, errors: list<string>} $stats  By-reference stat counter.
     */
    public static function copyDirectory(
        string $src,
        string $dst,
        array  $preserve,
        array  &$stats,
        bool   $isRoot = true
    ): void {
        if (!is_dir($dst) && !mkdir($dst, 0755, true)) {
            $stats['errors'][] = "Could not create directory: {$dst}";
            return;
        }

        foreach (new \DirectoryIterator($src) as $item) {
            if ($item->isDot()) continue;

            $name    = $item->getFilename();
            $srcPath = $item->getPathname();
            $dstPath = $dst . $name;

            // Only apply $preserve filtering at the top level of the copy.
            if ($isRoot && in_array($name, $preserve, true)) {
                $stats['skipped']++;
                continue;
            }

            if ($item->isDir()) {
                self::copyDirectory(
                    $srcPath . DIRECTORY_SEPARATOR,
                    $dstPath . DIRECTORY_SEPARATOR,
                    $preserve,
                    $stats,
                    false   // deeper levels are never filtered
                );
            } elseif ($item->isFile()) {
                if (!copy($srcPath, $dstPath)) {
                    $stats['errors'][] = "Could not copy: {$name}";
                } else {
                    $stats['copied']++;
                }
            }
        }
    }

    /**
     * Recursively list every file under $root, relative to $root, skipping
     * $preserve's top-level entries — the same walk/skip rule copyDirectory()
     * applies when copying, but building a list instead of copying anything.
     * Pure and side-effect-free: safe to unit test directly against a
     * throwaway fixture directory.
     *
     * @param list<string> $preserve Top-level entry names to skip entirely.
     * @return list<string> File paths relative to $root, using DIRECTORY_SEPARATOR.
     */
    public static function listFilesRecursive(string $root, array $preserve): array
    {
        $files = [];
        self::collectFilesRecursive(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, '', $preserve, $files);

        return $files;
    }

    /**
     * @param list<string> $preserve
     * @param list<string> $files By-reference accumulator.
     */
    private static function collectFilesRecursive(string $root, string $relativePrefix, array $preserve, array &$files, bool $isRoot = true): void
    {
        if (!is_dir($root)) {
            return;
        }

        foreach (new \DirectoryIterator($root) as $item) {
            if ($item->isDot()) continue;

            $name     = $item->getFilename();
            $relative = $relativePrefix === '' ? $name : $relativePrefix . DIRECTORY_SEPARATOR . $name;

            if ($isRoot && in_array($name, $preserve, true)) {
                continue;
            }

            if ($item->isDir()) {
                self::collectFilesRecursive($item->getPathname() . DIRECTORY_SEPARATOR, $relative, $preserve, $files, false);
            } elseif ($item->isFile()) {
                $files[] = $relative;
            }
        }
    }

    /**
     * Read the durable file manifest written after the last successful
     * Replace stage. Returns [] when missing, corrupt, or not a plain
     * list — a corrupt manifest must never be treated as license to delete
     * anything, so it's always safe (if under-protective) to fail this way.
     *
     * @return list<string>
     */
    public static function readFileManifest(): array
    {
        $path = self::fileManifestPath();
        if (!file_exists($path)) return [];

        $raw = file_get_contents($path);
        if ($raw === false) return [];

        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($data) || !array_is_list($data)) {
            return [];
        }

        return array_values(array_filter($data, 'is_string'));
    }

    /**
     * @param list<string> $files
     */
    private static function writeFileManifest(array $files): void
    {
        self::ensureUpdatesDir();
        file_put_contents(
            self::fileManifestPath(),
            json_encode(array_values($files), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Removes files that were part of a previous Replace stage's manifest
     * but aren't part of this run's file listing — the only way a file can
     * go stale under this updater's copy-over-without-deleting model.
     * Compares against both $preserve (this run's preserve list) and the
     * hardcoded ALWAYS_PROTECTED list, so albums/config.php/cache can never
     * be removed regardless of manifest history. A missing/never-written
     * manifest reads back as [], so the first run after this feature ships
     * is always a safe no-op.
     *
     * $destRoot is an explicit parameter (rather than hardcoding LUMORA_ROOT)
     * so this method can be exercised against a throwaway fixture directory
     * in tests; production always calls it with $destRoot === LUMORA_ROOT.
     *
     * @param list<string> $previousManifest
     * @param list<string> $preserve
     * @param list<string> $keepPrefixes Relative path prefixes never removed even if obsolete.
     * @return array{removed: int, errors: list<string>, current: list<string>}
     */
    public static function removeObsoleteFiles(string $srcRoot, string $destRoot, array $previousManifest, array $preserve, array $keepPrefixes = []): array
    {
        $current  = self::listFilesRecursive($srcRoot, $preserve);
        $obsolete = array_diff($previousManifest, $current);
        $destRoot = rtrim($destRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $removed = 0;
        $errors  = [];

        foreach ($obsolete as $relative) {
            $top = strstr($relative, DIRECTORY_SEPARATOR, true);
            $top = $top !== false ? $top : $relative;

            if (in_array($top, self::ALWAYS_PROTECTED, true) || in_array($top, $preserve, true)) {
                continue;
            }

            foreach ($keepPrefixes as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }

            $target = $destRoot . $relative;

            if (!file_exists($target)) {
                continue;
            }

            try {
                if (is_dir($target)) {
                    self::removeDirectory($target);
                } else {
                    unlink($target);
                }
                self::pruneEmptyParents(dirname($target), $destRoot);
                $removed++;
            } catch (\Throwable $e) {
                $errors[] = "Could not remove obsolete file {$relative}: " . $e->getMessage();
            }
        }

        return ['removed' => $removed, 'errors' => $errors, 'current' => $current];
    }

    /**
     * Removes now-empty directories walking upward from $dir, stopping at
     * $root or the first non-empty directory. Cosmetic cleanup after
     * removeObsoleteFiles() deletes the last file in a directory that no
     * longer needs to exist.
     */
    private static function pruneEmptyParents(string $dir, string $root): void
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $dir  = rtrim($dir, DIRECTORY_SEPARATOR);

        while ($dir !== '' && $dir !== $root && str_starts_with($dir . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) {
            if (!is_dir($dir)) {
                return;
            }

            $entries = array_diff(scandir($dir) ?: [], ['.', '..']);
            if ($entries !== []) {
                return;
            }

            if (!@rmdir($dir)) {
                return;
            }

            $dir = dirname($dir);
        }
    }

    /**
     * Recursively remove a directory and all its contents.
     */
    public static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) return;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getRealPath());
            } else {
                unlink($item->getRealPath());
            }
        }

        rmdir($path);
    }

    /**
     * Locate the Lumora application root inside the extracted archive.
     *
     * Searches for version.php at up to three directory levels:
     *   1. Directly in $extractDir               (archive IS the app root)
     *   2. One level deep: extractDir/SomeDir/    (GitHub archive with top-level folder)
     *   3. Two levels deep: extractDir/Repo/App/  (repo with app in a subdirectory)
     *
     * Returns the path with a trailing separator, or null if not found.
     */
    private static function findAppRoot(string $extractDir): ?string
    {
        $d = rtrim($extractDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (file_exists($d . 'version.php')) return $d;

        foreach (new \DirectoryIterator($d) as $l1) {
            if (!$l1->isDir() || $l1->isDot()) continue;
            $p1 = $l1->getPathname() . DIRECTORY_SEPARATOR;
            if (file_exists($p1 . 'version.php')) return $p1;

            foreach (new \DirectoryIterator($p1) as $l2) {
                if (!$l2->isDir() || $l2->isDot()) continue;
                $p2 = $l2->getPathname() . DIRECTORY_SEPARATOR;
                if (file_exists($p2 . 'version.php')) return $p2;
            }
        }

        return null;
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /**
     * Append a timestamped line to the update log file.
     *
     * @param 'info'|'warning'|'error' $level
     */
    public static function logUpdate(string $level, string $message): void
    {
        self::ensureUpdatesDir();
        $line = '[' . date('Y-m-d H:i:s') . '] [' . strtoupper($level) . '] ' . $message . "\n";
        file_put_contents(self::logFile(), $line, FILE_APPEND | LOCK_EX);
        lumora_log($level, 'UpdaterService: ' . $message);
    }

    /**
     * Return the update log as an array of non-empty lines, most-recent-first.
     *
     * @return list<string>
     */
    public static function getUpdateLog(): array
    {
        $path = self::logFile();
        if (!file_exists($path)) return [];
        $content = file_get_contents($path);
        if ($content === false) return [];
        $lines = array_filter(explode("\n", $content));
        return array_reverse(array_values($lines));
    }

    // ── Update history ────────────────────────────────────────────────────────

    /**
     * Prepend a record to the update history stored in the config table.
     * Keeps only the 10 most recent entries.
     *
     * @param string $version   The version that was installed (or attempted).
     * @param bool   $success   Whether the update completed successfully.
     * @param string $message   Summary message for display.
     */
    public static function recordUpdateHistory(string $version, bool $success, string $message): void
    {
        $history = self::getUpdateHistory();
        array_unshift($history, [
            'version'    => $version,
            'success'    => $success,
            'message'    => $message,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $history = array_slice($history, 0, 10);
        try {
            LumoraConfig::set('update_history', json_encode($history, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {}
    }

    /**
     * Return the update history array, newest first.
     *
     * @return list<array{version: string, success: bool, message: string, updated_at: string}>
     */
    public static function getUpdateHistory(): array
    {
        $raw = (string) LumoraConfig::get('update_history', '');
        if ($raw === '') return [];
        try {
            $data = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
            return is_array($data) ? $data : [];
        } catch (\JsonException) {
            return [];
        }
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    /**
     * Create the updates working directory if it does not exist.
     * Also writes a .htaccess file to block direct web access on Apache hosts.
     */
    public static function ensureUpdatesDir(): void
    {
        $cacheDir   = LUMORA_ROOT . 'cache';
        $updatesDir = self::updatesDir();

        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        if (!is_dir($updatesDir)) {
            mkdir($updatesDir, 0750, true);
            // Deny direct web access on Apache; non-Apache servers should
            // configure equivalent protection.
            file_put_contents($updatesDir . '.htaccess', "Deny from all\nOptions -Indexes\n");
            file_put_contents($updatesDir . 'index.html', '');
        }
    }

    /**
     * Build a success result array.
     *
     * @param list<string> $details
     * @return array{success: bool, stage: string, message: string, next: string|null, details: list<string>}
     */
    private static function ok(
        string  $stage,
        string  $message,
        ?string $next    = null,
        array   $details = []
    ): array {
        return ['success' => true,  'stage' => $stage, 'message' => $message, 'next' => $next, 'details' => $details];
    }

    /**
     * Build a failure result array.
     *
     * @param list<string> $errors
     * @return array{success: bool, stage: string, message: string, next: string|null, details: list<string>}
     */
    private static function fail(
        string $stage,
        string $message,
        array  $errors = []
    ): array {
        return ['success' => false, 'stage' => $stage, 'message' => $message, 'next' => null, 'details' => $errors];
    }
}
