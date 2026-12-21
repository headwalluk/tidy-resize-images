# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.4.0] - 2026-12-21

### Added
- **Excluded folders**, under Settings → Behaviour. List folders inside uploads, and bulk runs, the daily background task and new uploads leave them and their subfolders alone. An image you choose yourself, with Optimize Now or by its ID in WP-CLI, is still processed. A folder that doesn't exist is pointed out, in case it is mistyped.
- **A setting for whether AI agents may process specific images in excluded folders.** It is off: an agent is told the image was skipped, and why. Developers can decide per image with the `tri_abilities_can_process_excluded_folders` filter.
- **The Bulk page and `wp tidy-images scan` say how many images are left out, and why.** `scan --left-out=<reason>` lists them.
- The `get-configuration`, `find-images` and `get-image-status` abilities report excluded folders.

### Changed
- **The candidate count covers only images a run can act on.** It used to include images of a type you always skip, images that came out larger when converted, and images whose file is missing, so expect a lower number after updating.
- An image whose file is missing or unreadable is left out of bulk and daily runs for 30 days, then tried again. Processing it by ID tries it at once.
- Bulk and daily runs no longer look at images of a type you always skip, so a `tri_format_decision` filter can't bring one back in those runs. Untick the type instead.

### Fixed
- **The daily background task could stop making progress.** It looked at the same first 20 images every day, so once those were all ones it couldn't convert, it never reached the rest. It now carries on from where it stopped, and starts again at the end.
- Stray backslashes before quotation marks in some British English and Dutch text.

## [2.3.0] - 2026-12-21

There is no 2.2.0; this release follows 2.1.3.

### Added
- **Search on the Trash page**, by title, current filename, original filename or attachment ID. The search stays in place while you page, sort, restore and purge. `wp tidy-images trash list` has a matching `--search` option.
- **The Trash page shows how many images it holds**, and how many match a search.
- **Sort the Trash page by "Trashed at"**, newest or oldest first.
- **Backup records whose original is missing are marked on the Trash page.** Restoring them could only fail, so they offer "Remove record" instead, and show where the file was expected.
- **The admin menu has the plugin's own icon**, coloured to match your admin colour scheme.
- **"View details" is always on the Plugins screen.** The link used to appear only while an update was waiting, and it replaces "Visit plugin site". If GitHub can't be reached, the panel shows the installed version's details.
- **WordPress's "Enable auto-updates" link shows while the plugin is up to date**, for the same reason.
- **An icon on the Updates screen.** The installed version supplies it, so it first appears with the update after this one.
- **A banner and a full description in the "View details" panel.** The description was one line.

### Changed
- **The Trash page and `wp tidy-images trash list` show the most recently trashed images first.** They were sorted by upload date.
- **The panel's changelog tab covers the ten most recent versions.** It showed the same general text for every release. The updater reads this file from GitHub only when the panel is opened, and keeps it for 12 hours.
- **Each GitHub Release lists what changed in it**, from this file.

### Fixed
- Restoring or purging the last image on the Trash page's last page left you on an empty page.
- After a bulk restore, the result message was shown again on every other page of the Trash list.
- **No dead link in the panel.** It offered a WordPress.org plugin page, which this plugin doesn't have.

## [2.1.3] - 2026-12-21

### Fixed
- **Converted images ignored the quality settings.** WordPress replaces the chosen quality with its
  own default when it saves to a different format, with GD and Imagick alike. The setting is now
  used, so converted files can be larger or smaller than before.
- **With Strip EXIF on and Imagick available, images were compressed twice**, the second time at
  the encoder's default quality, which lost fine detail. The conversion to sRGB and the strip now
  happen before a single encode. Images already converted keep the lower quality: restore the
  original and process it again to get the better one.
- With Strip EXIF on, a JPEG relying on its EXIF orientation tag ended up sideways, because the tag
  was removed without turning the image. It is now rotated first.
- Converted files could be writable by every user on the server (mode 0666). They now take their
  permissions from the uploads directory, as WordPress's own do. Existing files aren't changed.
- The reported savings, and the check that a converted image is smaller than its source, used the
  file's size from before metadata was stripped.

## [2.1.2] - 2026-12-15

### Fixed
- **Processing a converted image again could delete its original from the trash.** If the second
  run was discarded for being larger, or failed, the backup from the first run was purged with it.
  The first original is now always kept. Bulk and cron runs skip processed images, so this
  affected Optimize Now, WP-CLI with explicit IDs and AI agents.
- **Converting an image could overwrite another image.** Two images with the same name and
  different formats (`photo.jpg` and `photo.png`), or a file uploaded again under the same name
  after the first was converted, both became `photo.webp`, and the second replaced the first.
  The second is now named `photo-1.webp`. Affects every version since 0.2.0. This doesn't
  repair images already overwritten; attachments that share one file need their originals
  restoring from a backup. Until then, deleting either attachment deletes the file for both.
- The same overwrite could happen to old thumbnail sizes the theme no longer registers (since
  0.5.0). They are now named after the converted image.
- Restoring an original could overwrite another image that had since taken its name. The
  restore is now refused, the backup is kept, and the PHP error log names the file in the way.
- Converting, recompressing or restoring one of two attachments that share files no longer
  overwrites or deletes a file the other uses, its sizes and unscaled original included. The one
  being processed gets a name of its own.
- The original is deleted only once the converted file is in place and every old file is backed
  up. A failed move used to leave the attachment without a file until it was restored.
- A restore that fails keeps the current image and its thumbnails. It used to delete them first.
- A restore whose backup lacks a thumbnail regenerates it, instead of leaving broken links to it.
- Two requests changing images at once (cron during a bulk run, say) could pick the same file
  name. Only one conversion, restore or purge now runs at a time; another waits up to 30 seconds,
  then reports `busy`. This needs a database that supports `GET_LOCK()`, as MySQL and MariaDB do.
- A conversion or restore no longer overwrites a file uploaded while it runs.
- Links to a file that another attachment still uses are left alone, instead of being pointed at
  the converted image.
- Links to a thumbnail larger than the converted image, or to the unscaled original, broke when
  the file was removed. They now point at the full-size image.
- Recompressing an image in its own format could rename or remove thumbnails without updating
  links to them.
- Links to thumbnails weren't updated on sites that don't organise uploads into year and month
  folders.
- Links now follow the rename when a file's extension didn't match its contents (a WebP named
  `.png`).
- Saving the Protect checkbox on an image's edit screen now also checks that the user can edit
  that image, and ignores autosaves.
- French: "Trashed at", "Saved" and "Unprotect" had been machine-translated into the wrong words.

### Changed
- Recompressing an image in its own format now backs up its thumbnails as well as the original, as
  conversions already did, so the trash uses more space.
- `source_unreadable` errors say what is wrong in the PHP error log, WP-CLI and the abilities:
  the missing file's path, no file recorded, or a file that isn't a readable image. The reason
  code is unchanged.
- Images skipped because they can't be read as an image are now written to the PHP error log;
  before, only the processing log recorded them.
- `backup_failed` errors name the file that couldn't be copied to the trash.
- When a restore from the Media Library fails, the message points to the PHP error log instead
  of guessing that the backup is missing.
- `wp tidy-images process --all` prints the error detail under each failed image, as it already
  did for explicit IDs.
