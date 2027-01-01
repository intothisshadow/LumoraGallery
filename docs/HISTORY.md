# History — Lumora Gallery

Long-term archive of completed work, migrated from TODO.md on release.

---

## v1.27.0 — Released 2027-01-01

### Changed

- **LG-090 — PHP 8.3 is the minimum version.** `LUMORA_MIN_PHP` is 8.3.0, and the installer, the Installation page and the updater's system status compare against that constant instead of their own copies of the number. `include/bootstrap.php` keeps its own check because it runs before the constant is loaded.
- **LG-099 — The updater reads the minimum PHP version from the package,** as Lumora Press does. The Verify stage parses `LUMORA_MIN_PHP` from the archive's `version.php` as text, without running package code, and refuses the update when the server's PHP is older: before the backup, maintenance mode, extraction and file replacement. The update lock is released on refusal. GitHub downloads and manual uploads share one reader, and a package that declares no minimum is still accepted. The release-notes line stays as an early warning and is now read from the full notes instead of the copy shortened to 2000 bytes. Versions up to 1.26.0 still depend on that line.

---

## v1.26.0 — Released 2026-12-24

### Added

- **LG-097 — View README for themes and plugins.** Appearance and Plugins show a **View README** button for every theme or plugin that ships one, through one shared renderer (`ReadmeService`). Markdown is formatted, `README.txt` and `README` stay plain text, and the file is treated as untrusted: raw HTML is shown as text, only web and mail links are clickable, images become links, and the read cannot leave the theme's or plugin's folder.
- **LG-098 — Site domain in backup download names,** taken from the configured Site URL (subfolder included), for example `lumora-gallery-backup-example.com-v1.26.0-….zip`. Names on disk are unchanged.

### Changed

- **LG-094 — Config Changes records changes from every settings page** (Configuration and config import, Appearance, Cache, Updates, log retention, On-Demand Thumbnails 0.4.1). Only changed values are recorded; tokens and passwords are masked.
- **LG-095 — The "Errors only" logging mode fills the System Log** on the Logs page, storing the same error at most once an hour. System Log entries, including album visits, are pruned after the log retention period.
- **LG-096 — Failed gallery operations are logged:** thumbnail generation and resizing, batch add, uploads, image move and delete, thumbnail and integrity tools, Coppermine imports (importer 1.4.2) and plugin and theme installs or loading.
- **Updates is now first in the admin Maintenance menu.**

### Fixed

- **Links to a tab on the Logs page open that tab.**
- **The update's database backup no longer fails on hosts with a statement time limit,** and a failed backup is written to the update log.
- **Stylesheets and scripts are served with a UTF-8 charset.**

---

## v1.25.0 — Released 2026-12-22

### Added

- **LG-091 — Rebuild Album Counts tool** in Admin → Tools, to repair the stored album counts if they drift.

### Changed

- **LG-091 — Fewer and cheaper database queries on the home, category and album pages.** `Migration0012_AddStoredAlbumCounts` (database version 18) stores `albums.image_count` and `albums.latest_added_at`, adds an `(album_id, approved, pos)` index and an `images (approved, added_at)` index, and runs `ANALYZE TABLE`. Category totals are summed from the stored album counts, tile covers load in one query, and a category and an album's image count are looked up once per request. On a gallery of 373,663 images the home page went from 1.1 s to 0.07 s, a category page from 1.0 s to under 0.1 s, and a large album page from 0.4 s to 0.006 s.
- **LG-092 — Public pages no longer write to the database on every view.** A page script posts album/image views, the Visitor Stats hit and the Who Is Online refresh to `ajax_hit.php` (`ViewTrackingService`); guest GETs set no session cookie and write nothing. Bots, visitors without JavaScript and signed-in staff are not counted, an album counts once per browser tab session, and the album page shows its own view immediately. With LiteSpeed page caching on, home, category, album, latest and most-viewed pages are marked cacheable for guests and the random page uncacheable. Visitor Stats 1.2.0 accepts the posted referrer.
- **Admin → Settings → Cache page.** Static Asset Cache Headers and LiteSpeed Page Caching moved from Admin → Installation, and the LiteSpeed Cache Purge switch moved from Configuration → Performance.
- **Full backups are named `lumora-gallery-backup-v{version}-{date}-{time}.zip`.**
- **Themes can ship their own fonts:** `docs/THEME_DEVELOPMENT.md` documents bundling woff2 files with their OFL license texts. `lumora-classic` makes no font request.

### Fixed

- **Updating switched off LiteSpeed Page Caching and the static asset cache headers.** The updater now restores the managed `.htaccess` blocks after replacing the file (`CacheHeaderService::captureManagedBlocks()` / `restoreManagedBlocks()`). The first update from an older version still removes them.
- Coppermine Importer 1.4.1 refreshes the stored album counts after an import.

---

## v1.24.0 — Released 2026-12-04

### Added

- **LG-088 — Optionally delete a plugin's data when deleting it.** New `uninstall` manifest script, run only when the administrator ticks **Also delete the plugin's data** (off by default, single and bulk delete); a failure keeps the plugin's files. Uninstall scripts for On-Demand Thumbnails (0.4.0), Visitor Stats (1.1.0) and the Coppermine Importer (1.4.0). Gallery content is never removed.
- **LG-085 — Visitor Stats: views by country.** The administrator imports MaxMind's GeoLite2 Country CSV download (upload or a server path) in resumable batches; the data lives under protected `cache/` storage and replaces the old set only when an import finishes. Only a two-letter code is stored with each pageview. IPv4 only; data older than six months is flagged.

### Changed

- **PHP 8.6 is listed as supported** in the README requirements.
- **LG-089 — PHP 8.2 is no longer tested or supported.** The README lists PHP 8.3 to 8.6. `LUMORA_MIN_PHP` stays 8.2.0 by decision, so 8.2 sites can still install and update.
- **LG-087 — PHP support notice** published with the release notes: PHP 8.2 will no longer be tested or supported going forward, 8.3–8.5 are recommended, and PHP 8.6 support is announced.

### Fixed

- **LG-086 — A failed database connection answered 200.** It now answers 503 with `Retry-After` and no-cache headers, with a "try again shortly" message (JSON for background requests), after one retry for a full connection limit.
- **LG-084 — Copied or restored sites shared one install ping ID.** The ID is replaced when the configured `base_url` changes; the hash used to detect this stays local.


## v1.23.0 — Released 2026-11-06

### Added

- **LG-083 — Lightbox info panel shows the image ID.** The `<>` linking box (logged-in staff) has a new read-only "Image ID" field, filled from the slide's `imageId` and hidden when missing. The bundled theme gained a `[hidden]` rule for the panel, since its field classes set `display:block` and overrode the `hidden` attribute (theme 1.0.1).

### Changed

- **Admin sidebar order.** Logs is last under Maintenance; items plugins add to Maintenance are grouped under Plugins with a slight indent (`lum-admin-nav-subitem`).
- **README lists the supported PHP versions explicitly** (8.2–8.5, 8.5 recommended).

### Fixed

- **LG-081 — Downloaded update packages were never deleted.** After a successful update `UpdaterService::removeDownloadedArchives()` deletes every `lumora-v*.zip` in `cache/.updates/`, including leftovers from earlier updates; a failed update keeps its package so Retry and Rollback still work.
- **LG-082 — The automatic update backup was left on disk after a successful update.** `UpdaterService::removeUpdateBackup()` removes `cache/.updates/backup/` (database dump, replaced-file copies, `config.php` copy) in the cleanup stage on success; a failed update keeps it. Full backups from Admin → Updates are the safety net, so there is no config option.


## v1.22.2 — Released 2026-10-27

### Fixed

- **LG-080 — Update backup timed out on large galleries ("NetworkError when attempting to fetch resource" at the backup stage).** `UpdaterService::dumpDatabase()` paged each table with `LIMIT 500 OFFSET n`, which rescans skipped rows on every page (quadratic); a 367k-row images table took 46.6 s and the web server/proxy dropped the request. It now streams each table in one unbuffered pass (59 MB database: 46.6 s → 0.9 s, byte-identical output) and restores buffered mode afterwards.

## v1.22.1 — Released 2026-10-27

### Fixed

- **LG-079 — Album dropdowns merged same-named subcategories.** Batch Add, Images and Maintenance Tools grouped albums by category name, so "Season 1" under Xena and "Season 1" under Hercules shared one `<optgroup>`. New `GalleryService::groupAlbumsByCategoryPath()` groups by category ID, labels each group with the full ancestor path ("Xena / Season 1"), orders groups by tree position, and lists "Uncategorised" last.

## v1.22.0 — Released 2026-10-12

### Added

- **LG-077 — Updater: recover from a failed migration.** Before `replace`, the updater copies every file it will overwrite to `cache/.updates/backup/files/` and tracks files it adds; `rollback()` restores them (and removes added files), verifies the restored version, and keeps maintenance mode on if a restore fails. The pre-update database dump is verified (every table present) before any file is replaced. A failed `migrate` stage offers **Retry migrations** next to Rollback, and the failed migration is recorded in the update history.
- **LG-078 — Installer: enforce the minimum database server version.** `DatabaseRequirementService` identifies MySQL/MariaDB from `PDO::ATTR_SERVER_VERSION` (handling the `5.5.5-` MariaDB prefix and distro suffixes) and checks it against the new `LUMORA_MIN_MYSQL` (5.6.0) and `LUMORA_MIN_MARIADB` (10.0.0) constants. The installer refuses an unsupported server after connecting and before creating tables, shows the detected server on success, and only notes a version it can't parse. Admin → Installation → System Information shows the server with a below-minimum warning; the updater refuses a package whose `version.php` declares a minimum the server can't meet.

### Changed

- **Database requirements are based on real testing.** The suite was run against MySQL 5.6, 5.7, 8.0, 8.4, 9 and MariaDB 10.0, 10.3, 10.4, 10.11, 11.4, 11.8, plus a real installer run on each, so the documented minimums are now MySQL 5.6 / MariaDB 10.0, with MySQL 8.4+ / MariaDB 10.11+ and PHP 8.4+ recommended.

### Fixed

- **Fresh installs fataled at the final step since v1.20.0.** `install/index.php` used `ThemeService` (LG-073) without requiring it, so step 2 ended with "Class ThemeService not found" before `config.php` was written. Upgrades were unaffected.
- **MySQL 5.6 / MariaDB 10.0: "Specified key was too long".** `Migration0001`'s unique `migration` key was `varchar(255)` utf8mb4 (over 767 bytes); now `varchar(191)`.
- **The update backup no longer runs out of memory on large galleries** (the database dump is written in chunks), and **rolling back the database no longer reports a false "no active transaction" failure.**

## v1.21.0 — Released 2026-10-12

### Added

- **LG-075 — Admin sidebar alerts for maintenance mode and available updates.** `AdminAlertService::collect()` builds a typed, permission-aware list of one-line alerts shown above the admin menu on every page: maintenance mode (or an update in progress, or an update that left the gallery offline), a required database update, a new Lumora version, and pending plugin/theme updates. All reads are cache-only. Plugins can extend the list with the new `admin_sidebar_alerts` filter, which uses the same entry shape as Lumora Press. Replaces the inline-styled "!" badge on the Updates menu item. Live-verified on the preview install.

### Changed

- **LG-076 — Visitor Stats admin page opens on the 7-day range (plugin 1.0.1).** Both `days` defaults in `stats.php` changed from 30 to 7; the 7/30/90 tabs and the fixed summary cards are unchanged.

### Fixed

- **Admin → Plugins: the per-row Delete button and the Update button did nothing.** Their inline click handlers were written with unescaped quotes and were cut off by the browser.
- **LG-073 follow-up — tests that Replace delivers the bundled theme.** `UpdaterService::deliverBundledTheme()` was extracted from `stageReplace()` so delivery with `themes/` preserved (and never deleting `themes/default/`) is covered by tests.

## v1.20.0 — Released 2026-09-29

### Added

- **LG-070 — Independent GitHub updates for the bundled plugins.** Coppermine Importer, Visitor Stats, Lumora Press Shortcodes and On-Demand Thumbnails can be updated from Admin → Plugins without a full Lumora update. `build-release.sh` attaches `plugin-{id}-v{version}.zip` + `.sha256` to the release for every plugin whose `plugin.json` version changed (and refuses to build on a changed-but-unbumped plugin or a `plugin.json`/`version.php` mismatch); `GitHubUpdateProvider` exposes them as a `plugins` map inside the cached release check; `PluginUpdateService` runs check → download → verify → apply as AJAX stages (`admin/ajax_plugin_update.php`) under the updater lock, applying with `PluginService::updateFromZip()`. Blocking gates: mandatory SHA-256, release-asset URLs of the configured repository only, matching id and advertised version, strictly newer, `min_lumora` met. Admin → Plugins shows an Update available badge, an Update button, a count and Check for Updates; the Dashboard and Admin → Updates mention pending updates; updates go to the update history and Admin → Logs; `before_plugin_update` / `after_plugin_update` hooks. Also fixed core checksum lookup to use `LumoraGallery-v{version}.zip.sha256` by exact name instead of the first `.sha256` asset. Live-verified against a throwaway GitHub test repo.
- **LG-071 — Independent GitHub updates for the bundled theme.** Themes gained `Version:` / `Requires at least:` header fields (parsed by `lumora_get_theme_meta()`, shown on Admin → Appearance); a theme without `Version:` is unversioned and never offered an update. `build-release.sh` emits `theme-{folder}-v{version}.zip` + `.sha256` when the version changed; `GitHubUpdateProvider` gained a `themes` map and a shared asset download; `ThemeUpdateService` mirrors the plugin flow (`admin/ajax_theme_update.php`, `ThemeService::updateFromZip()`), with the same gates and `before_theme_update` / `after_theme_update` hooks. Live-verified against the test repo (bad checksum and too-new `Requires at least` refused; good package applied, theme settings untouched).
- **LG-072 — On-Demand Thumbnails: skip thumbnail generation during Batch Add.** Two new core extension points — the `admin_batch_add_extra_fields` filter on Batch Add (inputs named `batch_opt[...]` are posted with every chunk) and the `batch_add_generate_thumb` filter in `ThumbnailService::batchAddImage()` (returning exactly `false` skips only the thumbnail); the AJAX response reports `thumbs_skipped`. The plugin (0.3.0) offers Generate all / every other / none, with "every other" using the same natural-sort half `planDeletion()` would remove, gated on the `albums/.htaccess` rule, with a default-mode setting on its settings page. Live-verified on the preview install.

