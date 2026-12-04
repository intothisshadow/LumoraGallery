<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Visitor Stats Plugin — Country Lookup
 *
 * Imports a GeoLite2 Country CSV download the administrator supplies into a
 * sorted flat file under cache/, and looks addresses up in it. Nothing is
 * bundled or fetched, and an address is never stored.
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

class VisitorStatsGeoIpService
{
    /** CSV rows read per request, small enough for a slow shared host's time limit. */
    public const BATCH_ROWS = 40000;

    private const BLOCKS_NAME = 'GeoLite2-Country-Blocks-IPv4.csv';

    private const LOCATIONS_NAME = 'GeoLite2-Country-Locations-en.csv';

    /**
     * First bytes of every stored data file. The root .htaccess does not cover
     * cache/ and nginx reads no .htaccess at all, so a direct request must
     * return nothing even when the web server hands the file to PHP.
     */
    private const GUARD = "<?php http_response_code(404); exit; __halt_compiler();\n";

    /** One range: 4-byte start, 4-byte end, 2-letter country. */
    private const RECORD_SIZE = 10;

    private const STALE_AFTER = 6 * 30 * 86400;

    /** Largest CSV accepted, so a crafted archive cannot fill the disk. */
    private const MAX_CSV_BYTES = 200 * 1048576;

    /** Sibling folders looked into by discover(). */
    private const MAX_DISCOVER_FOLDERS = 200;

    private static ?string $directory = null;

    private static int $maxCsvBytes = self::MAX_CSV_BYTES;

    /** Point storage and the size cap elsewhere (tests); null restores the defaults. */
    public static function configure(?string $directory, ?int $maxCsvBytes = null): void
    {
        self::$directory   = $directory === null ? null : rtrim($directory, '/\\');
        self::$maxCsvBytes = $maxCsvBytes ?? self::MAX_CSV_BYTES;
    }

    public static function directory(): string
    {
        return self::$directory ?? LUMORA_ROOT . 'cache' . DIRECTORY_SEPARATOR . '.visitor_stats';
    }

    // ── Loaded data ──────────────────────────────────────────────────────────

    public static function rangeCount(): int
    {
        $file = self::rangesFile();
        return is_file($file) ? intdiv(max(0, (int) filesize($file) - strlen(self::GUARD)), self::RECORD_SIZE) : 0;
    }

    public static function importedAt(): ?int
    {
        $file = self::rangesFile();
        $time = is_file($file) ? filemtime($file) : false;
        return $time === false ? null : $time;
    }

    /** True when data was imported more than six months ago. */
    public static function isStale(): bool
    {
        $at = self::importedAt();
        return $at !== null && $at < time() - self::STALE_AFTER;
    }

    /** Two-letter country code, or null for IPv6, an unmatched address, or no data. */
    public static function countryFor(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return null;

        $long  = ip2long($ip);
        $count = self::rangeCount();
        if ($long === false || $count === 0 || !is_readable(self::rangesFile())) return null;

        $handle = fopen(self::rangesFile(), 'rb');
        if ($handle === false) return null;

        // Find the last range starting at or before the address.
        $low   = 0;
        $high  = $count - 1;
        $match = null;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            fseek($handle, strlen(self::GUARD) + $middle * self::RECORD_SIZE);
            $record = unpack('Nstart/Nend/a2country', (string) fread($handle, self::RECORD_SIZE));
            if ($record === false) break;

            if ($long < $record['start']) {
                $high = $middle - 1;
            } else {
                $match = $record;
                $low   = $middle + 1;
            }
        }
        fclose($handle);