- The labels "Saved", "Trashed at", "Purge", "Unprotect" and "Bulk" carry translator context, and
  the Status tab's "available" and "not available" can be translated. Locales other than British
  English and French show these in English until their next translation pass.

## [2.1.1] - 2026-12-04

### Changed
- Trash page: the pager under the table shows each page as a button, so pages are easier to
  click. The current page is highlighted.

### Fixed
- British English: eight admin labels had been machine-translated into the wrong words since
  0.2.0, including "Trash" shown as "Thick", "GD" as "Good day" and "Actions" as "Shares".
  They now read as the English source.
- The short labels "Trash", "Actions", "Errored" and "GD" now carry translator context, so
  they translate as the right part of speech. Locales other than British English and French
  show these four labels in English until their next translation pass.

## [2.1.0] - 2026-12-01

### Added
- **AI agents (Abilities API).** With **Settings → Behaviour → Allow AI agents** on, an
  administrator's AI agent can find images (by the posts that use them, uploader, upload date,
  format, size or state), preview and run conversions, protect images and undo conversions,
  over the REST API or MCP. Off by default. Conversions and restores are dry runs unless the
  agent asks otherwise, run at most *AI agent batch size* images per call (default 10), and live
  conversions need backups on. Purging the trash and changing settings are not available to
  agents. See `docs/ai-agents.md` and `docs/developers/abilities.md`.
- `tri_abilities_capability` filter: the capability the abilities need (default
  `manage_options`).

## [2.0.0] - 2026-12-01

**Breaking changes.** Requires WordPress 6.9 or later. Deleting the plugin no longer deletes
its data unless you opt in. `wp tidy-images settings set` rejects invalid values instead of
clamping them. Admin CSS classes and script/style handles are renamed (the old handles keep
working until 3.0.0). New dates are stored as Unix timestamps. Details below.

The plugin now follows the Headwall plugin standard throughout and updates itself from
GitHub Releases.

### Added
- Updates through WordPress's update screen, from GitHub Releases. The `tri_updater_enabled`
  filter turns this off for a site (`docs/developers/hooks-and-filters.md`).
- **Settings → Behaviour → Uninstall** (`delete_data_on_uninstall`): opt in to deleting the
  plugin's settings and per-image records when it is deleted. Off by default.
- `--dry-run` on `wp tidy-images protect`, `unprotect`, `restore`, `settings set` and
  `trash purge` (including `--all`).
- `wp tidy-images restore` and `wp tidy-images trash purge` take several IDs.

### Changed
- **Requires WordPress 6.9 or later** (was 6.2). Sites below 6.9 are not offered this update.
  The PHP floor is now 8.2 (was 8.3).
- **`wp tidy-images settings set` rejects an invalid value** with an error and stores
  nothing. It used to clamp an out-of-range number silently. Unknown MIME types in
  `excluded_mimes` are reported and left out.
- **Deleting the plugin no longer deletes its data unless you opt in** (Settings →
  Behaviour → Uninstall). It used to delete every setting and per-image record. Backed-up
  originals are still never deleted.
- **Dates are stored as Unix timestamps** (`_tri_processed_at`, backup and skip-memo
  records, processing-log entries). Records written by 1.x keep working; nothing is
  migrated. Code reading `_tri_processed_at` directly gets a number for images processed
  from 2.0.0. The admin shows dates in the site's date and time format.
- A setting stored with an invalid value (edited directly in the database) now falls back
  to its default and is logged, instead of being used as it was.
- **Script and style handles are renamed** to `tidy-resize-images-admin` and
  `tidy-resize-images-media-library`. The old `tri-admin` and `tri-media-library` handles
  still work as aliases (see Deprecated).
- **Admin CSS classes use the plugin slug** (`tidy-resize-images-…` instead of `tri-…`). Custom
  admin CSS targeting the old classes needs updating. The Media Library column key
  (`column-tri_tidy`) is unchanged.
- The admin pages no longer use inline styles or inline JavaScript, and use logical CSS
  properties, so they lay out correctly in right-to-left languages.
- The bundled sRGB colour profile is now the ICC's own `sRGB2014.icc`, which the ICC licenses
  for redistribution without restriction, in place of a Ghostscript-derived profile.
  Conversions produce identical colours.
- Translations: British English and French are updated for 2.0.0. In German, Greek,
  Spanish, Italian, Dutch and Polish, strings new or changed in 2.0.0 show in English.
- The plugin name is no longer translated in British English or French. The other six locales
  still translate it until their next translation run.
- `readme.txt` is gone. Its install steps and FAQ are now in `docs/getting-started.md` and
  `docs/faq.md`.

### Fixed
- **Failures are now logged.** The Trash page said "see the error log", but the plugin
  never wrote to it. Failed backups, restores, conversions and sRGB/metadata steps, and any
  image that errors during processing, are now logged with the files involved. (since 0.1.0)
- **The protected flag was read three ways.** A stored value of `false` counted as protected
  in the Media Library but not in the bulk queue. One rule now applies everywhere: `''`, `0`,
  `false`, `no` and `off` mean unprotected, anything else protects the image. (since 0.2.0)
- Callbacks on WordPress filters no longer throw a `TypeError` when another plugin passes an
  unexpected value, and pass values they can't use through unchanged. A big-image threshold
  another plugin turned off now stays off. (since 0.2.0)
- WP-CLI commands given several IDs reported the number passed as the number processed.
  They now count what was done, list every ID that was skipped or failed, and exit with an
  error if there were any. (since 0.5.0)
- Translations were loaded from a path that doesn't exist
  (`tidy-resize-images.php/languages`). They now load from the plugin's `languages/`
  directory. (since 0.1.0)
- On a must-use install, where activation never runs, defaults are now written on the
  first admin request.

### Deprecated
- The `tri-admin` and `tri-media-library` script and style handles. They load the renamed
  handles and will be removed in 3.0.0.

### Removed
- The `$tri_plugin_instance` global. Nothing documented it; code that needs the plugin
  should use its hooks.

## [1.0.0] - 2026-09-02

First stable release. No functional changes since 0.7.0 — this release
declares the feature set and the public extension surface stable, and
ships translations regenerated against the current strings.

Everything the plugin set out to do is in place: oversized-dimension and
oversized-file-size fixes, format conversion (PNG → WebP/AVIF, HEIC →
WebP), recompression, originals backed up to a restorable Trash,
per-attachment do-not-touch protection, serialised-data-aware DB
search-replace on rename, derivative-thumbnail rename, an interactive
bulk runner with a daily cron variant, the Media Library surface, and a
WP-CLI surface mirroring the admin UI.

