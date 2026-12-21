# CLAUDE.md

Repository: public

Follows the **headwall-wp-plugin** skill, which holds the shared conventions: PHP style,
templates, logging, comments, public-contract rules, testing, release and the GitHub updater.
Load it before working on this plugin. This file holds only what is specific to Tidy Resize
Images.

## Project Overview

Tidy Resize Images keeps the Media Library lean. It resizes oversized uploads, converts
unsuitable formats (PNG → WebP/AVIF, HEIC → WebP) and recompresses bloated files. Originals
are backed up to a trash directory and can be restored. Operators mark assets "do not touch"
to exempt logos and brand artwork. A WP-CLI surface mirrors the admin UI. It fills the gaps
Imsanity leaves: file-size-only problems and a restore path for originals.

- **Namespace:** `Tidy_Resize_Images` · **Text domain:** `tidy-resize-images`
- **Prefixes:** `tri_` (options, filters, cron hooks, AJAX actions, global functions),
  `_tri_` (post meta), `TRI_` (global constants). The short `tri_` prefix predates the skill
  and is stored data, so it stays
- **PHP / WordPress floor:** 8.2 / 6.9 from 2.0.0 (1.x shipped 8.3 / 6.2)
- **Image libraries:** GD and Imagick PHP extensions only

Work in progress, the plan and the decisions behind it are tracked privately, outside this
repository. The maintainer's agents read that first. `dev-notes/` (untracked) holds the test
harnesses and local working files.

## Hard constraints

- **No `shell_exec`, `exec`, `proc_open` or `system`.** GD or Imagick only, never the
  ImageMagick CLI
- **No Composer.** The plugin works from a clean checkout
- **Never deactivate another plugin** in any code path. Conflicting optimizers (listed in
  `CONFLICTING_PLUGINS`) get an admin notice; the operator decides
- **Originals are sacred.** Every destructive path backs up the source first, unless the
  operator has turned backups off
- **Dry run is first-class** for every destructive operation, in the admin UI and WP-CLI

## Architecture

- **Services take inputs and return reports.** `Image_Processor`, `Trash_Manager` and
  `Search_Replace` hold no hidden DB or filesystem state and do no I/O mid-call that the
  caller didn't ask for. `Plugin::run()` wires them to WordPress
- **Plan and result are associative arrays**, never value objects, so the filter chain stays
  simple and serialisable
- **Filter-driven decisions.** Wherever the plugin decides what to do, the result is
  filterable (`tri_format_decision`)
- **Temp-file model.** `Image_Processor::execute()` writes the transformed file to a temp path
  and returns it. The swap on disk, the database rewrite and the backup are later steps
  (`Attachment_Processor::commit()`), so a dry run just skips them
- **Image library wrapper** (`Image_Library`) defaults to `WP_Image_Editor` and drops to raw
  GD or Imagick for encoder settings WordPress doesn't expose (WebP `method`, AVIF `speed`,
  HEIC reading, sRGB conversion before stripping metadata)

### Request flow

1. **Upload:** `Upload_Handler` filters `wp_generate_attachment_metadata` and runs
   `Attachment_Processor` on the new attachment
2. **Bulk page:** AJAX (`tri_bulk_count`, `tri_bulk_step`) walks candidates in batches
   through `Bulk_Processor`
3. **Cron:** `tri_bulk_cron` (daily batch) and `tri_trash_cron` (trash retention purge)
4. **Abilities API:** nine `tidy-resize-images/*` abilities for AI agents over REST/MCP, when
   the setting is on (`Abilities`, `Image_Finder`; `docs/developers/abilities.md`)
5. **WP-CLI:** `wp tidy-images` (`scan`, `process`, `protect`, `unprotect`, `restore`, `caps`),
   `wp tidy-images trash`, `wp tidy-images settings`

`Attachment_Processor::process()` plans with `Image_Processor`, backs up with
`Trash_Manager`, swaps the file, regenerates metadata and rewrites URLs in posts and post
meta with `Search_Replace`.

### Key files