        return $match !== null && $long <= $match['end'] ? $match['country'] : null;
    }

    /** Remove the loaded data and any unfinished import. */
    public static function clear(): void
    {
        self::cancel();
        self::remove(self::rangesFile());
    }

    // ── Starting an import ───────────────────────────────────────────────────

    /**
     * Start an import from the two CSV files.
     *
     * @throws RuntimeException when the files cannot be used
     */
    public static function stageCsv(string $blocksFile, string $locationsFile): void
    {
        $blocks    = self::openSource($blocksFile);
        $locations = self::openSource($locationsFile);
        try {
            self::stageStreams($blocks, $locations);
        } finally {
            fclose($blocks);
            fclose($locations);
        }
    }

    /**
     * Start an import from MaxMind's CSV ZIP. Entries are matched by file
     * name because the ZIP nests them in a dated folder.
     *
     * @throws RuntimeException
     */
    public static function stageZip(string $zipFile): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException("This server's PHP has no ZIP support. Unpack the download and use the two CSV files instead.");
        }

        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('That file could not be opened as a ZIP archive.');
        }

        $streams = [];
        try {
            foreach ([self::BLOCKS_NAME, self::LOCATIONS_NAME] as $wanted) {
                $streams[] = self::openZipEntry($zip, $wanted);
            }
            self::stageStreams($streams[0], $streams[1]);
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
            $zip->close();
        }
    }

    /**
     * Start an import from a ZIP file, or a folder holding the two CSV files,
     * that is already on the server.
     *
     * @throws RuntimeException
     */
    public static function stageFromPath(string $typed): void
    {
        $path = trim($typed);

        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException('Type the full path of the ZIP file, or of the folder holding the two CSV files.');
        }
        if (!str_starts_with($path, '/') && !(DIRECTORY_SEPARATOR === '\\' && preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1)) {
            throw new RuntimeException('Type the full path, starting from the root of the server.');
        }
        if (preg_match('#(^|[\\\\/])\.\.($|[\\\\/])#', $path) === 1) {
            throw new RuntimeException('Type the path without ".." in it.');
        }
        // Checked before any file function runs, which would raise a warning outside open_basedir.
        if (!self::withinBasedir($path, (string) ini_get('open_basedir'))) {
            throw new RuntimeException('That path is outside the folders this server lets PHP read (open_basedir).');
        }

        $path = rtrim($path, '/\\');
        if (is_link($path)) {
            throw new RuntimeException('A symbolic link cannot be used. Type the real location of the file or folder.');
        }
        if (!file_exists($path) || !is_readable($path)) {
            throw new RuntimeException('Nothing readable was found at that path.');
        }

        if (is_dir($path)) {
            $blocks    = $path . DIRECTORY_SEPARATOR . self::BLOCKS_NAME;
            $locations = $path . DIRECTORY_SEPARATOR . self::LOCATIONS_NAME;
            foreach ([$blocks, $locations] as $file) {
                if (is_link($file)) {
                    throw new RuntimeException('A symbolic link cannot be used: ' . basename($file) . '.');
                }
                if (!is_file($file) || !is_readable($file)) {
                    throw new RuntimeException('That folder does not hold both ' . self::BLOCKS_NAME . ' and ' . self::LOCATIONS_NAME . '.');
                }
            }
            self::stageCsv($blocks, $locations);
            return;
        }

        if (!is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'zip') {
            throw new RuntimeException('Choose a .zip file, or a folder holding the two CSV files.');
        }
        self::stageZip($path);
    }

    /** True when $path lies inside one of the open_basedir entries, or none are set. */
    public static function withinBasedir(string $path, string $openBasedir): bool
    {
        if ($openBasedir === '') return true;

        foreach (explode(PATH_SEPARATOR, $openBasedir) as $allowed) {
            if ($allowed === '') continue;
            $allowed = rtrim($allowed, '/\\');
            if ($path === $allowed || str_starts_with($path, $allowed . '/') || str_starts_with($path, $allowed . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Newest GeoLite2*.zip next to the install or one level into its sibling
     * folders. Only looks; imports nothing.
     */
    public static function discover(?string $installRoot = null): ?string
    {
        $parent = dirname(rtrim($installRoot ?? LUMORA_ROOT, '/\\'));
        if (!self::withinBasedir($parent, (string) ini_get('open_basedir')) || !is_readable($parent)) return null;

        $folders = [$parent];
        foreach (scandir($parent) ?: [] as $name) {
            $child = $parent . DIRECTORY_SEPARATOR . $name;
            if ($name[0] !== '.' && !is_link($child) && is_dir($child) && is_readable($child)) {
                $folders[] = $child;
                if (count($folders) > self::MAX_DISCOVER_FOLDERS) break;
            }
        }

        $found  = null;
        $newest = -1;
        foreach ($folders as $folder) {
            foreach (scandir($folder) ?: [] as $name) {
                if (preg_match('/^GeoLite2.*\.zip\z/i', $name) !== 1) continue;

                $file = $folder . DIRECTORY_SEPARATOR . $name;
                if (!is_link($file) && is_file($file) && is_readable($file) && (int) filemtime($file) > $newest) {
                    $newest = (int) filemtime($file);
                    $found  = $file;
                }
            }
        }
        return $found;
    }

    // ── Running an import ────────────────────────────────────────────────────

    /** @return array{imported: int, percent: int}|null Progress of the unfinished import, if any. */
    public static function pending(): ?array
    {
        $state = self::readState();
        if ($state === null) return null;

        $blocks = self::importFile('blocks.php');
        clearstatcache(true, $blocks);
        $size = is_file($blocks) ? (int) filesize($blocks) : 0;

        return [
            'imported' => $state['imported'],
            'percent'  => $size > 0 ? min(99, intdiv($state['offset'] * 100, $size)) : 0,
        ];
    }

    /**
     * Read the next batch of rows. The last batch sorts what was collected
     * and renames it over the old data, so lookups never see a partial file.
     *
     * @return array{done: bool, imported: int, percent: int}
     * @throws RuntimeException
     */
    public static function step(int $rows = self::BATCH_ROWS): array
    {
        if (self::readState() === null) {
            throw new RuntimeException('No import is waiting to continue.');
        }

        $lock = fopen(self::importFile('lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('The import files could not be opened.');
        }

        try {
            // Another tab is already working on this import: report, don't double up.
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return ['done' => false] + (self::pending() ?? ['imported' => 0, 'percent' => 0]);
            }
            return self::runBatch($rows);
        } finally {
            fclose($lock);
        }
    }

    /** Throw away an unfinished import, keeping the data already loaded. */
    public static function cancel(): void
    {
        foreach (['blocks.php', 'locations.php', 'building.php', 'state.json', 'lock'] as $name) {
            self::remove(self::importFile($name));
        }
        self::remove(self::rangesFile() . '.new');
    }

    /** @return array{done: bool, imported: int, percent: int} */
    private static function runBatch(int $rows): array
    {
        $state = self::readState();
        if ($state === null) {
            throw new RuntimeException('No import is waiting to continue.');
        }

        $countries = self::countries();
        $blocks    = fopen(self::importFile('blocks.php'), 'rb');
        $building  = fopen(self::importFile('building.php'), 'c+b');
        if ($blocks === false || $building === false) {
            throw new RuntimeException('The import files could not be opened.');
        }

        fseek($blocks, strlen(self::GUARD));
        $columns = self::columns($blocks, ['network', 'geoname_id', 'registered_country_geoname_id']);
        if ($state['offset'] > 0) fseek($blocks, $state['offset']);

        // Discard anything a batch that died after writing left behind.
        ftruncate($building, $state['length']);
        fseek($building, $state['length']);

        $done     = false;
        $imported = $state['imported'];
        for ($read = 0; $read < $rows; $read++) {
            $row = fgetcsv($blocks, null, ',', '"', '');
            if ($row === false) {
                $done = true;
                break;
            }

            $country = $countries[$row[$columns['geoname_id']] ?? '']
                ?? $countries[$row[$columns['registered_country_geoname_id']] ?? '']
                ?? null;
            $range = $country === null ? null : self::range((string) ($row[$columns['network']] ?? ''));
            if ($range !== null) {
                fwrite($building, pack('NNa2', $range[0], $range[1], $country));
                $imported++;
            }
        }

        $offset = (int) ftell($blocks);
        $length = (int) ftell($building);
        fclose($blocks);
        fclose($building);

        if (!$done) {
            self::writeState($offset, $length, $imported);
            return ['done' => false] + (self::pending() ?? ['imported' => $imported, 'percent' => 0]);
        }

        try {
            self::publish();
        } finally {
            self::cancel();
        }
        return ['done' => true, 'imported' => $imported, 'percent' => 100];
    }

    private static function publish(): void
    {
        $contents = (string) file_get_contents(self::importFile('building.php'));
        if ($contents === '') {
            throw new RuntimeException('No usable ranges were found, so nothing was changed. Use the CSV format of GeoLite2 Country.');
        }

        $records = str_split($contents, self::RECORD_SIZE);
        unset($contents);
        // Fixed-width big-endian records sort bytewise into numeric order.
        sort($records, SORT_STRING);

        $new = self::rangesFile() . '.new';
        if (file_put_contents($new, self::GUARD . implode('', $records)) === false || !rename($new, self::rangesFile())) {
            throw new RuntimeException('The finished data could not be saved.');
        }
    }

    /**
     * @param resource $blocks
     * @param resource $locations
     */
    private static function stageStreams($blocks, $locations): void
    {
        self::prepareDirectories();

        $newBlocks    = self::importFile('blocks.new.php');
        $newLocations = self::importFile('locations.new.php');
        try {
            self::store($blocks, $newBlocks);
            self::store($locations, $newLocations);
            self::check($newBlocks, ['network', 'geoname_id', 'registered_country_geoname_id'], 'the IPv4 blocks file');
            self::check($newLocations, ['geoname_id', 'country_iso_code'], 'the locations file');

            // Only now is an earlier unfinished import given up.
            self::cancel();
            if (!rename($newBlocks, self::importFile('blocks.php')) || !rename($newLocations, self::importFile('locations.php'))) {
                throw new RuntimeException('The import files could not be stored.');
            }
            self::writeState(0, 0, 0);
        } finally {
            self::remove($newBlocks);
            self::remove($newLocations);
        }
    }

    /** @param resource $source */
    private static function store($source, string $destination): void
    {
        $target = fopen($destination, 'wb');
        if ($target === false) {
            throw new RuntimeException('The import files could not be stored. Check that cache/ is writable.');
        }

        fwrite($target, self::GUARD);
        $copied = stream_copy_to_stream($source, $target, self::$maxCsvBytes + 1);
        fclose($target);

        if ($copied === false) {
            throw new RuntimeException('A file could not be read.');
        }
        if ($copied > self::$maxCsvBytes) {
            throw new RuntimeException('A file is far larger than a GeoLite2 Country file, so it was refused.');
        }
    }

    /** @return resource */
    private static function openSource(string $file)
    {
        $handle = is_file($file) && is_readable($file) ? fopen($file, 'rb') : false;
        if ($handle === false) {
            throw new RuntimeException('A CSV file could not be read.');
        }
        return $handle;
    }

    /** @return resource */
    private static function openZipEntry(ZipArchive $zip, string $basename)
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || basename((string) $stat['name']) !== $basename) continue;

            if ((int) $stat['size'] > self::$maxCsvBytes) {
                throw new RuntimeException($basename . ' in the ZIP is far larger than expected, so it was refused.');
            }
            $stream = $zip->getStream((string) $stat['name']);
            if ($stream === false) {
                throw new RuntimeException($basename . ' in the ZIP could not be read.');
            }
            return $stream;
        }
        throw new RuntimeException('The ZIP does not contain ' . $basename . '. Download the CSV format of GeoLite2 Country.');
    }

    /** @param list<string> $required */
    private static function check(string $file, array $required, string $what): void
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The import files could not be opened.');
        }
        fseek($handle, strlen(self::GUARD));
        try {
            self::columns($handle, $required);
        } catch (RuntimeException) {
            throw new RuntimeException('That does not look like ' . $what . ' from the GeoLite2 Country CSV download.');
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read the CSV header at the current position.
     *
     * @param resource     $handle
     * @param list<string> $required
     * @return array<string, int> column name => index
     */
    private static function columns($handle, array $required): array
    {
        $header = fgetcsv($handle, null, ',', '"', '');
        $found  = [];
        foreach ($required as $name) {
            $index = is_array($header) ? array_search($name, $header, true) : false;
            if ($index === false) {
                throw new RuntimeException('A CSV file is missing the column ' . $name . '.');
            }
            $found[$name] = (int) $index;
        }
        return $found;
    }

    /** @return array<string, string> geoname id => country code */
    private static function countries(): array
    {
        $handle = fopen(self::importFile('locations.php'), 'rb');
        if ($handle === false) {
            throw new RuntimeException('The locations file could not be opened.');
        }
        fseek($handle, strlen(self::GUARD));
        $columns = self::columns($handle, ['geoname_id', 'country_iso_code']);

        $map = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $id   = (string) ($row[$columns['geoname_id']] ?? '');
            $code = (string) ($row[$columns['country_iso_code']] ?? '');
            if ($id !== '' && preg_match('/^[A-Z]{2}\z/', $code) === 1) {
                $map[$id] = $code;
            }
        }
        fclose($handle);
        return $map;
    }

    /** @return array{0: int, 1: int}|null First and last address of an IPv4 block. */
    private static function range(string $cidr): ?array
    {
        if (preg_match('#^([0-9.]{7,15})/([0-9]{1,2})\z#', $cidr, $m) !== 1) return null;

        $address = ip2long($m[1]);
        $prefix  = (int) $m[2];
        if ($address === false || $prefix > 32) return null;

        $mask  = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
        $start = $address & $mask;
        return [$start, $start | (~$mask & 0xFFFFFFFF)];
    }

    // ── Storage ──────────────────────────────────────────────────────────────

    private static function rangesFile(): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . 'ranges.php';
    }

    private static function importFile(string $name): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . 'import' . DIRECTORY_SEPARATOR . $name;
    }

    private static function prepareDirectories(): void
    {
        $dir    = self::directory();
        $import = $dir . DIRECTORY_SEPARATOR . 'import';
        if (!is_dir($import) && !mkdir($import, 0755, true) && !is_dir($import)) {
            throw new RuntimeException('The storage folder could not be created. Check that cache/ is writable.');
        }

        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
            file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', '');
        }
    }

    /** @return array{offset: int, length: int, imported: int}|null */
    private static function readState(): ?array
    {
        $file = self::importFile('state.json');
        if (!is_file($file)) return null;

        $state = json_decode((string) file_get_contents($file), true);
        if (!is_array($state) || !isset($state['offset'], $state['length'], $state['imported'])) return null;

        return ['offset' => (int) $state['offset'], 'length' => (int) $state['length'], 'imported' => (int) $state['imported']];
    }

    private static function writeState(int $offset, int $length, int $imported): void
    {
        $new  = self::importFile('state.json.new');
        $json = json_encode(['offset' => $offset, 'length' => $length, 'imported' => $imported]);
        if (file_put_contents($new, $json) === false || !rename($new, self::importFile('state.json'))) {
            throw new RuntimeException('The import progress could not be saved.');
        }
    }

    private static function remove(string $file): void
    {
        if (is_file($file)) unlink($file);
    }
}
