# Tidy Resize Images — Claude Context

WordPress plugin for keeping the Media Library lean. Resizes oversized
uploads, converts unsuitable formats (PNG → WebP/AVIF, HEIC → WebP),
and recompresses bloated files. Originals are backed up to a Trash
directory and can be restored. Operators mark assets "do not touch" to
exempt logos and brand artwork. Full WP-CLI surface mirrors the admin UI.

Built to fill the gaps in Imsanity (file-size-only problems and an
originals restore path).

## Read these first

1. **`dev-notes/00-project-tracker.md`** — current milestone, active TODO,
   completed work, and the "Notes for Development" section that captures
   cross-cutting decisions (AVIF policy, format-decision tree, failed-
   conversion memoisation, DB search-replace scope, HEIC handling).
   Always start here.
2. **`.github/copilot-instructions.md`** — portable WordPress coding
   standards (file structure, security, WP integration, JS patterns).
   Authoritative for everything not specific to this plugin.
3. **`dev-notes/patterns/`** — reusable patterns for tabs, settings,
   database migrations, caching, templates, AJAX.
4. **`dev-notes/workflows/`** — phpcs setup and the commit workflow.

## Hard constraints

These override anything else and must never be violated:

- **No `shell_exec` / `exec` / `proc_open` / `system`.** PHP GD or
  Imagick extensions only — never the ImageMagick CLI.
- **No Composer.** Plugin must work from a clean checkout.
- **No `declare(strict_types=1)`.** Per house style.
- **All templates code-first** (`printf`/`echo`) — never inline HTML
  with PHP snippets.
- **`phpcs` must be clean** before any commit.
- **Never auto-deactivate another plugin** in any code path. Surface a
  notice and let the operator decide.

## This plugin's conventions

- **Namespace:** `Tidy_Resize_Images` (all classes inside `includes/`).
- **Prefixes:** `tri_` for global symbols, `TRI_` for global constants,
  `Tidy_Resize_Images\` for namespaced symbols.
- **Entry-point file** (`tidy-resize-images.php`) stays in the **root**
  namespace so plugin path/version constants are reachable everywhere
  without qualification. Only classes inside `includes/` are namespaced.
- **Stateless helpers** live in `functions-private.php` (namespaced),
  not in single-purpose collaborator classes. Prefer a function over a
  one-method class.
- **When refactoring, delete the old code.** Do not leave commented-out
  implementations as breadcrumbs — phpcs flags them and they rot.
- **No single-character variable names.** Never `$i`, `$j`, `$k`, `$n`,
  etc. — they read as a lazy habit and hurt legibility. Name the thing:
  a loop over strings uses `while ( $string_index < $number_of_strings )`,
  an accumulator is `$match_length`, a temp is `$candidate`. This applies
  to loop counters especially, where the temptation is strongest.
- **Single-Entry Single-Exit (SESE) is a strong preference, not a hard
  rule.** Early returns are fine for guard clauses (auth checks, nonce
  failures, missing/invalid inputs at the top of ajax handlers). Avoid
  multiple returns inside loops or branching logic — that's where SESE
  pays off, because tracing which path produced a value becomes
  painful with several scattered `return` statements. (NB:
  `.github/copilot-instructions.md` states SESE as a strict rule; this
  CLAUDE.md is the more accurate source for this project.)
- **Public API for other plugins (if ever needed):** create
  `functions.php` in the plugin root, in the **root namespace**, with
  `tri_`-prefixed functions. Reserved — we expect hooks and filters
  (`tri_format_decision` and friends) to cover most extensibility
  needs, so this file may never be created.

## Architectural philosophy

- **Testable in isolation.** Service classes (Image_Processor,
  Trash_Manager, Search_Replace) take inputs and return reports — no
  implicit DB or filesystem state, no mid-call I/O surprise. The
  hook-registration layer (`Plugin::run`) wires services to WordPress.
- **Filter-driven decisions.** Anywhere we decide *what to do*, the
  result is filterable so operators or third-party code can override.
  Example: `tri_format_decision`.
- **Plan / Result as associative arrays**, never value objects — keeps
  the filter chain simple and serialisable.
- **Image processor uses the temp-file model.** `execute()` produces a
  transformed file at a temp path and returns the path; the on-disk
  swap, DB rewrites, and backup happen in later steps (Trash_Manager
  and Search_Replace). This makes dry-run trivial: just don't swap.
- **Image library backend is a thin wrapper** that defaults to
  `WP_Image_Editor` but drops to raw GD/Imagick when we need encoder
  knobs WP doesn't expose (WebP `method`, AVIF `speed`, HEIC reading).
- **Originals are sacred.** Every destructive path backs up the source
  before touching it, unless the operator explicitly disables backups.
- **Dry-run is first-class** for every destructive operation.

## Project-specific environment

- **File ownership:** plugin files are owned by `web-user:www-data`
  (the dev-site apache user). Shell user is `developer` (in `www-data`
  group). Git requires `safe.directory` configured for developer to
  operate on the repo.
- **Imsanity coexistence:** Imsanity (and 7 other image optimizers) are
  detected and surface a notice but **never auto-deactivated**. For dev
  work, deactivate Imsanity first via `wp plugin deactivate imsanity`.
- **Dev site:** https://dev.example.com/ — docroot
  `/path/to/wordpress/`. Run `wp` from the docroot.
- **GitHub:** `git@github.com:headwalluk/tidy-resize-images.git`,
  default branch `main`.

## Common commands

```bash
# Code standards (run from plugin directory).
phpcs
phpcbf
phpcs --report=summary

# WP-CLI (run from /path/to/wordpress/).
wp plugin activate tidy-resize-images
wp plugin deactivate tidy-resize-images
wp plugin list --status=active
wp eval 'echo TRI_PLUGIN_VERSION;'
```

## Workflow

- **Track progress in `dev-notes/00-project-tracker.md`.** Tick boxes
  when work completes; move tasks into "Active TODO" when starting them.
- **Write CHANGELOG.md entries under `[Unreleased]`** for any user-
  visible change.
- **Commit cadence:** small, logical commits (e.g. `feat: capability
  detection`, `feat: image_processor plan/execute skeleton`) — not one
  giant per-milestone commit. Easier to bisect and review.
- **Pre-commit checklist:** `phpcs` clean → stage **specific files**
  (never `git add .`) → commit with a HEREDOC message.

## Authoritative file map

| Purpose                              | File / directory                              |
| ------------------------------------ | --------------------------------------------- |
| Plugin entry point                   | `tidy-resize-images.php`                      |
| Path/version constants (root ns)     | `tidy-resize-images.php` (`define()`)         |
| Plugin constants (namespaced)        | `constants.php`                               |
| Stateless helpers (namespaced)       | `functions-private.php`                       |
| Orchestrator / hook registration     | `includes/class-plugin.php`                   |
| Admin menu, notices, asset enqueueing| `includes/class-admin-hooks.php`              |
| Admin page templates (code-first)    | `admin-templates/`                            |
| Project tracker (read first!)        | `dev-notes/00-project-tracker.md`             |
| Coding standards                     | `.github/copilot-instructions.md`             |
| WP.org plugin readme                 | `readme.txt`                                  |
| GitHub readme                        | `README.md`                                   |
| Changelog                            | `CHANGELOG.md`                                |
| Operator/developer docs              | `docs/` (populated late in project)           |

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