### Fixed
- **Stripping metadata was destroying colour.** `Imagick::stripImage()`
  removes *every* embedded profile — not just the EXIF/XMP/IPTC we want
  gone, but the ICC colour profile with it. Since `strip_exif` defaults
  on, every converted image was being written untagged, and an untagged
  image is read as sRGB by every browser. Wide-gamut sources were
  therefore silently reinterpreted through a narrower gamut: the stored
  RGB numbers never changed, only their meaning did, and the result
  looked visibly flat and desaturated.

  ProPhoto RGB sources — common from mis-configured Lightroom and Capture
  One exports, and exactly the kind of library this plugin gets pointed
  at — are the worst case. Measured across representative photographic
  colours, a stripped ProPhoto file rendered with **41% less chroma**
  than it should: a saturated red stored as `180,45,35` should render
  `255,0,40` and instead rendered as dull brick `180,45,35`.

  `Image_Library` now converts to sRGB *before* stripping, via a bundled
  sRGB profile (`assets/icc/sRGB.icc`, 2.5 KB — see the README beside it
  for provenance). The output is then genuinely sRGB, renders correctly
  untagged, and carries no profile bytes at all. Verified end-to-end
  through the real encode path: a ProPhoto source now lands within
  **2/255** per channel of a correct sRGB rendering, that residual being
  ordinary lossy-encode noise rather than colour error.

  Where the conversion cannot be performed — profile unreadable, Imagick
  transform failure — the original profile is put back after the strip
  instead. The invariant is that a profile is never removed without the
  pixels first being converted or the profile preserved; a slightly
  larger file beats one whose colour is wrong.

  Images carrying no ICC profile are untouched: untagged already means
  sRGB. Operators running with `strip_exif` off were never affected.

- **Four countable admin notices were untranslated in every locale.** The
  bulk Protect / Unprotect notices on the Media Library and the bulk
  Restore notices on the Trash page are `_n()` plural strings, and every
  shipped `.po` carried empty `msgstr[0]`/`msgstr[1]` values for them — so
  gettext fell through to the English source on non-English sites.
  `fr_FR` was also missing its `Plural-Forms` header entirely, meaning it
  had no rule for selecting between singular and plural in the first
  place. Both locales are now filled and the header is present.

### Changed
- **Translations regenerated against 1.0.0 strings** (`en_GB`, `fr_FR` —
  the actively maintained locales). The shipped `.pot` was last built at
  0.6.0; its header now carries the 1.0.0 version stamp. The six
  unmaintained seed locales (`de_DE`, `el_GR`, `es_ES`, `it_IT`, `nl_NL`,
  `pl_PL`) still carry their 0.2.0-era machine translations and the same
  empty plural entries described above.

### Stability commitment
From 1.0.0, the following are treated as public API and will not change
without a major-version bump:

- The `tri_format_decision` filter and its `$decision` array shape.
- The `wp tidy-images` command surface and its flag names.
- The `_tri_*` post-meta keys and the `_tri_backup` record schema
  (fields may be *added*; existing fields keep their meaning).
- Settings option names (`tri_limits_*`, `tri_format_*`,
  `tri_behaviour_*`).

Backup records written by any 0.x release restore correctly under 1.0.0.

### Known limitations
- **Trash grows before it shrinks.** `Trash_Manager::backup()` copies the
  original into `wp-content/uploads/tri-trash/` rather than moving it, so
  a bulk run over a large library temporarily increases total
  `wp-content` size by roughly the size of every original it touches,
  until the retention cron (default 30 days) reclaims it. There is no
  free-space precheck; if the volume fills, the per-attachment backup is
  skipped. On large or space-constrained sites: exclude `tri-trash/` from
  your site backups, lower `trash_retention_days`, and run in stages,
  purging between them with `wp tidy-images trash purge --all`.
- Status tab counts are static (live counts land in 1.0.1).
- Trash page sorts by upload date, not "Trashed at".

## [0.7.0] - 2026-07-12

Real-world hardening from a test run against a production Elementor
clone: search-replace that scales to large postmeta, a trash purge that
actually reclaims disk, and settings-page polish.

### Added
- **Max file size "Quick-set" buttons (Limits tab).** The byte input is
  hard to type; it now has preset buttons for 0.5 / 1 / 2 / 5 MiB that
  fill the field without counting zeros. They populate only — they do not
  submit the single all-tabs form — and the "current value" hint updates
  live as you click (or type a custom value).

### Fixed
- **"Purge all" now reclaims disk — the trash directory is wiped.**
  `wp tidy-images trash purge --all` cleared the backup records but left
  the files on disk: on a real Elementor run it stranded ~2,500 files
  (232 MB) as orphans. Two causes — `wp_delete_file` never removed the
  emptied `tri-trash/YYYY/MM/` directory tree, and reprocessing an
  already-backed-up attachment re-stamped its derivative backups with a
  new timestamp, orphaning the previous set (nothing referenced them, so
  purge couldn't find them). Fixes: `Trash_Manager::empty_trash()`
  reconciles the whole directory (records + orphans + empty dirs, strictly
  scoped to `tri-trash`) and backs `purge --all`; per-record `purge()`
  now prunes its empty ancestor dirs; and `backup_derivatives()` is
  idempotent so reprocessing no longer sheds orphans in the first place.
- **Search-replace didn't scale on large sites (bulk timeouts).** On a
  site with large postmeta — e.g. an Elementor library with thousands of
  `_elementor_data` rows — processing a single image could take ~20s+,
  overrunning the web server's request timeout and killing bulk runs. The
  cause was `rewrite_attachment_rename` issuing a separate leading-wildcard
  `LIKE` scan per URL pair (full-size + every registered size + scaled
  original — a dozen+ per image), and the dominant cost is
  `rows × conditions`. `Search_Replace` now prefilters candidate rows with
  a single common-prefix `LIKE` (two conditions: raw + JSON-escaped)
  regardless of how many sizes an attachment has, then applies each pair's
  exact replacement in PHP to the matched rows. Measured on a 5.9k-row
  `_elementor_data` bench: search-replace per image ~12s → ~1s (per-image
  end-to-end ~23s → ~4–5s). Behaviour is unchanged — the prefilter is a
  superset and precise replacement is untouched (smoke test green).
- **Settings page jumped back to the first tab after saving.** Saving from
  any non-default tab (Format, Behaviour, Status) reloaded on the Limits
  tab, because the Settings API round-trips through `options.php` and the
  URL hash (`#format`) never reaches the server. The active tab is now
  carried across the save (a query param on the referer) and restored as
  the hash on the way back, so you land where you were —
  e.g. `…/page=tidy-resize-images#format`. JS-only; the transient params
  are tidied out of the URL afterwards.

## [0.6.0] - 2026-07-12

The polish round ahead of a 1.0.0 candidate: the trash-retention
setting finally does something, the plugin cleans up after itself on
delete, and a lingering helper duplication is gone.

### Added
- **Trash-retention auto-purge.** The `trash_retention_days` setting
  (Behaviour tab / WP-CLI) was previously inert — it stored a value
  but nothing acted on it. A new daily cron (`tri_trash_cron`) now
  purges trash backups older than the configured window.
  `Trash_Manager::purge_expired( $retention_days, $dry_run )` does the
  work: it walks every attachment carrying a `_tri_backup` record,
  parses the record's `trashed_at` timestamp, and purges those past
  the threshold. A retention of `0` means "keep originals
  indefinitely" and the cron is a no-op. Records whose `trashed_at`
  can't be parsed are left untouched — we never purge on an ambiguous
  age.

  The event is scheduled on activation alongside the daily bulk cron
  and cleared on deactivation. Because plugin *updates* don't re-fire
  the activation hook, `Plugin::run()` also self-heals the schedule
  for installs upgraded in place.

  Retention purging ignores the dry-run setting by design: dry-run
  governs image *mutation*, and deleting an aged backup is not an
  image mutation. Operators disable auto-purge with a retention of 0,
  not by leaving dry-run on.

- **`uninstall.php`.** Deleting the plugin now removes every option and
  post-meta key it created and clears its scheduled cron events,
  multisite-aware (each site is cleaned in turn). Backed-up originals
  under `wp-content/uploads/tri-trash/` are deliberately left in place
  — deleting the plugin must never destroy the one copy of a file it
  was trusted to safeguard. Operators purge trash explicitly first if
  they want it gone.

### Changed
- **Trash-retention help text.** The Behaviour tab field previously
  said the cron auto-purge "lands in M10"; it now describes the
  shipped daily-purge behaviour. (Translatable string change — the
  per-locale `.po`/`.mo` files want a regeneration pass against the
  current strings.)
- **De-duplicated `now_formatted()`.** `Trash_Manager` and `Skip_Memo`
  each carried a private copy of the datetime helper; both now
  delegate to the canonical `Tidy_Resize_Images\now_formatted()` in
  `functions-private.php` (the shared version has existed since
  0.3.0).
- **`readme.txt` "Tested up to"** bumped to 7.0.
- **Removed internal milestone references from admin copy.** Several
  operator-facing strings still pointed at development milestones —
  "landing in M8", "until the search-replace pass runs (M6)", "(M5)"/
  "(M7)", "those land in M5/M7" — for features that shipped long ago.
  All rewritten to describe current behaviour. The Trash filename-changed
  warning was also substantively out of date: it implied DB references
  were left pointing at the converted filename, when `restore()` has
  reversed those rewrites (within the configured search-replace scope)
  since 0.2.0 — it now says so.

- **Trial run on the Bulk page.** A third button — "Run a trial (live,
  first N)" — runs a live pass on just the first `DEF_TRIAL_BATCH_SIZE`
  (20) candidates, then stops. It lets a cautious site owner sample real
  results before committing to the full run, and pairs with Bulk Restore:
  if the trial's output isn't right, restore those originals, adjust
  Settings, and try again. The progress bar fills to 100% at the trial's
  cap (not a sliver of the whole library), and the final batch shrinks so
  the run lands exactly on the cap. The existing dry-run and full-live
  buttons are unchanged.