### Changed

- **LG-073 — The bundled theme "default" is now "Lumora Classic" (`themes/lumora-classic/`).** `ThemeService::BUNDLED_THEME` replaces every `'default'` literal; `ThemeRenderer` falls back to the bundled theme, then a leftover `default` folder. Upgrading: `Migration0011_RenameDefaultTheme` (DB version 17) switches the active theme when the new folder is installed; `stageReplace()` delivers the new folder even with themes preserved; `removeObsoleteFiles()` never deletes `themes/default/` (it may hold local edits).

### Removed

- **LG-074 — The Multi-Album Shortcode tool (Lumora Press Shortcodes plugin, now 1.2.0).** The sidebar item, its admin page and `buildMultiAlbumShortcode()` are gone; the per-album/per-image shortcode fields are unchanged. A comma-separated `album_id` can still be typed by hand.

## v1.19.1 — Released 2026-09-25

### Added

- **LG-069 — Admin → Plugins: ZIP install/update and bulk activate/deactivate.** A new plugin can now be installed, or an already-installed one updated, from an uploaded ZIP — mirroring Admin → Appearance's theme ZIP pipeline: the archive must contain a `plugin.json`, a single wrapping top-level folder is flattened automatically, and the destination folder is always the archive's own declared plugin id (an update requires that id to match the plugin being updated). Every plugin row now has a selection checkbox regardless of its enabled state, and the bulk-actions toolbar gained Activate Selected / Deactivate Selected alongside the existing Delete Selected.

### Fixed

- **On-Demand Thumbnails: batch delete / dry run over a large recursive section failed with no notice at all.** Planning the operation walked the entire tree in a single request, which exceeded shared-hosting time/memory limits on large sections (and on hosts that lock those limits, couldn't be raised from within the script). The job is now a breadth-first work queue processed one directory per AJAX call, so no single request does more than one directory's worth of filesystem work; dry run drives the same chunked in-place progress flow as a real delete. "Delete every other" is now the default mode.
- **On-Demand Thumbnails: batch delete couldn't target every top-level folder under `albums/` at once.** Leaving Folder blank now targets `albums/` itself; with **Recursive**, the delete runs across every top-level folder in one pass. A blank folder without Recursive is rejected with a message instead of silently doing nothing.

## v1.19.0 — Released 2026-09-19

### Added

- **LG-066 — Latest, Most Viewed, and Random now paginate instead of showing a single fixed-size page.** All three previously returned only the first `per_page` images gallery-wide with no way to see more; they now use the same pagination control as album/category pages, and each accepts an optional `&cat=N` to scope the listing to a category (and its sub-categories) the same way Most Viewed already did — the "Latest"/"Most Viewed"/"Random" nav links and a category page's "Latest Additions" → **View all** link carry that context forward automatically. Random's page-to-page ordering stays stable via a seeded shuffle carried in the pagination URLs, so paging through it doesn't duplicate or skip images.
- **LG-067 — New Admin → Logs page.** A new, always-on `{PREFIX}admin_log` table (via `LogService`) records login successes/failures and staff account/plugin changes (create/edit/delete, role changes, enable/disable) — previously nowhere visible in the admin UI at all. The Logs page is filterable by event type, username/IP/message search, and date range, with the existing (but likewise never-surfaced) `{PREFIX}config_changes` audit trail and the existing system error/info log shown alongside it as two further read-only tabs. Security/admin events are pruned automatically after a configurable retention window (90 days by default, adjustable on the page itself).
- **LG-068 — On-Demand Thumbnails now has a real Admin settings page.** Previously required manually editing `albums/.htaccess` over SSH/FTP and had a fixed, always-on rate limit. **Admin → On-Demand Thumbnails** can now install/remove the required `albums/.htaccess` rewrite rule for you (additive — never overwrites other content already in that file), turn the per-IP rate limiter on/off and choose its threshold (30/60/120/240 requests per rolling 60 seconds), and run the batch thumbnail-delete tools (delete all / delete every other, optionally recursive, with a dry-run preview) directly from the browser instead of only over SSH. `tools/delete-all-thumbs.sh` and `tools/delete-every-other-thumb.sh` now share their deletion logic with the new settings page via `OnDemandThumbnailService::deleteThumbnails()` rather than duplicating it.

### Fixed

- **LG-064 — The updater's extracted release copy (`cache/.updates/extract/`) was never cleaned up after a successful update.** `UpdaterService`'s Extract stage unpacks the downloaded release into a working directory that Replace then copies from, but nothing removed it afterward — every update left a full extra copy of the release sitting in `cache/.updates/extract/` indefinitely, wasting disk space that accumulates across updates. The Cleanup stage now removes it once the update completes successfully; a failed update leaves it in place for troubleshooting.
- **LG-065 — Maintenance mode could get stuck on after an update, with no error anywhere.** The Cleanup stage's maintenance-mode-disable step silently swallowed any failure writing `gallery_offline` back to `0` and unconditionally reported "Maintenance mode disabled" regardless — a failed write left the gallery offline to every visitor with the update log, update history, and progress UI all claiming success. `UpdaterService` now re-reads the value straight from the database to confirm the disable actually persisted before reporting it, and logs an error when it didn't (also applied to Abort). Admin → Updates now also detects this stuck state directly — offline with no update session running — and offers a **Disable Maintenance Mode Now** button to recover without needing database access.

## v1.18.5 — Released 2026-09-14

### Added

- **LG-061 — New Album Page suggests a title from the picked disk folder.** Clicking a folder in **Folders already on disk** now also fills the Title field (when still empty) with a title guessed from the folder's last path segment — `PromosAndPosters` or `promos_and_posters` both suggest `Promos And Posters`.
- **LG-062 — "Use as Category Cover" button on the Edit Image page.** Alongside the existing **Use as Album Cover** button, an admin/moderator can now also set an image as the cover of the category its album belongs to — `GalleryService::setCategoryCoverFromImage()` mirrors the existing album-cover mechanism.
- **LG-063 — Display Name, separate from the login Username.** Staff accounts now have a public-facing **Display Name**, distinct from the login **Username** — preventive/foundational hardening so a future "who uploaded/posted this" feature never has to expose half of a working login credential to visitors. `{PREFIX}users` gained a `display_name` column (`Migration0009_AddDisplayNameToUsers`, DB version 15, backfilled from `username` for existing accounts). The Admin → Users create/edit forms and Account Management both require a Display Name that differs from the account's Username, for every role except the lowest-privilege one (`UserService::usernameMatchesDisplayName()`); Username itself remains fully admin-editable as before.

### Changed

- PHP 8.5 added to the supported version range (previously 8.2–8.4); the full test suite runs clean with no deprecation warnings on all four versions.

### Fixed

- **Sort bar buttons had no accent styling in the `default` theme.** The album-view sort links (`ThemeRenderer::renderSortControls()`) render as Bootstrap's generic `.btn-outline-secondary`, which the theme never overrode — leaving them Bootstrap's default grey instead of the theme's own accent colour, including for the active/selected sort option. `themes/default/style.css` now styles `.lum-sort-bar .btn-outline-secondary` (and its hover/active states) with the theme's own tokens.
- Thumbnail generation triggered a `Function imagedestroy() is deprecated` warning on PHP 8.5 — the call has had no effect since PHP 8.0 made GD images garbage-collected objects, so it was removed rather than suppressed.

## v1.18.4 — Released 2026-09-11

### Added

- **LG-059 — Multi-Album Shortcode tool for the Lumora Press Shortcodes plugin.** A new **Admin → Multi-Album Shortcode** page (`plugins/lumora-press-shortcodes/admin/multi-album.php`) lets an admin check off any number of albums and get back one combined `[lumora_gallery_album album_id="1,2,3"]` shortcode, instead of typing album IDs by hand — `LumoraPressShortcodesService::buildMultiAlbumShortcode()` builds it. This only works because the companion Lumora Press project's own `[lumora_gallery_album]` shortcode renderer (`GalleryShortcode`/`GalleryQueryService` in that project) was extended in the same session to accept a comma-separated `album_id` list and combine those albums' images into one rendered block — see that project's `LPP-019` for the renderer-side half.
- **LG-060 — Embed Markdown for the frontend lightbox's staff info panel.** The PhotoSwipe lightbox's existing admin/staff-only info panel (`ThemeRenderer::renderLightboxJs()`) — which already showed a direct image URL and an Embed HTML snippet — now also shows an **Embed Markdown** field (`[![alt](thumbnail URL)](full-size URL)`) with its own **Copy Markdown** button, matching the existing Embed HTML field/button pair.

## v1.18.3 — Released 2026-09-11

### Fixed

- **LG-058 — Folder discovery missed subfolders in a directory with a stray file.** `admin/albums.php?action=new`'s "Folders already on disk" scan stopped descending into any directory that directly contained a file, treating it as a leaf album folder — but a directory can hold both a loose file (e.g. an unrelated upload) and real subfolders. `GalleryService::scanAlbumFoldersRecursive()` now skips recursion only for directories already claimed by an existing album, and always walks into unclaimed ones.

### Removed

- **LG-057 — `classic-fansite` bundled theme.** The theme is no longer shipped: `themes/classic-fansite/` has been deleted, and `ThemeService::PROTECTED_THEMES` no longer lists it, leaving `default` as the only bundled (non-deletable) theme. Documentation (`README.md`, `docs/ARCHITECTURE.md`, `docs/THEME_DEVELOPMENT.md`) now references `default` as the sole bundled theme and reference implementation. Custom themes are unaffected.

## v1.18.2 — Released 2026-09-09

### Added

- **LG-056 — Full Backups: Download button.** The Full Backups panel on the
  Updates admin page now has a Download button alongside Restore and
  Delete for each retained backup, streaming the ZIP snapshot (codebase +
  database dump) directly to the browser. New `BackupService::backupFilePath()`
  and a `backup_download` POST action in `admin/update.php`, gated by the
  same Site Configuration permission as the other backup actions. The
  gzip-the-raw-dump idea cross-referenced from Lumora Press's LP-152 doesn't
  apply here since `database.sql` is already embedded inside the same
  `ZipArchive` as the rest of the snapshot.

## v1.18.1 — Released 2026-09-02

### Added

- **LG-053 — Delete Disabled Plugins: bulk and single-row actions.** The
  Plugins admin page can now permanently delete a disabled feature
  plugin's entire folder from disk — a per-row Delete button, plus
  checkbox-based bulk selection with a "Delete Selected" toolbar button,
  matching the Images page's own bulk-selection pattern (select-all
  header checkbox, live selected-count, AJAX endpoint). An enabled plugin
  can never be deleted from either path; anything already gone or
  re-enabled by the time a bulk request lands is silently skipped rather
  than erroring, and the response reports how many were actually deleted
  vs. skipped. New `PluginService::deletePlugin()` (with a path-safety
  guard resolving the plugin's real directory before removing it) and
  `admin/ajax_plugin_delete.php`.

- **LG-054 — Cover Image upload for categories and albums.** The New/Edit
  Category and New/Edit Album admin forms now let you upload a dedicated
  cover image directly, instead of only picking an existing gallery image
  by ID. Uploads are validated the same way other image uploads are
  (allowed extension, dangerous-extension rejection, max upload size,
  real-image check), stored under `covers/categories/` or `covers/albums/`
  with their own generated thumbnail, and previewed on the edit form with
  a one-click "Remove current cover image" checkbox. An uploaded cover
  always takes priority over an ID-picked `thumb_image_id`, which in turn
  still falls back to auto-picking the first image when neither is set —
  existing covers are unaffected. The admin image edit page also gained a
  **"Use as Album Cover"** button — an alternative entry point to the same
  cover feature (`GalleryService::setAlbumCoverFromImage()`) that sets that
  image as its album's cover directly, clearing any uploaded cover image
  on the album first. Deleting a category or album removes its uploaded
  cover files from disk. New `cover_image` column on `categories`/`albums`
  (DB version 14, `Migration0008_AddCoverImageToCategoriesAndAlbums`).

### Fixed

- **LG-055 — The Lumora Press Shortcodes plugin's admin description and
  help text referenced an internal ticket ID (`LPP-015`) directly in
  user-visible UI copy.** Both `plugin.json`'s `description` (shown on the
  admin Plugins list) and the `.form-text` help line under the admin
  shortcode box now describe the companion plugin by name only. A
  codebase-wide audit for ticket IDs leaking into public-facing or admin
  UI strings found no other live instances outside code comments,
  docblocks, and `@since` notes.