| File | Purpose |
|------|---------|
| `tidy-resize-images.php` | Header, path constants, requires, activation, run |
| `constants.php` | Option and meta keys, defaults, bounds, MIME types, conflicting plugins |
| `functions-private.php` | Namespaced helpers, cron callbacks |
| `includes/class-plugin.php` | Hook wiring and lazy getters |
| `includes/class-settings.php` | Settings registration and reads |
| `includes/class-image-processor.php` | Format decision tree (`tri_format_decision`), plan and execute |
| `includes/class-image-library.php` | GD / Imagick / `WP_Image_Editor` wrapper |
| `includes/class-attachment-processor.php` | One attachment end to end |
| `includes/class-trash-manager.php` | Backup, restore and purge of originals |
| `includes/class-search-replace.php` | Serialisation-aware URL rewrite in posts and post meta |
| `includes/class-skip-memo.php` | Memo of conversions that would grow the file |
| `includes/class-bulk-processor.php` | Candidate query and batch runner |
| `includes/class-abilities.php` | Abilities API registration, schemas, permission and executes |
| `includes/class-image-finder.php` | Media Library query for `find-images`, incl. images used by posts |
| `includes/class-media-library-hooks.php` | Media Library column, row and bulk actions, meta box |
| `includes/class-admin-hooks.php` | Admin menu, pages, notices, assets, admin-post and AJAX handlers |
| `includes/class-cli*.php` | WP-CLI commands |
| `admin-templates/` | Admin page templates |
| `includes/class-github-updater.php` | GitHub updates and *View details*; copied from Quick 2FA, fix it there first |
| `views/plugin-description.php` | The *View details* description: keep it in step with what the plugin does |

### Data storage

- **Options:** `tri_limits_*`, `tri_format_*`, `tri_behaviour_*` (settings); `tri_version`, `tri_bulk_cursor` (state)
- **Post meta on attachments:** `_tri_protected`, `_tri_processed_at`, `_tri_processing_log`,
  `_tri_backup`, `_tri_conversion_skipped`, `_tri_failed_at`
- **Files:** originals in `wp-content/uploads/tri-trash/{year}/{month}/`. Uninstall never
  deletes them
- **Cron:** `tri_bulk_cron`, `tri_trash_cron`

## Public Contracts

Besides the skill's general list:

- Filters `tri_format_decision`, `tri_abilities_capability`,
  `tri_abilities_can_process_excluded_folders`, `tri_updater_enabled`
  (`docs/developers/hooks-and-filters.md`)
- Ability names and their input/output fields (`docs/developers/abilities.md`)
- WP-CLI `wp tidy-images …` (`docs/wp-cli.md`)
- Admin page slugs `tidy-resize-images`, `tidy-resize-images-bulk`, `tidy-resize-images-trash`
- Every option and meta key above, and the `tri-trash` directory layout: a backup record
  stores the path, so changing the layout orphans existing backups

### High-Impact Code

No access control, money or personal data. The destructive paths are
`Attachment_Processor::commit()`, `Trash_Manager::restore()` / `purge()` and
`Search_Replace`: a bug there loses an original or breaks image URLs across a site.

## Testing

Eleven harnesses in `dev-notes/testing/`: `test-functions-private.php`, `test-settings.php`,
`test-hook-callbacks.php`, `test-image-library.php`, `test-processing.php`, `test-cli.php`,
`test-plugin-class.php`, `test-scan-queue.php`, `test-trash-page.php`, `test-view-details.php` (reads from GitHub) and `test-abilities.php` (needs
`abilities_enabled` on before WordPress loads).
Run each from the dev site's docroot with
`wp eval-file wp-content/plugins/tidy-resize-images/dev-notes/testing/<file>.php`; all must pass
before a release. `test-processing.php` creates, converts, restores and deletes real images and
posts. `test-plugin-class.php` runs uninstall.php with delete-data off only: the opted-in path
deletes every setting and record, so it is never run against a real site. Deactivate Imsanity on
the dev site first; it rewrites uploads too.

<!-- wp-translate:begin v=1.2.0 hash=751b99be6071ab747f45fadbc089c02f139112825fd9cae70999cab575105c52 -->
## Translating this plugin (wp-translate conventions)