- **Bulk Restore on the Trash page.** Previously omitted by design
  (single-row restore only), it's back — because the JPEG→WebP and
  "never grow a file" fixes make *reprocessing the legacy library* a
  genuine workflow: restore a batch of originals (which clears their
  `_tri_processed_at` gate) and rerun the bulk processor. Restoring the
  pristine original is higher-quality than reprocessing an already-
  degraded current file, and reprocessing can now only shrink-or-leave-
  alone. Per-row checkboxes with select-all, two actions ("Restore
  selected" and "Restore & protect selected"), a confirm dialog showing
  the exact count and warning that optimised versions are discarded, and
  a batched-AJAX driver (5 per request) so restoring hundreds can't time
  out a single request. New AJAX endpoint `tri_trash_bulk_restore`
  (nonce + capability checked, server-side batch cap of 25).

### Fixed
- **Tidy could grow a file when a resize was involved.** The
  "result-larger-than-source" discard rule in `Image_Processor::execute()`
  was gated on *no dimension change occurring*, so an image that had to
  be resized (source over `max_edge`) but whose smallest re-encode still
  came out larger than the original was committed anyway — leaving a file
  bigger than what we started with. This bit hyper-compressed sources
  only slightly over the edge cap (diagnosed via attachment 7141). The
  gate is removed: the byte guard now always applies, making *"Tidy never
  increases a file's size"* a hard invariant. When the discard is caused
  by the resize, the (over-`max_edge`) source is left untouched rather
  than bloated. `Image_Processor::settings_hash()` now includes `max_edge`
  so a resize-driven skip-memo is correctly re-evaluated if the operator
  later changes the cap.
- **Trash page lost your place on Restore/Purge.** Firing a row action
  (Restore, Restore & protect, Purge) from page 2+ of the Trash list
  redirected back to page 1, because the `paged` parameter was carried
  neither on the action link nor through the post-action redirect. The
  current page is now threaded through both, so the operator lands back
  where they were. Page 1 links stay clean (no `paged=1` noise).

## [0.5.0] - 2026-05-05

A meaty release combining a full WP-CLI surface, the derivative-
thumbnail-rename feature that closes a long-standing orphan problem
on format conversions, and a round of bulk-page UX fixes driven by
real-world test-bed runs against a 10k+ attachment site.

### Added
- **WP-CLI command surface.** Operators can now drive the plugin from
  the command line. Three command namespaces are registered, each
  wrapping the existing service classes — no behavioural changes,
  just automation reach.

  ```
  wp tidy-images caps                          # GD / Imagick capability matrix
  wp tidy-images scan [--limit=N]              # candidate count + sample
  wp tidy-images process <id>... | --all       # mutating by default;
                                               # --dry-run for preview;
                                               # --limit / --batch-size for --all
  wp tidy-images protect <id>...               # set the do-not-touch flag
  wp tidy-images unprotect <id>...             # clear the do-not-touch flag
  wp tidy-images restore <id>                  # restore from trash backup

  wp tidy-images trash list                    # list backup records
  wp tidy-images trash purge <id> | --all --yes

  wp tidy-images settings get [<key>]          # short or full key form
  wp tidy-images settings set <key> <value>    # routed through the existing
                                               # Settings sanitisers
  ```

  Read-only commands (`scan`, `caps`, `trash list`, `settings get`)
  support `--format=table|json|csv|yaml` (and `--format=count|ids`
  where applicable) via the standard `WP_CLI\Utils\format_items()`
  formatter.

  Settings keys are accepted in their short form (`max_edge`,
  `lossy_target`, `strip_exif`, …) or as the full wp_options name
  (`tri_limits_max_edge`, …). Writes go through the existing
  `Settings::sanitize_*` callbacks so values are clamped or coerced
  exactly as the admin UI would do.

  See [`docs/wp-cli.md`](docs/wp-cli.md) for the full reference.

- **Derivative thumbnail rename.** Format conversions no longer
  silently orphan derivatives whose theme-registered size has since
  been deregistered. After `wp_create_image_subsizes` regenerates
  currently-registered sizes against the new parent, a gap-fill pass
  iterates the pre-rename `_wp_attachment_metadata['sizes']` snapshot
  and regenerates any missing entries via the new
  `Image_Processor::execute_derivative()` method. Each orphan is
  injected back into the metadata under its original size key so
  search-replace pairs the URL rewrite cleanly.

  Hard-cropped sizes resize from centre, matching WordPress's own
  `wp_create_image_subsizes` behaviour — old metadata stores
  dimensions but not crop offset or focus point.

  The trash-backup record grows two fields when the rename branch
  fires:
    - `metadata` — full pre-convert metadata snapshot
    - `derivatives` — basename-keyed map of `{trash_path, orig_path}`
      for every old derivative copied into trash

  `Trash_Manager::restore()` consumes both: derivatives are replayed
  back into place and the metadata snapshot is written directly via
  `wp_update_attachment_metadata()` so orphan size entries survive
  the round-trip. Pre-M11 backup records (no `metadata`/`derivatives`
  fields) still restore via the existing `wp_create_image_subsizes`
  path.

  Bulk page log: a "+N deriv" pill appears next to the action badge
  when a row regenerated orphan derivatives. WP-CLI `process` summary
  appends `derivatives=+N` for the same case.

  New helpers: `mime_to_extension()` and `swap_extension()` in
  `functions-private.php`. The mime-to-extension map that previously
  lived inline in `compute_final_path()` is now shared.

- **Bulk page in-flight indicator.** While an AJAX batch is in flight
  (typically 30–60s for a real run on slower images), the status line
  now shows `Processing… (batch N)` with the standard WordPress admin
  spinner. Previously the page sat silent between batch responses,
  making operators reasonably suspect a hang and click Stop.

- **Bulk page log row cap.** The log table now keeps only the most
  recent 200 rows; older rows are pruned FIFO as new ones arrive.
  Long bulk runs against large libraries (think 10k+ candidates) would
  otherwise grow the DOM unbounded and visibly chug the browser. The
  summary counters at the top carry the running totals; per-attachment
  `_tri_processing_log` postmeta carries the durable per-image record.

- **Operator-facing documentation.** New [`docs/`](docs/) directory
  with use-case guides for new sites and inherited-site bulk runs,
  the full WP-CLI reference, and a hooks-and-filters guide covering
  the `tri_format_decision` extension point.

### Fixed
- **`wp tidy-images process --no-dry-run` was being read as `--dry-run`.**
  WP-CLI's `[--no-foo]` synopsis sets `$assoc_args['foo'] = false` when
  the user passes `--no-foo` (it doesn't create a separate
  `'no-foo'` key), so the previous `isset()` check treated `--no-dry-run`
  as if `--dry-run` had been passed and quietly forced dry-run mode.
  Now reads the flag value via `WP_CLI\Utils\get_flag_value()`.

## [0.4.1] - 2026-05-04

A focused patch that overhauls the format-decision behaviour for
lossy sources. JPEGs and WebPs now genuinely benefit from the
operator's preferred lossy target instead of being recompressed in
place.

### Changed
- **JPEG and WebP sources now convert to the operator's `lossy_target`
  by default.** Previously they were recompressed in-place at
  `jpeg_quality` / `lossy_quality`, which left a lot of savings on
  the table for sites whose `lossy_target` is WebP (the default).
  The decision tree in the project tracker has documented this
  intent since M2; the M2 implementation simplified to in-place
  recompression and that simplification has rotted long enough.

  When the converted file ends up larger than the source, the
  orchestrator now retries with a recompress-in-source-format
  fallback before declaring the result discarded. So:

      Source    Primary attempt          Fallback (if primary fails)
      ------    ---------------          ---------------------------
      JPEG      → WebP @ lossy_quality   → JPEG @ jpeg_quality
      WebP      → AVIF @ lossy_quality   → WebP @ lossy_quality
      JPEG      (lossy_target=JPEG)      n/a — primary IS recompress
      PNG-opaq  → WebP @ lossy_quality   n/a — no lossless fallback
      PNG-alpha → WebP @ alpha_quality   n/a
      HEIC      → WebP @ lossy_quality   n/a — no HEIC encoder
      GIF       → WebP @ lossy_quality   n/a

  Only after BOTH primary and fallback yield larger-than-source do
  we record a skip-memo and discard. Net effect on the dev-host
  bulk-runner smoke test: a ~100 KB JPEG fixture that previously
  saved ~57 KB now saves ~85 KB by converting to WebP.

  New `Image_Processor::recompress_plan( $plan, $rules )` builds
  the fallback Plan; `Attachment_Processor::process()` orchestrates
  the retry. Existing JPEGs already processed under earlier
  versions are not re-run automatically (the bulk scanner still
  filters out attachments with `_tri_processed_at`); operators who
  want to re-optimise can use the **Optimize Now** row action or
  restore-then-rerun.

## [0.4.0] - 2026-05-04

Completes the Media Library admin surface (M8). All four row actions
ship; bulk Protect / Unprotect on upload.php; protection toggle on the
classic attachment edit screen and in the grid-mode modal; per-
attachment processing-log preview in the edit-screen meta box.

Bulk Restore and bulk Optimize are deliberately absent — see CHANGELOG
notes below.

### Added
- Row action: **Optimize Now** on image attachments. Runs
  `Attachment_Processor::process( $id, false )` live (always ignoring
  the global dry-run setting — a single deliberate click is treated as
  intent to actually mutate). Hidden when the attachment is protected;
  the AJAX handler also re-checks server-side as defense in depth.
- Row action: **Restore Original** on image attachments that have a
  `_tri_backup` record. Delegates to `Trash_Manager::restore()` —
  which (since 0.3.0) clears `_tri_processed_at` and
  `_tri_conversion_skipped` so the restored attachment is eligible
  for the bulk processor again.
- Bulk actions: **Tidy: Protect** / **Tidy: Unprotect** on
  `upload.php`. Mutates `_tri_protected` across selected image
  attachments; non-images and posts the operator can't edit are
  silently skipped. Success notice surfaces a one-line
  `_n()`-safe message after the redirect.
- Attachment edit-screen meta box ("Tidy Resize Images") on
  `post.php?post=N&action=edit`. Two pieces:
  - Protected checkbox saved via the `edit_attachment` hook with our
    own nonce + capability check.
  - Recent activity preview rendering up to five entries from
    `_tri_processing_log`, each with a colour-coded left border, the
    action label (Optimised / Discarded / Skipped / Errored /
    Planned), the timestamp, and the format change + savings.
- Grid-mode protection toggle via the `attachment_fields_to_edit`
  filter, so operators who never switch the Media Library to list
  mode can still mark images do-not-touch. A hidden
  `tri_protected_present` marker rendered alongside the checkbox
  lets the save handler distinguish "operator unticked the box"
  from "the filter fired without our field rendering" (HTML form
  convention is that an unchecked checkbox submits nothing).

### Not added (by design)
- **Bulk Restore.** Restore loses the optimised version; doing 50 in
  one click is a foot-gun. Restore stays single-row deliberate. See
  `feedback_destructive_ops_deliberate.md` in the auto-memory store
  for the full reasoning.
- **Bulk Optimize.** The dedicated Bulk page (Tidy Images → Bulk)
  with progress, abort, and the daily-cron variant is the right
  surface for batch optimisation.

### Changed
- Row-action class consolidated from the M8a-era
  `tri-row-action-protect` to a generic `tri-row-action`. Each link
  now carries `data-tri-action` (one of `protect`, `optimize`,
  `restore`) which the JS handler maps to the appropriate
  `wp_ajax_*` action. Single click delegate handles all three;
  busy-state CSS rule applies uniformly.
- `verify_ajax_request()` helper extracted in
  `Media_Library_Hooks` to dedupe the nonce + capability + post-id
  validation across the three AJAX endpoints.
- Live UI updates after AJAX actions are deliberately partial:
  Protect/Unprotect toggles its own label; Restore Original removes
  its own row-action span; Optimize Now resets its label and updates
  the Tidy column. The freshly-applicable "Restore Original" link
  after a successful Optimize won't appear without a page refresh —
  documented v1 limitation; live row-action reconciliation would
  require parsing WP's separator-laden span wrapping.

## [0.3.0] - 2026-05-04

A focused release covering the Media Library list-mode surface, an
architectural refactor consolidating the per-attachment commit pipeline,
and seeded translations for eight locales. Also fixes a real bug where
attachments restored from the Trash were silently kept out of subsequent
bulk runs, and adds a "Restore & protect" variant for the
do-not-touch-on-restore workflow.

### Added
- Seeded translations: POT plus eight locales (de_DE, el_GR, en_GB,
  es_ES, fr_FR, it_IT, nl_NL, pl_PL) generated by our DeepL-driven
  plugin-translation tool against the v0.2.0 strings. These are a
  starting point — not hand-reviewed — that operators or later
  passes through the tool can refine.
- New shared `Attachment_Processor` service class encapsulating the
  end-to-end backup → execute → swap → regenerate-intermediates →
  search-replace → mark-processed pipeline. Returns a single Result
  shape consumed by Upload_Handler, Bulk_Processor, and (in M8b)
  the "Optimize Now" row action. Search-replace now runs
  unconditionally on filename changes (no-op for fresh uploads with
  no DB references; uniform contract for third-party hooks).
- Per-attachment processing log (`_tri_processing_log` meta).
  Last 5 entries, newest first, written by Attachment_Processor.
  Constant was declared in M1; M8a adds the writer. Reader (the M8b
  meta box) follows.
- "Tidy" column on the Media Library list view (upload.php). Up to
  four state icons per row with tooltips: protected (lock),
  processed (yes-alt), original-in-trash (backup), and
  conversion-skipped (warning). Empty state renders an em-dash.
  Grid mode is intentionally unsupported in v1 — see project
  tracker M8 notes for the rationale and the planned
  `attachment_fields_to_edit` follow-up for grid users.
- Protect / Unprotect row actions on image attachments. Single
  toggle link, capability-checked at render and AJAX layers, with
  per-request nonce. The AJAX response carries both the new label
  and the freshly-rendered Tidy column HTML so the JS handler can
  swap row-action label and column cell in one round trip without
  a full page reload. Vanilla JS / fetch — no jQuery dependency.
  Bulk-action versions and the other two row actions ("Optimize
  Now", "Restore Original") are deferred to M8b.

### Fixed
- `Trash_Manager::restore()` now clears the gating meta
  (`_tri_processed_at` and `_tri_conversion_skipped`) as part of a
  successful restore. Previously the bulk scanner's "skip already-
  processed" SQL filter kept restored attachments out of subsequent
  runs even after the file had been reverted — so an operator who
  restored an image to retry under different settings would see no
  effect on the next bulk pass. The `_tri_processing_log` history
  is intentionally retained as a round-trip record.
- New "Restore & protect" button on each Trash row (alongside the
  existing Restore and Purge). Same restore plumbing, plus sets
  `_tri_protected=1` on success so the restored attachment is
  exempt from future runs. Operator intent is now explicit at click
  time: "give it back to me eligible" (Restore) vs "give it back,
  hands off" (Restore & protect). New admin-post handler
  `tri_trash_restore_protect`; reuses the existing per-attachment
  nonce.

### Changed
- Stateless helpers `now_formatted()`, `compute_final_path()`, and
  `delete_intermediate_files()` consolidated into
  `functions-private.php`. Upload_Handler and Bulk_Processor lost
  their private copies as part of the Attachment_Processor
  extraction. Trash_Manager and Skip_Memo retain their own
  `now_formatted` for now — out of scope for the current refactor;
  earmarked for M10 polish.
- Re-entry guard for the upload-time pipeline moved off
  Upload_Handler's hook-fiddling and onto a static
  `Attachment_Processor::is_running()` flag the upload handler
  consults. Cleaner dependency direction now that
  Attachment_Processor is the shared commit pipeline.

## [0.2.0] - 2026-05-03

First substantive release. The plugin now has a complete Settings UI, an
Image Processor that can plan and execute conversions safely, an
originals Trash with restore/purge, an Upload Handler, a serialised-data-
aware DB Search & Replace, and an interactive Bulk Processor with a
daily cron variant.

### Added
- Daily cron variant for the bulk processor:
  `Tidy_Resize_Images\run_bulk_cron()` is registered against the
  `tri_bulk_cron` hook, which is itself scheduled (daily, with a
  one-hour delay from activation) by `tri_plugin_activate()` in the
  entry-point file. `tri_plugin_deactivate()` clears the schedule on
  deactivation. Each tick processes up to `DEF_CRON_BATCH_SIZE = 20`
  candidates so large libraries are spread incrementally over many
  days without spiking server load. Honours the operator's dry-run
  setting.
- Smoke-test runner `dev-notes/smoke-tests/bulk-runner.php`:
  inserts two synthetic attachments (large alpha PNG + smaller
  JPEG), runs count_candidates, then a dry batch followed by a live
  batch, verifies post-state (`_tri_processed_at` set, MIME / file
  extension correct), and confirms the second `count_candidates`
  excludes the just-processed fixtures. Run with `wp eval-file
  <path>`.
- Bulk runner JS driver in `assets/admin/tri-admin.js`:
  - Async AJAX loop (5 attachments per batch) calling
    `wp_ajax_tri_bulk_step` until `done=true`
  - Confirms before live runs, runs dry without confirmation
  - Updates progress bar (capped at 100%), totals table, and
    appends colour-coded log rows (committed=green, planned=blue,
    skipped=grey, discarded=amber, errored=red)
  - Stop button cancels further batches; in-flight request
    completes
  - Network errors surface to the status line
  - HTML escaping for any operator-supplied strings (attachment
    titles)
- Bulk admin page under Tidy Images → Bulk:
  - Server-renders the upfront candidate count via
    `Bulk_Processor::count_candidates()`
  - Shows current dry-run + backup-originals settings inline
  - Pre-run warning banner about marking logos / brand assets as
    do-not-touch
  - Two start buttons (dry / live), Stop button, progress bar,
    totals, log table — all driven by the JS module
- Admin AJAX endpoints `tri_bulk_count` and `tri_bulk_step` on
  `Admin_Hooks`. Both nonce-checked against `tri_bulk_action` and
  capability-gated to `manage_options`. Step endpoint clamps the
  batch limit to 1..50 server-side.
- `Bulk_Processor` class: the headline workflow. Two static methods:
  `count_candidates()` returns the upfront total; `run_batch(
  $cursor, $limit, $dry_run )` processes up to `$limit` attachments
  with `ID > $cursor` and returns a Result containing totals, the
  next cursor, a `done` flag, and a per-attachment log.
  Cursor-based pagination is robust against deletions and resumable
  across calls. Scan filters in SQL: image MIMEs only; skips
  protected attachments and those already touched
  (`_tri_processed_at` exists). Skip-memo (`_tri_conversion_skipped`)
  is filtered in PHP per-attachment because the settings_hash lives
  inside a serialised meta. Per-attachment work mirrors
  `Upload_Handler::commit_mutation()` — backup → execute → swap →
  regenerate intermediates → search-replace if filename changed
  → mark `_tri_processed_at`. Honours dry-run.
- Smoke-test runner `dev-notes/smoke-tests/search-replace.php`:
  exercises raw + JSON-escaped post_content rewrites, serialised
  postmeta (top-level + nested), JSON-encoded postmeta, _tri_* meta
  preservation, dry-run mode, and `rewrite_attachment_rename` pair
  derivation. Run with `wp eval-file <path>`.
- `Trash_Manager::restore()` now performs a reverse search-replace
  when the backup record's `filename_changed=true` flag is set
  (i.e. the processor renamed the file during the original
  conversion). Captures pre-restore metadata before deleting the
  converted files, restores the file, then calls
  `Search_Replace::rewrite_attachment_rename()` to revert DB
  references from the converted state back to the restored state.
  Honours the operator's search-replace scope toggles via
  `Settings::sr_scope()`.

  End-to-end smoke test on dev host: 4000×3000 PNG uploaded →
  Upload_Handler converts to WebP-scaled → post manually created
  with WebP URL in content → restore() flips file back to PNG and
  rewrites the post content. Both the PNG file and the rewritten
  URL verified in the same call.

- Search-replace scope toggles on the Behaviour tab. Two checkboxes
  (`tri_behaviour_sr_posts` and `tri_behaviour_sr_postmeta`), both
  default-on, controlling which tables are rewritten when a file is
  renamed. `Settings::sr_scope()` helper returns the scope array
  ready for `Search_Replace::rewrite()` consumers (Trash_Manager,
  Bulk_Processor).
- `Search_Replace::rewrite_attachment_rename( $id, $old_meta, $new_meta, $scope, $dry_run )`:
  derives every `(old_url, new_url)` rename pair by comparing
  before/after `_wp_attachment_metadata` arrays — full-size + every
  intermediate size whose basename has changed + the WP-core
  `original_image` (when present and renamed) — then calls `rewrite()`
  for each pair and accumulates a single combined Report. The
  combined Report adds `attachment_id`, `pairs_processed`, and
  `pairs` fields. Intended for the M5 / M7 / M8 commit step when a
  processor changes a file's MIME.
- `Search_Replace` class: rewrites references to a renamed attachment
  URL across `wp_posts.post_content` and `wp_postmeta.meta_value`.
  Two URL forms handled at every string leaf — raw
  (`https://site.tld/...`) and JSON-escaped
  (`https:\/\/site.tld\/...`) — to cover values stored inside
  Elementor JSON, Gutenberg blocks, ACF flexible content, etc.
  Postmeta values are unserialised, recursively walked, and
  reserialised to preserve PHP serialisation. Our own `_tri_*`
  meta keys are skipped to avoid mutating backup state. Always
  supports a `dry_run` mode that produces the same Report shape
  with no DB writes. Returns a Report with per-table
  rows_examined / rows_changed / samples (capped at 10 per table).
  v1 scope: posts + postmeta only — `wp_options` and multisite
  tables are deferred.
- Smoke-test runner `dev-notes/smoke-tests/upload-handler.php`:
  inserts a synthetic 4000×3000 PNG with alpha + noise, triggers
  `wp_generate_attachment_metadata`, reports the post-processing
  state, runs the restore round-trip and verifies the file is
  back to .png. Run with `wp eval-file <path>`.
- `Upload_Handler` full processing pipeline on
  `wp_generate_attachment_metadata`. Pre-condition guard checks
  (context, protected flag, dry-run, skip-memo) live in
  `should_process()`; the work lives in `run_pipeline()` and
  `commit_mutation()`. Honours per-attachment protection, dry-run,
  and skip-memo settings. Backs up before mutation (when
  `backup_originals=true`); records skip-memo on
  result-larger-than-source discards; sets `filename_changed=true` on
  the backup record when MIME conversion changed the filename;
  regenerates intermediate sizes for the new file via
  `wp_create_image_subsizes()` (with self-unhook to avoid recursion);
  marks `_tri_processed_at`.
- `Upload_Handler::compute_final_path()` derives the destination path
  by swapping the source extension to match the target MIME (no
  rename when target equals source; treats `.jpg`/`.jpeg` as
  equivalent).

### Fixed
- `Trash_Manager::restore()` now calls `wp_create_image_subsizes()`
  directly instead of `wp_generate_attachment_metadata()`. The latter
  fires the `wp_generate_attachment_metadata` filter, which would
  cause `Upload_Handler::process_after_metadata()` to treat the
  just-restored file as a fresh upload and re-process it back to the
  converted format. Caught by the M5.2 end-to-end smoke test.

### Added
- Smoke-test runner `dev-notes/smoke-tests/trash-roundtrip.php`:
  exercises backup → idempotent re-backup → modify-then-restore →
  re-backup → purge against a synthetic attachment. Run with
  `wp eval-file <path>`.
- Trash POST handlers wired through admin-post.php:
  `tri_trash_restore` and `tri_trash_purge`. Each handler verifies
  capability (`manage_options`), attachment ID, and per-attachment
  nonce (`tri_trash_action_<id>`) before delegating to
  `Trash_Manager::restore()` / `::purge()`, then redirects back to
  the Trash page with a `tri_notice=` query param consumed by the
  template's flash-message rendering.
- Trash admin page (`admin-templates/trash-page.php`) under
  Tidy Images → Trash submenu. Lists trashed attachments with
  thumbnail, original vs current size/dims, savings, trashed-at
  timestamp, and per-row Restore / Purge actions (admin-post.php with
  per-attachment nonces). Empty state surfaces an explanatory notice;
  rows where `filename_changed=true` warn the operator that DB
  references may be stale until M6 search-replace lands.
- `Admin_Hooks` registers the Trash submenu with same-slug "Settings"
  override so the auto-generated duplicate parent entry is replaced
  with a meaningful label. Asset enqueueing extended to cover the
  Trash page.
- `Trash_Manager::list_trashed()` and `Trash_Manager::count_trashed()`
  query helpers for the admin page (and future Status counts /
  WP-CLI scan).
- `Trash_Manager` class (static API): backs up an attachment's current
  file to `wp-content/uploads/tri-trash/{year}/{month}/{id}-{ts}-{basename}`,
  records a restore receipt in `_tri_backup` post meta, and provides
  `restore()` / `purge()` to reverse or discard. `backup()` is
  idempotent (no-op if a backup already exists for the attachment);
  `restore()` deletes current file + intermediate sizes, moves the
  trash file back, regenerates `_wp_attachment_metadata` (and sub-size
  files) via `wp_generate_attachment_metadata()`. DB content
  references for renamed files are deferred to M6 (Search_Replace) —
  the `filename_changed` flag in the backup record will let the Trash
  admin page warn when restoring such an attachment.
- Status tab (`admin-templates/settings-tabs/status.php`): read-only
  view of detected GD/Imagick capabilities (with a per-MIME table),
  attachment counts (total / processed / protected / has-backup /
  conversion-skipped), and the current settings hash. An
  explanatory "no processing has run yet" notice appears at the top
  while the tracking-meta-based counts are all zero, so operators
  understand that's expected during early-milestone use.
- Behaviour tab (`admin-templates/settings-tabs/behaviour.php`):
  dry-run mode toggle, EXIF stripping toggle (default on), originals
  backup toggle (default on), trash retention days input (0 disables
  auto-purge), and an always-skip MIME checkbox list with all seven
  known image MIMEs. SVG and GIF are default-checked (vector and
  animated formats are out of v1 scope).
  The DB search-replace scope controls (mentioned in the M3 tracker
  entry) are deliberately deferred to M6 — surfacing UI without the
  underlying implementation would be a foot-gun.
- Format tab (`admin-templates/settings-tabs/format.php`): lossy
  target + quality, alpha-preserving target + quality, JPEG
  recompression quality. Target dropdowns are runtime-capability-gated
  — AVIF options render with `disabled` and an explanatory tooltip
  when the host's GD/Imagick build cannot write AVIF, so operators see
  the option exists but understand why it is unavailable.
- Expert mode placeholder on the Format tab: a callout explaining that
  Expert mode (a from→to mapping matrix) is planned, with reasoning
  for why Simple/Auto mode covers most use cases.
- Limits tab (`admin-templates/settings-tabs/limits.php`): max longest
  edge (px) and max file size (bytes) inputs, both clamped to ranges
  defined by `MIN_EDGE`/`MAX_EDGE` and `MIN_BYTES`/`MAX_BYTES`. The
  byte input shows a `size_format()` helper line ("Current value: 512
  KB") so operators can sanity-check without doing arithmetic.
- Settings page restructured to load per-tab partials from
  `admin-templates/settings-tabs/<slug>.php`, falling back to a
  "coming soon" placeholder for tabs whose partial doesn't exist yet.
  Single form spans all tabs — one `Save Changes` button persists
  everything via the standard `options.php` submission flow.
- Tabbed settings page shell (`admin-templates/settings-page.php`) with
  four tabs: Limits, Format, Behaviour, Status. URL-hash navigation
  (`#limits`, `#format`, ...) so the active tab persists across reloads
  and is shareable via deep-link. Form fields land in subsequent
  milestones.
- Admin asset pipeline: `assets/admin/tri-admin.css` and
  `assets/admin/tri-admin.js`. `Admin_Hooks::enqueue_assets()` hooks
  into `admin_enqueue_scripts` and is scoped to the settings page only
  (matches the `toplevel_page_tidy-resize-images` hook suffix). The
  JS uses class-based selectors and is scoped to `.tri-settings` so we
  don't interfere with other nav-tab-wrappers in the WP admin.
- `Image_Processor::from_settings()` static factory: builds a ruleset
  by reading from a `Settings` instance (defaulting to the
  orchestrator's shared instance). Returns the same shape as
  `default_rules()`, so the processor itself doesn't care whether rules
  came from constants or from operator-saved options. `max_bytes`,
  `dry_run`, and `backup_originals` are intentionally excluded — those
  are scanner / wrapper-layer concerns.
- `Settings` class: registers every plugin option with the WordPress
  Settings API (one wp_options row per setting), with per-option
  sanitisation callbacks that clamp ints to MIN_/MAX_ ranges, validate
  target MIMEs against allow-lists, and use `filter_var(...
  FILTER_VALIDATE_BOOLEAN)` for bools. Provides `get()` with
  constant-default fallback and `all()` for the full settings array.
  Settings is wired in `Plugin::run()` to register on `admin_init`.
- Range constants `MIN_EDGE`/`MAX_EDGE`, `MIN_BYTES`/`MAX_BYTES`,
  `MIN_QUALITY`/`MAX_QUALITY`, `MIN_TRASH_RETENTION_DAYS`/`MAX_…` in
  `constants.php`.
- Static helpers `Settings::lossy_target_mimes()`,
  `Settings::alpha_target_mimes()`, `Settings::known_image_mimes()`
  for sanitisation and form rendering.
- Smoke-test runner `dev-notes/smoke-tests/processor-roundtrip.php`:
  exercises `plan()` and `execute()` against three synthetic images
  (large alpha PNG, tiny JPEG, SVG) covering the main branches of the
  decision tree. Run with `wp eval-file <path>`.
- `Capabilities` class: runtime detection of GD/Imagick and per-MIME
  read+write support for JPEG, PNG, WebP, AVIF, GIF, and HEIC.
  Used by the image processor to gate AVIF/HEIC behaviour and by the
  future Status tab and `wp tidy-images caps` command.
- `Image_Processor::plan()`: takes a source path and a ruleset, returns
  a Plan describing what *would* happen — no filesystem mutation. Plan
  shape is `{action, target_mime, quality, max_edge, strip_exif, reason,
  source_meta}`. The decision flows through the new `tri_format_decision`
  filter so external code (e.g. a future Expert mode mapping matrix)
  can override without subclassing. Includes an early MIME detector
  (wp_check_filetype with mime_content_type fallback) so excluded
  vector formats like SVG are caught before any raster decode attempt.
- `Skip_Memo` class: per-attachment memoisation for the
  "result-larger-than-source" rule. Stores `_tri_conversion_skipped`
  meta containing reason, attempted target MIME, attempted-at timestamp
  (Y-m-d H:i:s T), and a settings hash. `Skip_Memo::should_skip(id,
  hash)` returns true only when a memo exists AND its hash matches the
  current settings hash — operator changes to encoding settings
  invalidate memos automatically.
- `Image_Processor::settings_hash()`: pure static helper that hashes
  the subset of rules affecting encoded output bytes (lossy/alpha
  targets and qualities, jpeg quality, strip_exif). Excludes max_edge
  (only relevant when no resize occurred — already implied by the memo
  trigger), excluded_mimes, and dry-run flag.
- `Image_Processor::execute()`: carries out the transform described by
  a Plan. Resizes (if max_edge set), encodes to target_mime at the
  configured quality, optionally strips EXIF — all into a temp path
  under `get_temp_dir()`. Implements the "result-larger-than-source AND
  no dimension change → discard" rule (the discarded-output Result has
  `committed=false` and `reason='result_larger_than_source'`, ready for
  the M2.5 memoisation marker). Returns a Result with success flag,
  committed flag, output path/meta, savings (bytes + percent), and
  error message on hard failure.
- `Image_Processor::default_decision()`: the Simple/Auto branch table.
  PNG-with-alpha → alpha-target; PNG-opaque/JPEG/WebP/HEIC/static-GIF →
  lossy-target (with HEIC capability-gated and AVIF auto-falling-back to
  WebP if the host can't write AVIF); animated GIF and SVG → skip.
- `Image_Processor::default_rules()`: compiles the default ruleset from
  the `DEF_*` constants. M3 will add `from_settings()` to read from
  `wp_options`.
- `Image_Library` class: thin wrapper around `WP_Image_Editor` with raw
  GD/Imagick reach-through. Exposes:
  - `get_meta()` — mime, dims, bytes, has_alpha, is_animated. Alpha is
    detected by parsing format headers (PNG IHDR, WebP VP8X) so we don't
    pay the full decode cost just to answer the question.
  - `resize( $max_edge )` — proportional, no-op if already within limit.
  - `encode( $mime, $quality, $strip_exif, $tmp_path )` — writes the
    transformed image to a temp path. Strips EXIF/XMP/IPTC via
    `Imagick::stripImage()` when requested (GD encoding strips by default).
  - `close()` — release resources.
- Project scaffolding: entry file in the root namespace, namespaced classes
  under `includes/`, constants in `constants.php`, helpers in
  `functions-private.php`.
- `Plugin` orchestrator with lazy-loaded `Admin_Hooks` collaborator and
  hook registration gated on `is_admin()` to keep front-end overhead minimal.
- Top-level admin menu entry ("Tidy Images") with placeholder settings page.
- Conflict detection: `Admin_Hooks::render_notices()` surfaces an admin
  notice when known competing image-optimization plugins (Imsanity, EWWW,
  ShortPixel, Smush, Optimole, reSmush.it, TinyPNG, Converter for Media)
  are active alongside this plugin. We never deactivate them — only inform.
- `phpcs.xml` configured against the WordPress Coding Standards with
  `tidy_resize_images` / `tri` / `Tidy_Resize_Images` prefixes.
- `readme.txt` for WordPress.org distribution, `README.md` for GitHub
  (with badges and links into `docs/`), `LICENSE` (GPLv2).
- `dev-notes/00-project-tracker.md` capturing the milestone plan and
  cross-cutting design decisions (AVIF policy, format-decision tree,
  failed-conversion memoisation, DB search-replace scope).