## v1.18.0 — Released 2026-08-31

### Added

- **LG-052 — Lumora Press Shortcodes plugin.** A new optional feature
  plugin (`plugins/lumora-press-shortcodes/`, disabled by default) shows
  a ready-to-copy `[lumora_gallery_album album_id="…"]` /
  `[lumora_gallery_album image_id="…"]` shortcode on each album's and
  image's own admin edit page, and the equivalent public-facing display
  on the album page and in the image lightbox's existing "Direct image
  URL" info panel — logged-in users only, the same gate that panel
  already used. Companion to Lumora Press's own `LPP-015` ("Lumora
  Gallery Shortcodes") plugin, which reads Lumora's database read-only
  to render those shortcodes in posts/pages; this plugin only ever
  matters to a site running both projects, and changes nothing when
  disabled.

  Four new hook points were added to core for the plugin to listen on —
  the same "hooks belong in core, logic belongs in the plugin" split
  already established by `lumora-visitor-stats`:
  `admin_album_edit_extra_fields` / `admin_image_edit_extra_fields`
  (filters on the Album/Image admin edit forms, passed the current
  row) and `public_album_info_html` / `public_image_shortcode`
  (the public-facing equivalents — the album page, and a `data-shortcode`
  attribute threaded into the existing PhotoSwipe lightbox JS so the
  "Direct image URL" info panel can show a Shortcode field alongside it).
  New `.lum-shortcode-box`/`.lum-shortcode-*` CSS was added to both
  bundled themes; the per-image lightbox field reuses the existing
  `.lum-lightbox-info-*` classes.

## v1.17.0 — Released 2026-08-28

### Added

- **LG-048 — Expand/Collapse All toggle for admin sidebar (top + bottom).**
  Added two synced toggles — one before Dashboard/Gallery, one after
  Users/Groups — that expand/collapse all three collapsible sections
  (Settings, Maintenance, Users) at once (`admin/includes/admin_helpers.php`).
  `$has_collapsible` gates rendering entirely for a role that sees zero
  collapsible sections. The existing per-section collapse-state `<script>`
  was refactored so each toggle's `apply(isCollapsed)` is stored in a
  `slug -> entry` map instead of being a private closure, letting the new
  Expand/Collapse All buttons drive every section's state through the same
  function individual toggles use, so persistence/sync logic isn't
  duplicated. Both expand-all buttons share one class/data-attribute
  (`[data-nav-expand-all]`, not unique IDs) and a shared `syncExpandAllButtons()`
  keeps their label/icon/`aria-expanded` in sync with each other *and* with
  whatever state manual individual-section clicks leave things in — clicking
  one button, the other button, or all three section toggles by hand all
  converge on the same aggregate label. New `.lum-admin-nav-expand-all` /
  `.lum-admin-nav-expand-toggle` / `.lum-admin-nav-expand-icon` styles in
  `admin/admin.css`, plus mobile-specific tightening (`white-space: nowrap`,
  `min-height: 44px`) since the label wrapped to two lines in the
  horizontal-scroll-strip mobile nav (LG-046) without it.
  **Follow-up fix (same day):** expanding all sections clipped the gallery
  name at the top of the sidebar down to a sliver — `.lum-admin-sidebar` is
  a flex column with `overflow-y: auto`, and `.lum-admin-gallery-name` had
  no `flex-shrink: 0`, so once the nav `<ul>` grew taller than the
  sidebar's own height, flexbox's default shrink behavior squeezed every
  flex child including the gallery name, rather than leaving it full size
  and letting the nav list scroll on its own. Fixed by adding
  `flex-shrink: 0` to `.lum-admin-gallery-name`.

- **LG-050 — Persistent heading above the New Album folder-scan area.**
  Ariane noted that the "Searching for folders on disk…" spinner is easy to
  miss — especially now that LG-049 made scans fast, it can resolve before
  a user's eye even catches it, so the folder-suggestion feature itself
  went unnoticed. Added a small always-visible `📂 Folders already on disk`
  heading (`admin/albums.php`, new `.lum-folder-scan-heading` style in
  `admin/admin.css`) right above the spinner row — unlike the spinner or
  the suggestions/empty-notice below it, this one never hides, so there's
  a constant visual anchor for the feature regardless of how fast the scan
  finishes.

### Security

- **LG-051 — Replaced `lumora_recovery.txt` with an uploadable, self-deleting
  `reset-password.php`.** `admin/forgot_password.php` previously fell back
  to a mail-free password reset by writing the reset URL to
  `lumora_recovery.txt` in the gallery root (`LUMORA_ROOT`, the web doc
  root). That put a live, single-use reset token in a web-reachable
  location with a predictable, undocumented-but-guessable filename: anyone
  who requested it (no login needed to reach the "Forgot Password" form at
  all) and then fetched `https://yoursite/lumora_recovery.txt` directly got
  the reset link before the actual admin did, entirely unauthenticated.
  Related to TODO-security.md #5 (same file, different issue).

  Ported Lumora Guestbook's solution to the identical "mail-free, no-SSH
  admin password reset" problem instead of patching around the doc-root
  placement: a standalone, uploadable **`reset-password.php`** in the
  gallery root, opened directly in a browser with no login required (trust
  model = filesystem/FTP access, identical to `install/index.php`), listing
  every account eligible for recovery — any group holding both User
  Management and Configuration permissions, via the new
  `UserService::getRecoveryAccounts()` (permission-based, not the literal
  `admin` slug — same lookup `forgot_password.php`'s existing recovery
  logic used, now shared rather than duplicated) — that deletes itself
  after a successful reset (with a manual-deletion fallback message if
  `unlink()` fails, e.g. file ownership doesn't match the PHP process
  user). No recovery file, no token sitting in a guessable web-reachable
  path, ever.

  The admin-login rate limiter, previously inlined in `admin/login.php`,
  was extracted to the new `include/services/RateLimitService.php` so both
  `admin/login.php` and `reset-password.php` share one per-IP lockout —
  the same way Guestbook shares its login lockout with its own
  reset-password.php. The admin panel now shows a persistent warning (a
  twin of the existing `install/`-still-present warning) with a one-click
  authenticated delete link (`admin/delete_reset_script.php`) while
  `reset-password.php` is still present, and
  `UpdaterService::stageCleanup()` auto-removes a reappeared
  `reset-password.php` after a successful update the same way it already
  handles a reappeared `install/` directory — release files get copied
  back over the live install on every update, so this file would otherwise
  silently return even after an admin deleted it. No `lumora_recovery.txt`
  was found on the source tree or the local preview install to clean up.

### Fixed

- **LG-049 — Fix: New Album's "No unclaimed folders found" notice silently
  never appeared on big galleries.** Ariane reported that on a gallery with
  hundreds of thousands of images, the New Album page's "Searching for
  folders on disk…" spinner would disappear with neither the
  folder-suggestion list nor the "No unclaimed folders found on disk"
  notice (LG-044) ever appearing — just silence.

  Root cause: `GalleryService::scanAlbumFoldersRecursive()` (backing
  `listAvailableAlbumFolders()`, called by `admin/ajax_list_folders.php`)
  recursed into *every* subdirectory it found unconditionally, including a
  directory it had just confirmed was already a claimed album's leaf
  folder (i.e. one directly containing image files). Recursing into that
  directory meant a `scandir()` + `is_dir()` stat call for every single
  image file inside it, just to confirm there were no subdirectories to
  find — for an album with several thousand images, repeated for every
  claimed album in the gallery, this dwarfed the actual directory-tree
  walk it was meant to be. At real scale this was enough to exceed PHP's
  `max_execution_time`, fatally aborting the request with no valid JSON
  body — a failure mode the frontend's `fetch()` handler already treats as
  silent-by-design (indistinguishable from a genuine network hiccup, per
  its existing comment), so nothing visibly broke; the notice just never
  had a response to read.

  Fix (`include/services/GalleryService.php`): stop recursing into a
  directory once `dirHasDirectFile()` confirms it directly holds a file —
  a leaf album folder has no reason to be walked further. Also added a
  `MAX_SCANNED_DIRS` (5000) hard cap on total directories visited,
  independent of the existing `MAX_AVAILABLE_FOLDERS` (1000) cap on
  results *found* — a gallery where nearly everything is already claimed
  could previously walk unboundedly since `$found` never grew, so the
  found-cap alone never bounded worst-case time.

  Added regression coverage (`PHP Test Suite/Tests/Integration/ListAvailableAlbumFoldersTest.php`,
  4 new tests) asserting the behavioral change directly — a stray
  subdirectory left inside an already-claimed album folder is no longer
  discovered — rather than via a timing threshold, since reproducing the
  original timeout's filesystem scale isn't practical to seed in a fast
  test.

## v1.16.0 — Released 2026-08-20

### Added

- **Mobile-friendly reorder fallback for the Categories/Albums drag-and-drop
  (LG-047).** The Categories tree and the Albums hierarchy view's
  drag-to-reorder both use native HTML5 drag-and-drop, which never fires
  from touch input, making reordering unusable on a phone despite the
  drag handle being visible there. Both pages now show Up/Down buttons
  instead of the drag handle on mobile — they swap a row with its
  immediate sibling within the same group (same parent category / same
  category section) using the same reorder endpoints drag-and-drop already
  posts to, with the first/last item in a group getting a disabled button
  at that end. Reparenting (dragging a category "into" another) remains
  desktop/drag-only.