This plugin's `.po`/`.mo` files are generated from source by
[wp-translate](https://github.com/headwalluk/wp-translate-tool), which
machine-translates strings with DeepL. Machine translation is only as good as
the strings you give it — follow these conventions when adding or editing
user-facing text.

### 1. Disambiguate short or ambiguous strings with `_x()`

DeepL handles full sentences well but guesses badly on short, context-free
labels. Give it context with `_x()` (or `esc_html_x()`, `_ex()`):

```php
// Ambiguous out of context — DeepL may read "Sent" as "late", "Folder" as "leaflet"
__( 'Sent', 'tidy-resize-images' );

// Disambiguated — the context is passed to the translator and to DeepL
_x( 'Sent', 'email delivery status', 'tidy-resize-images' );
_x( 'Folder', 'IMAP mailbox', 'tidy-resize-images' );
_x( 'Open', 'verb; button label', 'tidy-resize-images' );
```

The context (2nd argument) is never shown to users. Use it whenever a string is a
single word, a short label, or has more than one plausible meaning.

### 2. Use placeholders, never concatenation

Build dynamic text with `printf`/`sprintf` so the whole sentence translates as a
unit, and add a `translators:` comment to explain each placeholder:

```php
/* translators: %s is the user's display name */
printf( esc_html__( 'Welcome back, %s', 'tidy-resize-images' ), $name );
```

Never split a sentence across multiple translation calls — word order differs
between languages.

### 3. Use `_n()` for anything that can be counted

Never build a count-dependent sentence by hand, and never settle for a single
form that reads correctly only for one number. Languages differ in how many
plural forms they have — English and German have two, French treats 0 as
singular, Polish and Russian have three, Japanese has one, Arabic has six — and
`_n()` is the only way to express that.

```php
// Wrong — "1 reviews", and untranslatable into languages with other forms
printf( esc_html__( '%d reviews', 'tidy-resize-images' ), $count );

// Right — wp-translate fills every form the target locale needs
printf(
    esc_html( _n( '%d review', '%d reviews', $count, 'tidy-resize-images' ) ),
    $count
);
```

Keep the placeholder in **both** forms, even when the singular reads fine
without it (`'%d review'`, not `'One review'`) — some locales use the singular
slot for other numbers too.

For a short or ambiguous countable noun, use `_nx()` — the plural equivalent of
`_x()` — so the context reaches DeepL:

```php
// "Review" alone is ambiguous: critique? opinion? inspection?
_nx( '%d review', '%d reviews', $count, 'customer feedback on a company', 'tidy-resize-images' );
```

**Locales needing more than two forms will have their extra slots left empty for
a human translator.** DeepL supplies a singular and a plural; nobody can invent
Polish's third form from those, and wp-translate deliberately leaves it blank
rather than filling it with a plausible guess. Expect to see empty
`msgstr[2]` entries in `pl_PL` — that is correct behaviour, not a failure.

### 4. Acronyms and technical tokens

wp-translate keeps common acronyms (`TLS`, `API`, `SMTP`, `URL`, `ID`, `UTC`, …)
verbatim automatically. If you introduce an unusual acronym or product name that
must not be translated, keep it as its own standalone string so it is recognised,
or ask the maintainer to add it to the tool's acronym list.

### 5. Don't translate dates — let WordPress localise them

Never add month or day-of-week names (full or abbreviated) as translatable
strings. DeepL frequently mistranslates short forms like `Mon`, `Tue`, `Jan`,
`Feb` even with context hints. WordPress already ships locale-aware names — use
`$wp_locale`:

```php
global $wp_locale;
$wp_locale->get_month( $month_number );        // "January" (1-based)
$wp_locale->get_month_abbrev( $month_name );   // "Jan"
$wp_locale->get_weekday( $weekday_number );     // "Monday" (0 = Sunday)
$wp_locale->get_weekday_abbrev( $weekday_name ); // "Mon"
```

For formatted dates, prefer `wp_date()` / `date_i18n()`, which localise month and
day names automatically.

### 6. English source dialect

Write source strings in standard English. wp-translate handles English targets
locally (no DeepL): `en`/`en_US` use the source as-is, and `en_GB`/`en_AU`/… get
American spellings converted to British automatically (`color` → `colour`).

### Running wp-translate

After changing strings, regenerate translations:

```bash
wp-translate /path/to/this-plugin              # auto-detect locales from languages/
wp-translate /path/to/this-plugin en_GB,fr_FR  # explicit locales
wp-translate /path/to/this-plugin --dry-run    # preview; no API calls, no writes
```

Requires WP-CLI (`wp`) and a DeepL API key at `~/.config/deepl.env`. The tool
regenerates the `.pot` from source, translates new/changed strings for each
locale, and compiles the `.mo` files.
<!-- wp-translate:end -->