- **New "feature" plugin architecture with a minimal hook system (LG-045),
  and a Visitor Stats plugin built on it.** Previously the only plugin type
  was the on-demand "importer" (Coppermine, etc.), discovered by
  `admin/migrate.php` and run manually. `HookService` (actions + filters)
  and `PluginService` (discovery, enable/disable, and per-request loading of
  enabled plugins) let a new plugin type — "feature" plugins — extend core
  behaviour by registering hooks in its own `bootstrap.php`, with zero
  patches to core files needed for a plugin to add itself. A new **Admin →
  Plugins** page lists every discovered feature plugin with an Enable/Disable
  toggle; every feature plugin ships disabled by default (opt-in).
  Three extension points exist so far: `lumora_pageview` (fires on every
  public pageview — home, category, album, image), `admin_nav_sections`
  (a plugin can add its own sidebar nav item), and
  `admin_dashboard_widgets_html` (a plugin can add its own Dashboard widget).
  The first plugin built on this — **Visitor Stats** (`plugins/lumora-visitor-stats/`)
  — adds a Jetpack-style traffic overview: a daily pageview trend chart
  (7/30/90-day range), Today/Week/Month/All-Time totals, top images, top
  albums, top referrers, and the existing Who-Is-Online numbers, all on its
  own admin page, plus a compact "Last 7 Days" widget on the Dashboard when
  enabled. It logs pageviews to its own database table (created only when
  the plugin is enabled, never touching core's schema), filters out common
  bot/crawler traffic, and stores only a SHA-256 hash of the visitor's IP
  (never the raw address) and the referring host (never a full URL or query
  string) — pruned automatically after 90 days.

- **Mobile/responsive styling for the admin panel (LG-046).** The admin
  chrome previously had only a bare-minimum mobile treatment (a horizontally
  scrolling sidebar nav). `admin/admin.css` now truncates the topbar brand
  instead of overflowing at narrow widths, gives the mobile nav links and
  the collapsible-section chevrons full 44px touch targets, wraps the
  Updates page's source tabs, collapses the Appearance page's theme card
  grid to one column, and tightens card/stat-card padding and modal margins
  on phones. Most page content (Bootstrap grid columns, `.table-responsive`
  tables, flex-wrap toolbars) was already responsive; this fills in the
  admin-specific components that weren't. Also fixed a pre-existing bug
  where `.lum-admin-layout` never switched to a column flex direction on
  mobile, so the sidebar and main content stayed side-by-side instead of
  stacking — the sidebar's default `align-items: stretch` pulled it to the
  full content height and squeezed main content into a sliver beside it.
  Live-device testing also surfaced that several list tables (Categories,
  Images, Albums, Users, Groups) were too column-heavy to fit a phone
  screen even inside their `.table-responsive` wrapper. Non-essential
  columns (Pos, ID, Dimensions, Size, Views, Added, Category, Folder,
  Email, Last Login, Identifier) now hide below the `md`/`lg` breakpoints
  via Bootstrap's `d-none d-md-table-cell`/`d-none d-lg-table-cell`
  utilities, leaving each table's primary identifying and action columns
  visible without a horizontal scroll on mobile. Hiding columns wasn't
  enough for the two most icon/badge-heavy tables — Images (checkbox,
  thumbnail, title, status badge, 3 action buttons) and Albums (title,
  image count, status badge, 4-5 action buttons) still overflowed a phone
  width even after trimming — so those two now use a new
  `.lum-adm-table-stack` treatment: each row renders as a bordered card
  with its cells stacked vertically (small caption + value) instead of a
  horizontally-scrolling table row. The first version of this still
  overflowed on real data: giving every `<td>` `display: flex` made a
  cell's inner `<div>`s lay out as flex items on one line instead of
  stacking, so an unbroken long filename (real thumbnail filenames run
  30-40+ characters) forced the row wide instead of wrapping. Fixed by
  only applying `display: flex` to label:value cells (`[data-label]`) and
  adding `overflow-wrap: anywhere` as the default for all stacked cells.
  Also clamped a feature plugin's description on the Plugins page
  (`admin/plugins.php`) to 3 lines on mobile — a `plugin.json` description
  can run several sentences, which dwarfed the card's Manage/Disable
  controls on a phone screen. The Users table (`admin/users.php`) had the
  same action-row overflow as Images/Albums (up to 4 buttons — Edit,
  Albums, Enable/Disable, Delete — plus Role and Status badges) even after
  hiding its ID/Email/Last Login columns, so it now uses the same
  `.lum-adm-table-stack` card layout on mobile. The Groups table
  (`admin/groups.php`) also turned out to need it despite having only one
  action button — real group names plus Type/Permissions/Users columns
  still didn't fit — so it's now on the same treatment too. Given two
  guesses in a row turned out wrong, Categories (`admin/categories.php`)
  was converted proactively rather than waiting for another report — all
  five admin list tables now use `.lum-adm-table-stack` on mobile.

## v1.15.1 — Released 2026-08-10

### Added

- **New Album's Folder Path field now shows a notice when the automatic
  on-disk folder search (LG-040) finds no unclaimed folders (LG-044).**
  Previously, once the "Searching for folders on disk…" spinner
  disappeared, a scan that genuinely found zero unclaimed folders left the
  field area silent — no different from a scan that hadn't run at all,
  with no way to tell the two apart. A small "No unclaimed folders found
  on disk" notice now appears in that case. A failed or malformed scan
  (network error, non-JSON response) still stays completely silent as
  before — the field falling back to plain free-text input without any
  error message — since only a genuinely successful, empty-result scan
  warrants telling the admin so.

## v1.15.0 — Released 2026-08-10

### Added

- **New Admin → Appearance page with a visual theme card grid, replacing
  the plain theme dropdown on Configuration (LG-043).** Theme selection
  and the display-related settings (`theme`, `default_color_mode`,
  `category_layout`, `show_powered_by`) previously lived inside
  Configuration's "Appearance" card; they now have their own page,
  `admin/appearance.php`, with its own "Appearance" item under Settings
  in the sidebar. Every installed theme (from `lumora_list_themes()`) is
  shown as a card: a screenshot on top (a file named `preview.*`,
  `thumbnail.*`, or `screenshot.*` in the theme's folder, in that
  priority order, with numbered variants like `screenshot-2.jpg`
  supported and a neutral placeholder shown when none exist), the theme's
  name and author below with an **Active** badge on the current theme,
  and **Activate**/**Preview**/**Details** actions underneath the
  thumbnail. **Details** opens a modal with the theme's full screenshot
  gallery, author, design URI, and folder name. Two new capabilities go
  beyond what Configuration's old theme table offered: **install a theme
  from an uploaded `.zip`** (validated — real ZIP structure, entry-count
  and uncompressed-size caps, unsafe-path/path-traversal rejection, a
  `template.html` present in the archive, a single wrapping top-level
  folder such as a GitHub export auto-flattened, and the destination
  folder name derived from the theme's own declared `Theme Name` header
  where present), and **update an already-installed theme in place** by
  re-uploading a `.zip` for its existing folder name — a deliberate
  divergence from the plain install path, which still hard-rejects a
  name collision — gated behind an explicit "this will overwrite the
  currently-installed files" confirmation, with the upload staged to a
  temp folder and only swapped over the live theme via `rename()` after
  every validation check passes, so a bad upload can never leave a
  half-extracted theme live. Non-active, non-bundled themes also get a
  **Delete** action; the two bundled themes (`default`, `classic-fansite`)
  and whichever theme is currently active can never be deleted. All of
  this new theme-management logic lives in a new
  `include/services/ThemeService.php` service class, following the
  project's established static-service pattern. The unsafe-ZIP-entry-name
  check this reuses (path traversal, absolute paths, backslashes, null
  bytes) is now a single shared `lumora_is_unsafe_zip_entry_name()`
  helper in `include/functions.php`, called by both `ThemeService` and
  `UpdaterService` — previously `UpdaterService` had its own private copy
  of this exact check.

- **Admin → Updates now supports installing from an uploaded ZIP, in
  addition to the existing GitHub-based updater (LG-042).** Previously
  the only way to install a Lumora Gallery release was the "Update Now"
  button against a GitHub-fetched archive — with no option for hosts
  that can't make outbound HTTPS requests to GitHub, and no way to
  install a build that isn't published as a tagged GitHub release. A new
  **📦 Install from Uploaded ZIP** panel lets an administrator upload a
  release ZIP directly; the package is validated (ZIP structure,
  path-traversal/unsafe-entry rejection, entry-count and
  uncompressed-size caps, PHP-version and disk-space checks against the
  package's own `LUMORA_MIN_PHP`/`version.php`) and, once accepted, feeds
  its detected version into the exact same 10-stage
  `preflight → download → verify → backup → maintenance → extract →
  validate → replace → migrate → cleanup` pipeline, automatic update
  backup, and rollback-on-failure behavior the GitHub flow already uses
  — `UpdaterService::acquireLockFromUpload()` stages the uploaded archive
  at the same path a downloaded release would occupy, so every stage
  from Download onward (which skips re-fetching a present archive) runs
  unmodified — `stageDownload()`'s resume check now runs before its
  download-URL requirement rather than after, since an uploaded package
  deliberately has no download URL at all. A new
  `admin/ajax_update_upload.php` endpoint
  (`site_configuration`-gated, CSRF-protected) handles the upload; the
  progress panel, stage list, and stuck-session recovery UI are now
  shared between both update sources rather than only appearing when a
  GitHub release happens to be available.

- **New Album's Folder Path field now shows a "Searching for folders on
  disk…" indicator while the on-disk folder scan (LG-040) is running.**
  On galleries with a large `albums/` tree the scan can take a few
  seconds, and with no feedback the field looked inert during that time.
  A spinner + text placeholder now appears next to the field as soon as
  the page loads and disappears once the scan finishes (success, empty
  result, or failure) — same fetch, same fallback-to-plain-input
  behavior on error, just visible progress in between.

### Changed

- **Opt-in Anonymous Install Ping endpoint moved to its own subdirectory.**
  `InstallPingService::ENDPOINT` now sends to
  `https://coding.unloved-heart.net/lumoragallery/install-tracking-server/ping.php`
  (was `.../lumoragallery/ping.php`) — the receiving service now lives at
  its own `install-tracking-server/` path on that host instead of sitting
  directly at the `lumoragallery` docroot. Purely a server-side deployment
  change; the ping itself (payload, opt-in gating, ~monthly cadence,
  fire-and-forget failure handling) is unaffected.

## v1.14.0 — Released 2026-08-07

### Added

- **Home page "Latest Additions" image count is now configurable (LG-31).**
  Previously hardcoded to 8, which frequently left an incomplete, visually
  stranded last row in the thumbnail grid at common viewport widths (an
  item count that doesn't divide evenly into a row's worth of columns
  always leaves a partial row — an inherent property of a fixed grid, not
  something CSS alone can cleanly fix without making the odd-one-out
  thumbnail a different size than its neighbors, which reads as visually
  inconsistent). Added a new `latest_images_count` config key (Admin →
  Configuration; default `8`, range `0`–`50`, `0` = hide the section) — an
  admin can now pick a count that divides evenly into their own theme's
  typical column count to avoid the sparse row entirely. Mirrors the
  existing `latest_albums_count` setting exactly in behavior and
  validation. The same setting also governs the "Latest Additions" count
  on category pages (LG-041), which had the identical `8` hardcoded
  separately — one setting now covers both.
- **Category pages now show a "Latest Additions" section, including images
  from sub-categories (LG-041).** Browsing into a category (`?cat=N`)
  previously showed only its direct albums and sub-categories, with no
  "what's new in here" signal. A new
  `GalleryService::getLatestImagesInCategorySubtree()` now surfaces the
  most recently added approved images (count governed by
  `latest_images_count`) from that category's own albums *and* every
  descendant sub-category's albums at any depth — an image added three
  levels down still shows up on the top-level category's page, not just
  its immediate parent. Same `approved`/public-album visibility gate as
  every other public image listing; no new permission surface.
- **New Album's Folder Path field now suggests existing unclaimed server
  folders (LG-040).** `admin/albums.php?action=new` previously required
  hand-typing the exact relative path of a folder already uploaded to
  `albums/` (e.g. via FTP) — a typo silently created a new, empty folder
  instead of attaching the album to the one holding the images. The Folder
  Path field now shows a visible, clickable list of on-disk folders under
  `albums/` that aren't yet claimed by any album (click one to fill the
  field), plus a `<datalist>` for typing-based autocomplete, both
  populated via a new `manage_albums`-gated AJAX endpoint,
  `admin/ajax_list_folders.php`, backed by
  `GalleryService::listAvailableAlbumFolders()`. The scan is strictly
  contained to `albums/` (every candidate is `realpath()`-verified against
  the resolved albums root, guarding against a symlink escaping it), skips
  hidden directories, and only offers a folder if it passes the exact same
  `lumora_sanitize_folder()` validation the form submit already enforces.
  Only leaf folders that directly contain at least one file are suggested
  — purely organizational parent folders (e.g. a show/season folder
  holding only subfolders) are walked into but never listed themselves,
  so a gallery with a deep show/season/episode structure doesn't drown
  its handful of real candidates in container-folder noise. Free-typing a
  new path and leaving the field blank (auto-generated numeric folder)
  are both unaffected — the suggestion list is purely additive.
- **Standardized PHPDoc file headers across the entire codebase (LG-039).**
  Every PHP source file now carries a consistent header block —
  `@package`, `@subpackage`, `@author`, `@copyright`, `@license`, `@link`,
  `@source`, and `@since` — placed after `declare(strict_types=1);`, to
  improve IDE support and documentation generation. `@since` reflects each
  file's actual version of introduction per the changelog/history record
  rather than a blanket default. Legacy forwarding-wrapper files
  (`include/template.php`, `include/thumb.php`) are now marked
  `@deprecated`, pointing readers to `ThemeRenderer::`/`ThumbnailService::`.
  `@see` cross-references to related classes were added to 28 files with a
  genuine, verified relationship — the service layer, migrations, and the
  three legacy wrapper files — rather than every file indiscriminately.

### Fixed

- **`?view=most_viewed&cat=N` returned nothing for a category with only
  sub-categories and no albums of its own (LG-33 gap).**
  `GalleryService::getMostViewedImages()`'s category scoping matched
  `a.category_id = ?` exactly, so a purely organizational parent category
  (e.g. a show's top-level category holding only "Season 1"/"Season
  2"/etc. sub-categories, with every actual album living in those, not in
  the parent) always showed "No images to display" — even though its
  sub-categories were full of heavily-viewed images. It now scopes to the
  category's full descendant subtree at any depth, via the same
  `getCategorySubtreeIds()` helper LG-041 added, matching how "Latest
  Additions" already behaves on category pages.
- **classic-fansite's "Most Viewed" nav link never carried album/category
  context forward (LG-33 gap).** LG-33 made `ThemeRenderer::renderNav()`
  scope the "Most Viewed" link to the current album/category via a
  `{NAVIGATION}` template token — but classic-fansite's `template.html`
  had its own hardcoded nav markup (`<a class="fs-nav-link">...`) with no
  `{NAVIGATION}` token to plug into, so `?view=most_viewed&cat=`/`&album=`
  never appeared there; only the `default` theme ever benefited from
  LG-33. classic-fansite's nav now renders via `{NAVIGATION}` like the
  default theme does, with new CSS making the token's markup look
  identical to the previous hardcoded chips — no visual change, only the
  underlying link logic is now shared with the default theme instead of
  duplicated and out of sync.

---

## v1.13.0 — Released 2026-08-04

### Added

- **Curated Release ZIP for GitHub Updates (LG-36).** In-dashboard updates now
  download a curated `LumoraGallery-v{version}.zip` release asset instead of
  GitHub's raw tag archive, when one is available — the raw archive included
  `.git*` files and other repo-internal content that shouldn't reach an end
  user's install. `GitHubUpdateProvider::mapRelease()` searches release
  assets for the curated ZIP via a new `findAssetUrl()` helper and falls back
  to the original `buildArchiveUrl()` behavior when no curated asset exists,
  so releases cut before this feature keep working. Fixed a latent bug in
  `parseChecksumAsset()`'s multi-entry checksum matching along the way: it
  searched for the substring `lumora-v{version}`, not present in the new
  `LumoraGallery-v{version}.zip` filename. New `scripts/build-release.sh`
  packaging script assembles the ZIP from `LumoraGallery/` (excluding
  `.git*`, root `config.php`, OS/editor cruft, and `albums/`/`cache/`
  contents while preserving the `cache/.updates/` security stub files) and
  writes it plus a `.sha256` checksum to `Releases/`, refusing to overwrite
  an existing build for a version.
- **In-dashboard updates now remove obsolete files after a successful
  Replace stage (LG-37).** A durable manifest
  (`cache/.updates/file-manifest.json`) records every file installed by the
  last successful Replace stage; `UpdaterService::removeObsoleteFiles()`
  diffs it against the new release's file listing and deletes anything no
  longer present, once copying finishes. A hardcoded `ALWAYS_PROTECTED` list
  (`config.php`, `albums/`, `cache/`) is checked independently of the
  stage's own `$preserve` array so user content and config can never be
  swept up regardless of manifest history; the very first update after this
  ships is a safe no-op since there's no prior manifest to diff against.
- **Bulk Rename for images within an album (LG-26).** The Image Manager's
  per-album bulk-select toolbar gains a "✏️ Rename Selected" button leading
  to a three-step server-side flow (`admin/rename.php`): pattern form
  (Prefix/Suffix/Base with `{name}`/`{num}` tokens) → preview (flags
  duplicate/colliding targets) → apply. Renames both the original file and
  its thumbnail via a two-phase temp-name swap so permuting existing
  filenames can never collide mid-operation, rolling back fully on any
  failure. Restricted to full `manage_images` permission holders.

### Changed

- **Clarified the naming and scope of the two update-related backups in the
  admin Updates page (LG-35).** The automatic, per-update backup is now
  consistently called the **update backup**; the manual, on-demand ZIP
  backup is now the **full backup** (card renamed from "Backups" to "Full
  Backups"). Both explain how they differ in scope. Wording/labelling only,
  no behavioural change.
- **Script homepage, GitHub repository, and install-ping URLs standardised
  to match sister script Lumora Press (LG-38).** The "Powered by" footer
  link and README Repository link now point at
  `https://coding.unloved-heart.net/scripts/lumoragallery`.
  `GitHubUpdateProvider`'s default repository is now
  `intothisshadow/LumoraGallery`. The opt-in Anonymous Install Ping now
  sends to `https://coding.unloved-heart.net/lumoragallery/ping.php`.
- **PhotoSwipe lightbox now leaves a 5% margin around large images** instead
  of filling the viewport edge-to-edge.

---

## v1.12.0 — Released 2026-07-23

### Added

- **LiteSpeed/OpenLiteSpeed support** (LG-033): new `ServerEnvironmentService::detect()`
  identifies the current web server plus HTTP/2, HTTP/3, Brotli, and active-LSCache
  capabilities, shown on the admin Installation page's System Information panel. New
  `CacheHeaderService` manages two independent, additive `.htaccess` blocks: standard
  browser cache-control headers for static assets (long-lived immutable caching for
  images/thumbnails/fonts, a shorter window for CSS/JS — Apache/LiteSpeed compatible),
  and a separate opt-in LSCache page-caching block (`CacheEnable`/configurable `TTL`) for
  hosts without server-level cache configuration access (e.g. some DirectAdmin setups).
  A new opt-in `litespeed_cache_purge` config toggle (Admin → Configuration →
  Performance) sends an `X-LiteSpeed-Purge` header after any admin content change,
  wired once for every admin-panel POST request rather than at each individual
  mutation call site. Follow-up fixes found via live testing: public pages now start a
  PHP session lazily (only for admin requests or requests already carrying a session
  cookie) via new `lumora_ensure_session()`, since the previous unconditional
  `session_start()` sent `Cache-Control: no-store` on every response and defeated all
  caching regardless of the purge toggle; new `admin/.htaccess` (`CacheLookup off`)
  adds explicit LSCache exclusion for the admin panel as defense-in-depth.
- **`?view=most_viewed` now respects the current album or category context** (LG-33):
  `GalleryService::getMostViewedImages()` gained optional `$album_id`/`$cat_id`
  filters; the "Most Viewed" nav link and page heading now reflect whichever album or
  category is currently being browsed instead of always showing the gallery-wide list.
- **Admin sidebar reorganized into Gallery/Settings/Maintenance/Users sections**
  (LG-32), with Settings/Maintenance/Users collapsible — toggle button with a rotating
  chevron indicator, state persisted per-browser via `localStorage`, and the section
  containing the current page always auto-expanding regardless of stored state.
- **Admin → Updates page redesigned to align with FanUpdate Redux** (TODO #10):
  consolidated Installed/Status/Source metadata grid, an interactive Latest Release
  card (stability badge, Markdown-rendered release notes, checksum verification,
  re-download action), a Backups panel (create/restore/delete ZIP snapshots, up to 3
  retained), a System Status table, and an Update Settings form (release channel,
  automatic-check toggle/frequency, optional GitHub token).
- **Theme preview (`?theme=`) now persists across category and album navigation**
  (TODO #9): every internal category/album/nav/pagination link now carries the
  `theme` query parameter forward for the rest of the preview session.

### Fixed

- **Configuration page's "Save Settings" button moved out of "Upload & Image Limits"**
  (LG-34) into its own clearly-labeled, distinctly-styled card, so it no longer reads
  as scoped to just that one section despite always having saved the whole page.
- **Dead forwarding wrappers removed from `include/template.php`**
  (`lumora_custom_header()`/`lumora_custom_footer()`) — leftover from the Custom HTML
  removal below; would have fatally errored if ever called.
- **Classic Fansite theme: section titles unreadable against their background bar** —
  a CSS specificity conflict between `.lum-section-title` and the theme's own heading
  rule was silently overriding the intended light text colour.

### Removed

- **"Custom HTML (optional)" config feature** (Custom Header/Footer File Path,
  `{CUSTOM_HEADER}`/`{CUSTOM_FOOTER}` template tokens) — theme authors now edit
  `template.html` directly, which every existing custom theme already did in practice.

---

## v1.11.0 — Released 2026-07-13

### Changed

- **Update check now goes through the GitHub Releases provider exclusively** (TODO #12): `UpdateService` previously queried its own separate, hardcoded JSON endpoint (`coding.unloved-heart.net/lumora/update.json`), entirely independent of the `GitHubUpdateProvider`/`AbstractUpdateProvider` abstraction the in-dashboard updater already used for download URLs and checksums — two sources of truth that could disagree. `UpdateService::fetch()` now delegates to `AbstractUpdateProvider::createFromConfig()`, so release discovery, download URL, and checksum verification all come from one GitHub-backed source; the old endpoint dependency was removed entirely. `AbstractUpdateProvider` gained `getSourceLabel()` so the admin Updates page shows the release source (e.g. "GitHub Releases (owner/repo)") in place of the retired endpoint URL.
- **Update confirmation checkbox on `admin/update.php` made visually prominent** (TODO #24): now sits inside a bordered, tinted callout box with a larger checkbox, bold label, and warning icon, so it's far less likely to be overlooked before an update replaces application files. Checkbox id, label association, and the JS gating "Update Now" on it are unchanged.
- **`admin/config.php` reorganised into clearly separated sections** (TODO #25): each former sub-heading (plus a new "Basic Information" heading) is now its own card with a prominent heading and inline SVG icon, matching `admin/tools.php`/`admin/installation.php`. All field names, ids, validation attributes, and the single shared form submission are unchanged — layout-only.

### Added

- **Admin-only theme preview via URL** (TODO #29): a logged-in administrator can append `?theme=folder-name` to the public gallery URL to render any installed theme for that request only, without changing the site's configured theme or affecting other visitors. An invalid/unknown theme name falls back to the real active theme with an admin-only notice; a valid preview shows an admin-only banner reminding them it's temporary. Admin → Configuration's Themes table gained a **Preview** column/button per theme.
- **Copyable image info box in the frontend lightbox, Admin/Staff only** (TODO #28): logged-in staff see an extra PhotoSwipe toolbar button opening a panel with the image's direct URL and a ready-to-paste embed snippet, plus a one-click Copy HTML button with a "Copied!" confirmation.
- **Drag-and-drop reordering for categories and albums in the admin panel** (TODO #23): `admin/categories.php`'s hierarchy tree and `admin/albums.php`'s hierarchy view can be dragged to reorder; categories can additionally be dragged onto another category to reparent (guarded against moving into a descendant). New `GalleryService::reorderCategories()`/`reorderAlbums()` and two new AJAX endpoints back this, with saving/error toast feedback.
- **Opt-in anonymous install ping** (TODO #27): a new, off-by-default Privacy section in Admin → Configuration sends a minimal anonymous ping (install UUID, Lumora version, PHP version — nothing else) roughly once a month, fully independent of the update-check request, failing silently on any network error.

### Fixed

- **Dark mode: accent colour used as link/border text failed WCAG AA contrast** in both built-in themes (TODO #16): both themes now have separate `--*-accent-ink`/`--*-accent-ink-hover` tokens for foreground (text/link/border) use, WCAG AA-verified (5.8:1–7.3:1) against dark surfaces, while filled backgrounds keep the original accent unchanged.
- **Dark mode: no visible keyboard focus outline** in either built-in theme (TODO #16): added a theme-aware `:focus-visible` outline (adaptive per colour mode), plus a fixed light-coloured outline for the always-dark navbar/footer.
- **Category dropdown in the album creation/edit form displayed categories in the wrong hierarchical order** (TODO #15): `GalleryService::getAllCategoriesTreeOrdered()` now walks the category tree depth-first from the root so every child appears immediately after its own parent at the correct indent level, at any nesting depth. Both `admin/albums.php`'s Category dropdown and `admin/categories.php`'s Parent Category dropdown now use this instead of the flat, unordered list.

---

## v1.10.0 — Released 2026-07-08

### Added

- **User Group Management** (TODO #21): Roles are now dynamic permission
  groups instead of a fixed admin/moderator/contributor ENUM. New
  `{PREFIX}groups` / `{PREFIX}group_permissions` tables (Migration0007, DB
  version 13) back a new `GroupService` (`getAllGroups()`, `getGroup()`,
  `getGroupBySlug()`, `groupExists()`, `getGroupPermissions()`,
  `groupHasPermission()`, `createGroup()`, `renameGroup()`,
  `updateGroupPermissions()`, `deleteGroup()`). The three system groups
  (admin, moderator, contributor) are seeded with the exact permission sets
  previously hardcoded in `UserService::ROLE_PERMISSIONS`, so no
  installation sees a behavioural change until an administrator deliberately
  edits a group. New admin page `admin/groups.php` (gated on
  `user_management`) lists every group with permission/user counts and
  supports create/rename/edit-permissions/delete, with safeguards: system
  groups can never be deleted, a group with active members can't be deleted
  until they're reassigned, and the `admin` system group can never lose
  `user_management`/`site_configuration`.

- **Per-Image Ownership Enforcement** (TODO #19): The `edit_own_images`
  permission (contributor role) is now enforced at the row level, not just
  the page level. New `uploaded_by` column on `{PREFIX}images`
  (Migration0006, DB version 12), backfilled to the primary administrator
  for all pre-existing images. New `GalleryService::imageBelongsToUser()`
  and `lumora_require_image_access()` are the single source of truth,
  applied throughout `admin/images.php` and its AJAX handlers (bulk
  handlers check ownership per-ID rather than gating the whole request).
  `ThumbnailService::batchAddImage()` now records the uploading user
  automatically.

- **Contributor Album Assignments** (TODO #18): Implements the
  `manage_assigned_albums` permission that was previously defined but
  unused. New `{PREFIX}album_assignments` table (Migration0005, DB version
  11) and `AlbumAssignmentService` (`assignAlbum()`, `unassignAlbum()`,
  `setAssignedAlbums()`, `userCanAccessAlbum()` as the single source of
  truth, plus cascade-cleanup on user/album delete). `admin/albums.php` now
  serves a scoped "assigned albums" view for contributors (no create/
  delete/category-reassignment); new page `admin/user_albums.php` lets an
  admin/moderator assign albums via a filterable checklist.

- **User Management — page-level access enforcement** (TODO #2): Moderator
  and contributor accounts can now log in to the admin panel (previously
  admin-only). New `lumora_require_login()`, `lumora_require_permission()`,
  `lumora_require_any_permission()` helpers in `include/auth.php` enforce
  page-level access via the existing role→permission mapping; every admin
  page and its AJAX handlers now gate on the specific permission that
  matches its function instead of a blanket admin-only check. The sidebar
  nav and dashboard Quick Links now hide items the current role can't use.
  Remember-me now works for all three roles.

- **Optional theme/plugin replacement during core upgrade** (TODO #5): Two
  unchecked checkboxes in the Install Update confirmation area (one for
  plugins, one for themes) let an administrator opt in to replacing
  existing customisations with the versions bundled in a release, without
  ever touching the persistent `update_preserve_themes`/`update_preserve_plugins`
  config values — the choice is per-update only.

- **Dark mode support** (TODO #6): Full light/dark/auto colour-scheme
  support for both the public gallery and admin panel, via Bootstrap 5.3's
  `data-bs-theme` plus a `--lum-*`/`--fs-*` CSS custom-property layer. An
  inline pre-CSS `<script>` prevents flash-of-wrong-theme. Preference
  cycles Auto→Dark→Light via a toggle button; stored in `localStorage`,
  additionally synced to a new `{PREFIX}users.color_mode` column
  (Migration0004, DB version 10) for logged-in staff so it follows them
  across devices. New **Default Colour Mode** admin setting for first-time
  visitors. All four custom themes received additive dark-mode overrides.
  Also added `color-scheme: light dark` support so native browser UI
  (scrollbars, form chrome) matches the active theme.

- **Coppermine importer now assigns image ownership** (TODO #20): every
  imported image gets a real `uploaded_by` value instead of `0`. The import
  wizard defaults to the running administrator, with an "Assign imported
  images to" dropdown to choose a different existing Lumora user.
  Per-original-uploader mapping (via a future Coppermine user import)
  remains out of scope.

### Changed

- **Album/category create, edit, delete moved into `GalleryService`**: this
  logic previously lived inline in `admin/albums.php`/`admin/categories.php`
  — the one place in the admin panel that didn't follow the project's
  service-layer convention. Six new methods now own every validation rule;
  the pages only handle permission checks, CSRF, request parsing, and
  redirects. Purely an internal refactor — no behavioural change.

- **Core themes expanded for full custom styling** (TODO #17): both bundled
  theme stylesheets reorganised under named section banners so every
  public-facing component can be restyled from CSS alone. New CSS-only
  hooks added for components without a page yet (forms, tables, alerts,
  panels, badges, a hover-overlay utility, a loading spinner, print
  styles). No visual output changed and no PHP templates were touched.

- **Bulk image move now scoped to a contributor's assigned albums** (TODO
  #22): the "Move Selected" target dropdown in `admin/images.php` is now
  filtered to the contributor's assigned albums (mirroring the existing
  batch-add scoping), with server-side re-validation in
  `admin/ajax_image_move.php` so the restriction can't be bypassed by
  editing the request directly.

### Documentation

- **New theme development guide** (`docs/THEME_DEVELOPMENT.md`): documents
  the full dark-mode architecture, a minimal dark-mode-ready theme example,
  an accessibility checklist, and recipes for colour-mode transitions,
  theme-aware logos, and print styles.

### Security

11 findings from a full codebase security & code quality audit, all fixed
this release (see `TODO-security.md` for the complete write-up of each):

1. **Private albums are now actually access-controlled** — a "Private"
   album previously remained fully viewable to anyone who guessed/
   enumerated its numeric ID; `getAlbum()` gained a `$public_only`
   parameter and now 404s for non-staff, same as a nonexistent album.
2. **`view_updates` no longer allows performing updates** — the endpoint
   that downloads/extracts/migrates/rolls back updates now requires
   `site_configuration`, matching the equivalent migration endpoint.
3. **Open redirect fixed on login** — new `lumora_safe_redirect_target()`
   rejects protocol-relative `redirect` values like `//evil.com`.
4. **Installer `?force=1` reinstall now requires authentication** —
   previously bypassed the "already installed" guard with nothing but an
   unauthenticated query parameter.
5. **Password recovery no longer hardcoded to `role = 'admin'`** — now
   resolves by permission via `GroupService`, so recovery keeps working
   even after the administrator's account moves to a custom group.
6. **Login rate limiter TOCTOU race closed** — replaced separate
   unlocked-read/write with one exclusive `flock()` across the whole
   read-prune-decide-write cycle.
7. **Album-assignment eligibility generalised beyond the `'contributor'`
   slug** — now checks the `manage_assigned_albums` permission via
   `GroupService` rather than a literal role name.
8. **Removed dead `@`-suppressed code block** in `admin/migrate.php`.
9. **Coppermine importer's table prefix is now sanitised** before SQL
   interpolation, matching the core installer's own validation.
10. **Coppermine config-detector AJAX no longer leaks exception
    internals** to the client — logs full details server-side instead.
11. **Config import now enforces the same validation as manual save** — a
    new `LumoraConfig::sanitizeValue()` closes a gap where a hand-edited
    export file could store an out-of-range config value.

### Fixed

- **`LUMORA_DB_VERSION` was stale at `9`** despite the schema having
  reached version 13 — the constant was never incremented across
  Migrations 0004–0007. Misreported in `InstallationService::exportSettings()`'s
  diagnostic snapshot; bumped to `13` to match reality.
- **`GalleryService::getImageNeighbours()` was broken for every call, on
  any sort order** — its query had no table alias while every sort branch
  referenced one. Found only once the full test suite was actually run to
  completion for the first time.
- **`LumoraDB` transactions are now nesting-safe**, including surviving a
  DDL statement's implicit commit mid-transaction without throwing.
- **Coppermine config parser silently failed on double-quoted array
  keys** — a real Coppermine config using `$CONFIG["key"]` syntax would be
  rejected outright despite being valid.
- **`lumora_sanitize_folder()` hardened** against a disallowed character
  (e.g. a null byte) fusing two path segments together in a way that could
  slip a `..` substring past the traversal filter.
- **`Migration0003` no longer unconditionally re-narrows `users.role` to a
  fixed ENUM** on an already-upgraded install, which would have rejected or
  truncated custom group slugs.

---

## v1.9.2 — Released 2026-06-29

### Added

- [x] **Hierarchy tree view in Album Manager** (`admin/albums.php`, `GalleryService.php`, `admin/admin.css`): Albums page opens in a hierarchy view by default. Albums grouped under their category; subcategories indented with `└ ` connector glyph and 20 px depth steps. Uncategorized albums in a dedicated *(No Category)* section. Category section headers show direct-album badge. Built from two queries (`getAllCategoriesWithCounts`, `getAllAdminAlbumsGrouped`); ref-array cycle guard prevents infinite recursion on corrupt `parent_id` values. Falls back to flat paginated table when search or category filter is active (✕ Clear returns to hierarchy mode). New `render_album_row()` and `render_album_tree()` helper functions added.

- [x] **Hierarchy tree view in Category Manager** (`admin/categories.php`, `GalleryService.php`, `admin/admin.css`): Categories page displays full parent/child tree instead of flat paginated list. Root categories at top level; children indented with `└ ` connector glyph (20 px per depth level). Each row shows name, direct-album badge, position, and Edit/Delete buttons. *(N ↳)* subcategory indicator shown alongside names with direct children. Built from single `getAllCategoriesWithCounts()` query; same data drives both tree view and parent dropdown. Cycle guard in `render_category_tree_rows()`. Pagination removed from list view.

- [x] **Album name search in Album Manager** (`admin/albums.php`, `GalleryService.php`): Search field above the album list. Case-insensitive partial match via parameterized `LIKE` query on `a.title`. Summary line shows match count and term when active. ✕ Clear button resets the list. Search preserved in pagination links and per-page selector. Friendly "no albums" message when no results. `countAdminAlbums` and `getAdminAlbums` extended with optional `$search` parameter.

- [x] **Album description styling** (`album.php`, `themes/default/style.css`, `themes/classic-fansite/style.css`): Album descriptions on album pages now rendered with `lum-album-desc` class — left accent border, subtle background tint, padded text, relaxed line-height in both bundled themes.

- [x] **Category description styling** (`index.php`, `themes/default/style.css`, `themes/classic-fansite/style.css`): Category descriptions on category pages now rendered with `lum-cat-desc` class — left accent border, subtle background tint, padded text, relaxed line-height in both bundled themes, matching the `.lum-album-desc` pattern.

### Fixed

- [x] **Album card descriptions no longer cut off** (`themes/default/style.css`, `themes/classic-fansite/style.css`): The `.lum-card-desc` rule previously applied `-webkit-line-clamp: 2`, truncating album and category descriptions in the card grid to two lines. Clamp removed so full description is always visible.

- [x] **Album card descriptions now styled** (`include/services/ThemeRenderer.php`): Album descriptions in the card grid were rendered with plain Bootstrap utility classes producing unstyled grey text. Renderer now picks correct semantic class per item type: `.lum-album-desc` for album cards, `.lum-cat-desc` for category cards — both receive the left-border, background-tint, and padding styling applied elsewhere.

### Changed

- [x] **Albums shown before sub-categories on category pages** (`index.php`): Within a category, albums now listed first, followed by sub-categories.

- [x] **Admin sidebar: Users link moved after Account** (`admin/includes/admin_helpers.php`): Users item now appears at the bottom of the sidebar navigation, after Account, grouping user-management separately from the main gallery workflow items.

- [x] **Coppermine Importer version corrected to v1.3.0**: Plugin files (`version.php`, `plugin.json`) had already been bumped to v1.3.0 in code; all documentation references updated from v1.2.0 to v1.3.0 to match.

- [x] **CHANGELOG.md structural repair**: v1.9.0 entries for Staff Account Management, Auto-delete install/ (UpdaterService), and Coppermine auto-detect were left without a `### Added` section header. Header restored.

---

## v1.9.1 — Released 2026-06-28

### Fixed

- [x] **Bug #1 — Select All checkbox in Image Manager** (TODO #15 Bug 1): The "Select All" button in `admin/images.php` did nothing when clicked — no error, no response. Root cause chain: (1) Event listeners registered via `addEventListener` / `DOMContentLoaded` were silently dropped. Rewritten as globally-defined functions (`lumSelAll`, `lumUpdCount`, `lumBulkDelete`, `lumBulkMove`, `lumSingleDelete`, `lumRethumb`) called via inline `onclick`/`onchange` attributes. (2) A `\n` escape sequence inside a PHP heredoc is a literal newline; the `confirm()` string in `lumBulkDelete` contained `'...files?\n\nThis cannot be undone.'`, producing an unconditional JS `SyntaxError` that prevented the entire `<script>` block from parsing — fixed by doubling to `\\n`. (3) The per-row delete confirmation message was passed via `json_encode()` into a double-quoted HTML `onclick` attribute; `json_encode()`’s surrounding double-quotes terminated the attribute prematurely — fixed by storing the message in a `data-confirm` attribute (HTML-escaped with `h()`) and reading it back via `this.dataset.confirm`.

- [x] **Bug #2 — Auto-delete `install/` directory** (TODO #15 Bug 2): `ins_delete_installer()` in `install/index.php` returned `false` on the first `unlink()` failure and stopped trying, leaving the directory intact when FTP-uploaded files are owned by a different user than the PHP process. Fix: (1) `@chmod($file, 0666)` before each `@unlink()` to handle restrictive file permissions; (2) all files attempted regardless of individual failures; (3) hidden files covered by a second `'.*'` glob pass; (4) security fallback — if the directory still exists after deletion, `index.php` is overwritten with `header('Location: ../'); exit` so the installer is inaccessible even when PHP cannot remove the file. The completion page message was updated to explain this fallback. `UpdaterService::stageCleanup()` also improved with an `is_writable()` pre-check and specific failure logging.

- [x] **Bug #3 — `ℹ` icon in `update.php`** (TODO #15 Bug 3): The plain text character `ℹ` (U+2139) in the "About Updates" heading was replaced with `ℹ️` (U+2139 + U+FE0F variation selector), rendering as a colour emoji consistent with all other section headings on the page.

### Changed

- [x] **Theme CSS standardised to `style.css`** (TODO #14): Renamed `lumora.css` → `style.css` (default theme) and `fansite.css` → `style.css` (classic-fansite theme). Both `template.html` files updated; block-comment filename annotations updated; `custom.css` untouched. `themes/classic-fansite/README.md` and root `README.md` updated throughout. `lumora_theme_primary_stylesheet()` required no change — it discovers the primary stylesheet dynamically from `template.html`.

- [x] **Test suite relocated outside repository** (TODO #13 Directory Location): Moved `tests/`, `composer.json`, and `phpunit.xml` from `Lumora/tests/` (inside the git repo) to the workspace root (`../tests/` relative to the repo), keeping tests out of the gallery source tree. `tests/bootstrap.php` updated: `LUMORA_ROOT` now resolves to `dirname(__DIR__) . '/Lumora/'`. `phpunit.xml` source paths updated to `Lumora/include` and `Lumora/plugins`. `.github/workflows/tests.yml` simplified to PHP syntax validation only (PHPUnit tests cannot run in CI when the test suite lives outside the repository).

---

## v1.9.0 — Released 2026-06-25

### Security

- [x] **Security Audit Remediation** (TODO item 13): Full code review of 57 files against a 2026-06-25 static-analysis scan (117 Critical + 291 High reported; majority confirmed scanner false positives). Genuine confirmed issues resolved:
  - **SQL identifier escaping** (`include/services/UpdaterService.php`): `dumpDatabase()` applies `str_replace('`', '``', $table)` before interpolating table names into `SHOW CREATE TABLE`, `SELECT *`, and `INSERT INTO` queries.
  - **ZipArchive path traversal** (`include/services/UpdaterService.php`): `stageExtract()` adds null-byte pre-check and a post-extraction `realpath()` scan verifying every extracted path resolves within the canonical extraction directory; cleans up and aborts on any escape.
  - **File upload double-extension bypass** (`include/services/ThumbnailService.php`): `isAllowedImage()` rejects filenames where any dot-separated segment matches a server-executable extension (`php`, `php3`–`php7`, `phtml`, `phar`, `shtml`); `scanNewImages()` updated to call `isAllowedImage()` consistently.
  - **GD image dimension bomb** (`include/services/ThumbnailService.php`): `thumbGd()` validates source dimensions from `getimagesize()` before calling any `imagecreatefrom*()` function; rejects images exceeding 50 MP total or 15 000 px per axis.
  - **Login rate limiting** (`admin/login.php`): IP-based brute-force protection via `cache/.login_ratelimit.json` — 5-failure/15-minute sliding window; 1-second per-failure `usleep()` delay; 2-second delay + form and submit button disabled client-side on lockout; IP record cleared on successful authentication.
  - **Password-change timing hardening** (`admin/account.php`): `usleep(500_000)` added on `password_verify()` failure in the password-change handler.
  - All remaining audit findings confirmed as scanner false positives (scanner fired on `require_once`, `echo json_encode()`, `lumora_int()`-guarded reads, and the CSRF-check lines themselves); documented in Phase A of the audit item.

### Added

- [x] **Admin Tool: Installation Settings** (TODO item 2): `admin/installation.php` allows administrators to update Lumora's installation configuration after moving to a new domain, subdirectory, or server — no manual `config.php` editing or raw SQL required. New `InstallationService` (`include/services/InstallationService.php`) provides `detectEnvironment()` (live protocol/host/path detection with reverse-proxy header support), `getStoredConfig()`, `detectChanges()` (stored vs. detected mismatch list), `validateUrl()`, `applySettings()` (validated write + audit log + cache clear, requires password re-auth), `clearCaches()` (opcache + LumoraConfig), `runHealthCheck()` (9 checks: DB connectivity, albums dir, cache dir, config.php, site URL, PHP version, image processor, PDO MySQL, ZipArchive), `logConfigChange()`, `getRecentChanges()`, and `exportSettings()` (JSON snapshot, DB password excluded). Page sections: Current Installation Information, Auto-Detected Changes (shown only on mismatch), Migration Helpers accordion (domain change, subdirectory change, HTTPS enablement, full server migration), Update Installation Settings form (password re-auth required, live change-preview), AJAX Health Check panel, Configuration Change Log (last 15 entries). `{PREFIX}config_changes` audit table added via `Migration0002_CreateConfigChangesTable` (`LUMORA_DB_VERSION` bumped from 7 to 8). `InstallationService` loaded in `bootstrap.php` step 7. Installation (🖥️) nav item added to sidebar.

- [x] **Dashboard Update System — Phase 2** (TODO item 12): In-dashboard update installer. 10-stage AJAX workflow: `preflight → download → verify → backup → maintenance → extract → validate → replace → migrate → cleanup`. `AbstractUpdateProvider` (provider interface with `fetchMetadata()`, `buildArchiveUrl()`, `getName()`, static `createFromConfig()` factory), `GitHubUpdateProvider` (GitHub Releases API — maps tag name, date, release notes, SHA-256 from release assets, configurable via `update_github_repo` config key), `UpdaterService` (JSON lock file at `cache/.updates/lock.json` persists state across AJAX calls; per-stage `set_time_limit(180)`; streaming download with 120 s timeout; SHA-256 verification; `config.php` + full DB dump backup in 100-row chunks; path-traversal-safe ZipArchive extraction with pre-extraction string check + post-extraction `realpath()` scan; file replacement preserving `config.php`/`albums/`/`cache/` and optionally `themes/`+`plugins/`; `SchemaService::runPendingMigrations()` after replace; `rollback()` restoring config + DB backup; `forceAbort()` for stuck sessions; append-only log + last-10-attempt JSON history). `admin/ajax_update_perform.php` AJAX endpoint (actions: `run_stage`, `rollback`, `abort`). `admin/update.php` extended with ⬆ Install Update card (confirmation checkbox, PHP compatibility warning, 10-row stage progress list with ⊙/⟳/✓/✗ icons, scrollable detail log, Rollback/Abort buttons on failure) and 📋 Update History table. `human_time_diff()` helper added to `include/functions.php`. `bootstrap.php` updated to require the three new service files. New config keys: `update_provider_type` (`github`), `update_github_repo` (`intothisshadow/Lumora`), `update_preserve_themes` (`1`), `update_preserve_plugins` (`1`), `update_history` (JSON array).

- [x] **Staff Account Management — User Management UI** (TODO item 2, `admin/users.php`, `include/services/UserService.php`, `Migration0003_UpdateUsersTableForRoles`): Lumora now supports multiple staff accounts with three distinct roles. `admin/users.php` — new admin page: paginated user list with role badges, create/edit/delete/enable-disable, reset-password. `UserService` — role constants (`admin`, `moderator`, `contributor`), permission framework (`roleHasPermission()`, `currentUserHasPermission()`), `createUser()`, `updateUser()`, `resetPassword()` (revokes all remember-me tokens), `setActive()` (guards last active admin), `deleteUser()` (guards self-deletion and last admin), `getPaginatedUsers()`, `roleBadge()`, `roleOptions()`. `Migration0003_UpdateUsersTableForRoles` adds `is_active` column and updates role ENUM; both directions are idempotent. `lumora_login()` and `lumora_check_remember_cookie()` now reject disabled accounts. `lumora_has_permission()` helper added to `include/auth.php`. DB version bumped v8 → v9.

- [x] **Auto-delete `install/` directory after successful upgrade** (TODO item 1, `include/services/UpdaterService.php`): `stageCleanup()` now automatically removes the `install/` directory when an upgrade completes successfully, using the existing `removeDirectory()` helper. A success or failure detail line is added to the cleanup stage log; a warning is logged on failure; the existing per-page security banner in `admin_helpers.php` remains visible until the directory is gone.

- [x] **Coppermine Importer — Auto-detect database settings** (TODO item 3, plugin bumped to v1.3.0): Adds an **Auto-Detect from Coppermine Installation** panel to the credentials step of both the main import wizard and the Metadata Sync tool. `CoppermineConfigDetector` (new static class) — `findInstallations()` searches for `include/config.inc.php` up to 4 directory levels deep, returning all found paths; `parseConfig()` reads credentials as plain text (never `include`d or `eval`’d); `hasConfigFile()` for non-destructive checks. `ajax_detect_config.php` AJAX endpoint: `find` action parses and returns the full config on a single match, or returns metadata only (paths stored server-side in session) on multiple matches; `select` action resolves a choice by session index. Passwords never appear in error messages, server logs, or the multi-install list response.

### Changed

- [x] **Updated Lumora Gallery website URL** (TODO item 1): All references to the official Lumora Gallery website standardised to `https://coding.unloved-heart.net/scripts/Lumora` in `ThemeRenderer.php`, `UpdateService.php`, and `README.md`.

### Fixed

- [x] **`admin/installation.php` — Health Check button (and all JS-driven buttons on the page) did nothing** (TODO item 3): `$v_stored_url` and `$v_detected_url` were interpolated bare into JavaScript (`const STORED = {$v_stored_url};`), where `h()`-escaped values like `https://example.com/Lumora/` caused the JS engine to parse `https:` as a statement label and the rest as a comment, producing a `SyntaxError` that aborted the entire `<script>` block silently. Fixed by adding `json_encode()`d counterparts (`$stored_url_js`, `$detected_url_js`) for JS contexts; `h()`-escaped variables retained for HTML attribute use only.

---

## v1.8.0 — Released 2026-06-20

### Added

- [x] **Admin UI Pagination — Albums and Categories** (TODO item 2): Database-level `LIMIT / OFFSET` pagination added to both Admin → Albums and Admin → Categories list pages. Page size selector (25 / 50 / 100 items per page) auto-submits and persists selection in `$_SESSION` (`lum_adm_per_page_albums`, `lum_adm_per_page_categories`). Bootstrap 5 pagination `<nav>` rendered above and below each table with previous/next, a ±2 page-number window, and ellipsis indicators. Item count summary shows "Showing X–Y of N items" on every page. Category filter preserved across album-list pages. Out-of-range page numbers clamped safely. `GalleryService::countAdminAlbums()`, `getAdminAlbums()`, `countAllCategories()`, and `getPaginatedCategoriesFlat()` added. `lum_per_page_selector()` and `lum_admin_pagination()` helpers added to `admin/includes/admin_helpers.php`.

- [x] **Coppermine Importer — In-wizard cover image assignment** (TODO item 5, plugin bumped to v1.1.0): Album and category cover images (`cpg_albums.thumb`, `cpg_categories.thumb`) are now preserved automatically as part of the main import wizard. A dedicated **Cover images** phase (`apply_covers`) runs after all images have been imported and the full CPG→Lumora ID maps are in session. `CoppermineImporter::importCovers(array $cat_id_map, array $album_id_map): array` added — resolves each CPG thumb via `pid → (aid, filename) → album_id_map[aid] → Lumora image_id`, writes all updates in a single transaction with per-row rollback on failure, returns `{updated, skipped, warnings}`. `case 'apply_covers':` added to `ajax_import.php`. Wizard JS gains a `'covers'` phase between `'images'` and `'finish'`; the Stop button halts mid-images but cover assignment always runs once all images are complete (single fast call). Step 3 UI gains a **Cover images** status row. Plugin files bumped: `version.php`, `plugin.json`, `README.md`.

- [x] **Automated Database Migrations — Phase 1** (TODO item 8): Schema migration engine automating database changes between releases. `SchemaService` static service class (`include/services/SchemaService.php`) with `discoverMigrations()`, `getAppliedMigrations()`, `getPendingMigrations()`, `hasPendingMigrations()`, `runPendingMigrations(): array{applied, errors}`, `getMigrationStatus()`, and `rollback()`. `AbstractMigration` abstract base class (`include/migrations/AbstractMigration.php`) with `up()`, `down()`, `tableExists()`, `columnExists()`, `indexExists()`. Self-bootstrapping `Migration0001_CreateMigrationsTable` creates and records itself in `{PREFIX}migrations` on first run. Admin → Updates page extended with a Database Updates section (green ✓ when current, amber ⚠ + Run button when pending). Dashboard shows amber dismissible banner when migrations are pending. Updates nav badge fires when migrations are pending. `admin/ajax_run_migrations.php` AJAX endpoint. CLI entry point `migrate.php` (`--dry-run`, `--status`, `--rollback <ClassName>`). `SchemaService` loaded in `bootstrap.php` step 7.

- [x] **Unique Database Table Prefix Generation** (TODO item 9): Installer now auto-generates a cryptographically random table prefix (`lum_XXXXXXXX_`, 8 lowercase hex chars via `bin2hex(random_bytes(5))`) for every new installation. Generated prefix stored in `$_SESSION['ins_suggested_prefix']` for the install session lifetime; page refreshes keep the same value. Force-reinstall (`?force=1`) regenerates a fresh prefix. Advanced users may override via the editable prefix field (pattern `[a-zA-Z0-9_]+`). Step 2 confirmation card shows the confirmed prefix in `<code>`. Session key cleared on successful completion. Existing installations using `lum_` or any other prefix are entirely unaffected — prefix is read from `config.php` at runtime. `config.sample.php` updated to document the new format.

---

## v1.7.1 — Released 2026-06-19

### Bug Fixes

- [x] Albums missing added/updated date in album info display — regression from a prior fix lost on file overwrite; re-implemented in `ThemeRenderer::renderCatgrid()` and both core theme stylesheets (`.lum-card-date`).
- [x] Thumbnails missing added/updated date in thumbnail info display — regression from a prior fix lost on file overwrite; re-implemented in `ThemeRenderer::renderThumbgrid()` and both core theme stylesheets (`.lum-thumb-date`).
- [x] Album cards showed the Lumora import date (`created_at`) as the "Updated" date instead of when content was actually last added; `GalleryService::getAlbums()` now selects `MAX(images.added_at)` as `latest_added_at`; `ThemeRenderer::renderCatgrid()` prefers this field over `created_at` and relabels the span from "Added" to "Updated".
- [x] Sort bar overflowed past the viewport edge on narrow phones — fixed with `flex-wrap: wrap` in the `@media (max-width: 575px)` block of both core theme stylesheets (`default/lumora.css`, `classic-fansite/fansite.css`).
- [x] Category list header labels overflowed past the viewport edge on narrow phones — fixed by shrinking header cell font-size and padding to match the data cells at the same breakpoint in both core themes.
- [x] Corrected the official Lumora Gallery website URL in `ThemeRenderer.php`.

### Added

- [x] **Admin Password Recovery** (`admin/forgot_password.php`, `admin/reset_password.php`, `include/auth.php`, `admin/login.php`): Admins who have lost their password can generate a secure reset link without SMTP. Link is written to `lumora_recovery.txt` in the gallery root; best-effort `mail()` send is also attempted when an email is configured. Same split-token scheme as Remember Me. New DB table `{PREFIX}password_reset_tokens`; `LUMORA_DB_VERSION` bumped to 7.
- [x] **Regenerate Missing Thumbnails** (`admin/tools.php`, `admin/ajax_missing_thumbs.php`): Tool 4 on Admin → Tools. Scans all images in scope (entire gallery or a selected album) and regenerates thumbnails only where the thumbnail file is missing or empty, skipping images with valid thumbnails. Keyset-paginated AJAX handler. JSON response: `{ checked, regenerated, skipped, no_orig, last_id, errors[], done }`.
- [x] **Admin Image Search** (`admin/images.php`, `include/services/GalleryService.php`, `install/schema.sql`): Administrators can search images by filename or title from Admin → Images, scoped to a selected album or across all albums. Cross-album results include the category › album path. `GalleryService::searchImages()` and `GalleryService::countSearchImages()` added. Pagination, bulk delete, bulk move, and single-image actions all preserve the active search term. Optional B-tree prefix indexes for `filename(191)` and `title(191)` documented.
- [x] **Theme Metadata from CSS Headers** (`include/functions.php`, `admin/config.php`, `themes/default/lumora.css`, `themes/classic-fansite/fansite.css`): Theme display names, author, and design URI can be declared in a WordPress-style CSS header comment at the top of the primary stylesheet. `lumora_theme_primary_stylesheet()` and `lumora_get_theme_meta()` added to `include/functions.php`. Admin → Configuration → Appearance shows `Theme Name` in the Active Theme dropdown and a reference table for all installed themes. Both core themes updated with standardised metadata headers.
- [x] **Coppermine Importer — Metadata Sync tool** (`plugins/coppermine-importer/admin/sync_metadata.php`, `plugins/coppermine-importer/CoppermineImporter.php`, `plugins/coppermine-importer/admin/index.php`, `plugins/coppermine-importer/version.php`, `plugins/coppermine-importer/README.md`): Standalone companion to the main import wizard. Syncs category and album cover-thumbnail selections from an existing Coppermine database to an already-imported Lumora gallery, without a full re-import. Albums matched by folder path; categories matched by full name-path from root. Three-step page: Credentials → Preview → Report. Preview mode shows per-record status badges; apply step runs inside a single transaction with rollback on failure and writes a timestamped audit log to `plugins/coppermine-importer/logs/`.

### Changed

- [x] Album and category card metadata restructured from a single inline string into individually styled rows (`ThemeRenderer::renderCatgrid()`, `.lum-card-meta`, `.lum-card-images`, `.lum-card-views`, `.lum-card-subcats`, `.lum-card-albums`). All core themes updated with matching CSS.

---

## v1.7.0 — Released 2026-06-16

### Update Checker (Phase 1)

- [x] `UpdateService` static service class — fetches remote update endpoint, caches result
  in config table for 24 hours, exposes `check()`, `getCachedStatus()`, `hasCachedUpdate()`,
  and `isCacheExpired()`. Uses `version_compare()` for semantic comparison. Falls back to
  stale cache on network failure. No gallery data is ever transmitted.
- [x] `admin/update.php` — Updates admin page showing installed version, status badge,
  last-checked timestamp, changelog/download links when an update is available, and
  PHP-version compatibility warning. Renders from cache only at PHP time; JS auto-triggers
  AJAX check when cache is expired to avoid server-side blocking.
- [x] `admin/ajax_update_check.php` — AJAX endpoint for forced update check; returns full
  status array as JSON; validates CSRF and admin authentication.
- [x] `admin/includes/admin_helpers.php` — Updates (🔔) nav item added between Import and
  Account. Red `!` badge shown whenever cached status indicates an update (no HTTP call).
- [x] `admin/dashboard.php` — Dismissible info-bar shown when cached status indicates an
  update is available; includes changelog/download links; no HTTP call at render time.
- [x] `include/bootstrap.php` — `UpdateService.php` loaded in step 7 alongside other
  service classes.

### Bug Fixes

- [x] Albums missing added/updated date in album info display.
- [x] Thumbnails missing added/updated date in thumbnail info display.
- [x] Album and thumbnail info stats (views, resolution, image counts) restructured
  from a single inline string into individually styled rows.

---

## v1.6.0 — Released 2026-06-15

### Coppermine Importer Plugin (`plugins/coppermine-importer/`)

- [x] Official migration plugin for importing Coppermine Gallery (CPG 1.4–1.6) categories,
  albums, and image metadata into Lumora. Metadata-first; image files are not moved.
- [x] `version.php` — single source of truth for plugin version (`LUMORA_CPG_IMPORTER_VERSION`).
- [x] `plugin.json` — plugin manifest for discovery by the migration hub.
- [x] `CoppermineImporter` class — separate PDO connection to CPG database; keyset-paginated
  `importCategories()`, `importAlbums()`, `importImages()`, and `validate()` methods;
  schema-adaptive SELECT handles CPG column name variations across versions.
- [x] `admin/index.php` — four-step admin wizard: Credentials → Preview → Import → Done.
  Stores state and ID maps in `$_SESSION`; re-import warning with confirmation checkbox.
- [x] `admin/ajax_import.php` — AJAX chunk processor for three import actions plus `finish`;
  CSRF and admin auth validated on every call; integer-key-preserving session maps.
- [x] Stop Import button — halts after current in-flight batch without data loss.
- [x] Import status tracking — records source, date, counts, and plugin version in
  `{PREFIX}migration_status` after successful import.
- [x] Re-import protection — detects prior migration and requires confirmation before
  re-running; warns that duplicates may result.
- [x] Preserve existing Coppermine `albums/` folder structure — no file renaming or moves
  required; album paths derived from `cpg_pictures.filepath` with `keyword` fallback.

### Migration Framework (Core)

- [x] `MigrationService` static service class — import status tracking, event logging,
  plugin discovery (scans `LUMORA_PLUGINS_PATH/*/plugin.json`), and version compatibility
  checking.
- [x] `admin/migrate.php` — migration hub: discovers importer plugins, shows each as a card
  with name, description, version, compatibility badge, and previous migration status.
- [x] `admin/includes/admin_helpers.php` — Import (📥) nav entry added.
- [x] `include/bootstrap.php` — `LUMORA_PLUGINS_PATH` constant and `MigrationService.php`
  loaded in step 7.
- [x] `install/schema.sql` DB v6 — `{PREFIX}migration_status` and `{PREFIX}migration_log`
  tables.

### Bug Fixes

- [x] Album cards missing view count — `renderCatgrid()` displayed image count but omitted
  `hits`; fixed by rendering both values with spans for per-theme styling.

---

## v1.5.0 — Released 2026-06-15

### Technical Debt (V1 → V2 Prerequisites)

- [x] **0.1 Migrate business logic from free functions to service classes** — Introduced
  `GalleryService`, `ThemeRenderer`, `ThumbnailService`, and `LumoraConfig` in
  `include/services/`. Legacy free functions retained as thin forwarding wrappers;
  no callers required changes. Bootstrap load order updated to require service classes
  before the legacy include files.

- [x] **0.2 Replace global `$LUMORA_CONFIG` with a config service class** — `LumoraConfig`
  static class (private `$cache` array, `load()`, `get()`, `set()`) replaces the
  module-level global. `lumora_config()` and `lumora_set_config()` forwarding wrappers
  preserved for backward compatibility.

- [x] **0.3 Replace GET-based CSRF token on config export** — Config export anchor link
  (`?export=1&csrf_token=...`) replaced with a POST form (`action="export"`). CSRF
  token now travels in the request body only; validation delegated to the existing
  `lumora_csrf_validate()` call at the top of the POST block. Token no longer appears
  in browser history, server logs, or `Referer` headers.



## v1.0.0 — Released 2026-06-13

### Maintenance

- [x] Reload file dimensions and size information
- [x] Update thumbnails
- [x] File integrity check
- [x] Add album selector (all albums / specific album) for maintenance tools

---

### Bug Fixes

#### 1. Fix broken root category option in `admin/categories.php`

- [x] Correct the HTML markup.
- [x] Verify the "Root (no parent)" option appears correctly in the parent category dropdown.
- [x] Confirm category creation and editing work as expected after the fix.

#### 2. Fix undefined `$new_count` in `admin/batch.php`

- [x] Ensure `$new_count` is always defined before being used.
- [x] Prevent PHP undefined-variable notices on initial page load.
- [x] Ensure generated JavaScript remains valid when no album is selected.
- [x] Verify the batch page loads correctly both before and after album selection.

#### 3. Fix unreachable Step 1 form processing in `install/index.php`

- [x] Review installer control flow.
- [x] Ensure Step 1 form submissions are processed correctly.
- [x] Verify database credentials can be submitted and validated.
- [x] Confirm the installer progresses normally to the next step.

#### 4. Fix ineffective output escaping in `admin/config.php`

- [x] Review all configuration values rendered in the page.
- [x] Apply escaping before output is generated.
- [x] Remove or replace the ineffective `str_replace()` logic.
- [x] Ensure configuration values are safely displayed in form fields and page content.

#### 5. Add `declare(strict_types=1)` to all PHP files

- [x] Add `declare(strict_types=1);` immediately after the opening PHP tag in all applicable files.
- [x] Review for any type-related issues introduced by strict mode.
- [x] Resolve any compatibility problems discovered during testing.
- [x] Verify the application continues to function correctly after the update.

#### 6. Fix non-functional maintenance actions in `maintenance.php`

- [x] Investigate frontend and backend execution flow.
- [x] Determine why requests are not being processed.
- [x] Restore functionality for all three maintenance operations.
- [x] Add error handling and user feedback where appropriate.
- [x] Verify each action completes successfully and reports progress/results to the user.

#### 7. Clean up undefined `$s_total` usage in `admin/categories.php`

- [x] Remove the undefined variable usage.
- [x] Refactor content generation to avoid temporary invalid state.
- [x] Ensure functionality remains unchanged.

#### 8. Improve installer timestamp output in `install/index.php`

- [x] Replace the timestamp with a human-readable date/time format.
- [x] Use a consistent format such as `date('Y-m-d H:i:s')`.
- [x] Verify generated configuration files contain readable creation timestamps.

#### 9. "Powered by" invisible in some themes

- [x] Remove the Bootstrap-specific `text-muted` class from the `<small>` element in `lumora_render_powered_by()`.
- [x] Add an explicit `color` to `.lum-footer` in the default theme's `lumora.css` so its visual appearance is unchanged.
- [x] Verify the classic-fansite theme inherits `color: var(--fs-footer-text)` from `.fs-footer` (already set) — no change needed there.
- [x] Confirm the credit is legible in both themes.

---

### Code Audit Against PHP Development Standards

- [x] Deprecated patterns
- [x] Legacy coding styles
- [x] Naming convention violations
- [x] Missing type declarations
- [x] Missing return types
- [x] Inconsistent error handling
- [x] Direct database access patterns that violate current architecture
- [x] Security concerns
- [x] Input validation issues
- [x] Output escaping issues
- [x] Documentation deficiencies
- [x] Any code that conflicts with current project guidelines
- [x] Produce report grouped by: Critical issues, Recommended fixes, Style/compliance issues, Technical debt items
- [x] Apply straightforward low-risk fixes automatically.
- [x] Document deferred architectural issues with recommended remediation options.
- [x] Provide summary of files reviewed, files modified, remaining compliance issues, recommended future cleanup tasks.

---

### Dashboard

- [x] Change text "Lumora Admin" to "Lumora Gallery Admin"
- [x] Add current version after "Lumora Gallery Admin" text

---

### Albums

- [x] Delete physical folder if it is empty when album is deleted
- [x] Category thumbnail support
- [x] Album thumbnail support

---

### Authentication

- [x] Stay logged in feature
- [x] Remember me checkbox

---

### Installation

- [x] Automatically delete `/install` after successful installation
- [x] If deletion fails, display Admin warning

---

### Front Page

- [x] Move statistics boxes to bottom
- [x] Add "Who is online" feature based on `coppermine_onlinestats`
- [x] Show last updated Albums above Categories
- [x] Make the number of last updated Albums selectable in config

---

### Legal

- [x] Add GPLv3 license
- [x] Add developer credits

---

### Themes

- [x] Create a "Classic Fansite" starter theme inspired by the classic fansite layout reference image.
- [x] Create a reusable fansite theme framework that can be easily customized for different fandoms, celebrities, TV shows, movies, games, and communities.
- [x] Implement a traditional fansite-style homepage layout:
  - [x] Header/banner image area
  - [x] Main navigation menu
  - [x] Latest Updated Albums section
  - [x] Categories section
  - [x] Latest Additions (images) section
  - [x] Ensure the theme is fully responsive while preserving the classic fansite appearance on desktop.
  - [x] Document how to create and customize new themes based on the Classic Fansite starter theme.

---

### Planned Configuration Options

- [x] Timezone difference relative to GMT
- [x] Quality for JPG thumbnails
- [x] Selectable max size for uploaded files
- [x] Selectable max width or height for uploaded pictures
- [x] Count Album Views
- [x] Coppermine-style logging mode
- [x] Gallery offline mode

---

### Add "Move to Another Album" Functionality

- [x] Add a "Move to Album" action within image/file management.
- [x] Support moving a single image/file to another album.
- [x] Support bulk-moving multiple selected images/files.
- [x] Provide an album selection interface.
- [x] Preserve image metadata, comments, views, favorites, and other related data during the move.
- [x] Update album counts automatically after the operation.
- [x] Display confirmation and success/error messages.
- [x] Verify moved items appear correctly in the destination album and are removed from the source album.

---

### Enhance Image Management Feature

- [x] Edit image details
- [x] Move images between albums
- [x] Delete images
- [x] Bulk actions on selected images
- [x] Replace image
- [x] Thumbnail regeneration (where applicable)

---

### Move Powered By Credit from Themes to Gallery Configuration

- [x] Remove Powered By credit handling from theme files.
- [x] Move credit rendering to the core gallery/template system.
- [x] Ensure the credit is displayed consistently across all themes.
- [x] Allow future configuration of the credit from gallery settings if desired.
- [x] Verify existing themes continue to function correctly after the change.
- [x] Eliminate duplicated Powered By code across theme templates.

---

### Miscellaneous

- [x] Rename Maintenance to Tools
- [x] Display image id on images.php
- [x] Rename maintenance.php to tools.php
- [x] Remove version number from credit footer

---

### Category Structure

- [x] Current layout (as-is) — existing category display preserved.
- [x] Table/row layout — one category per row with thumbnail, name/description, album count, image count.
- [x] Add user-selectable option (setting) to switch between current category layout and category-per-row table layout.
- [x] Preserve existing functionality and sorting behavior.
- [x] Ensure responsive behavior on mobile, tablet, and desktop screens.
- [x] Reuse existing category metadata (thumbnail, title, description, album count, file/image count).
- [x] Make the new layout match the overall structure shown in the reference screenshot.
- [x] All CSS and template changes implemented across all existing themes (default + classic-fansite).
- [x] Ensure visual consistency within each theme using existing theme variables, colors, spacing, typography, borders, and component styles.
- [x] Verify that switching themes does not break the new layout.
- [x] The layout option is available and functions identically regardless of the active theme.

---

