# Abilities API

Tidy Resize Images registers nine abilities with the WordPress Abilities API (WordPress 6.9+),
in the `tidy-resize-images` category, when **Settings → Behaviour → Allow AI agents** is on.
Site operators: see [AI agents](../ai-agents.md).

Ability names, input fields and output fields are public contracts. They change only with a
major version, and a field is added rather than renamed.

## Calling them

Read-only abilities are called with `GET` and take their input in the `input` query parameter;
the others are called with `POST` and a JSON body `{"input": {…}}`.

```
GET  /wp-json/wp-abilities/v1/abilities/tidy-resize-images/find-images/run?input[states][]=candidate&input[limit]=20
POST /wp-json/wp-abilities/v1/abilities/tidy-resize-images/process-images/run
     {"input": {"ids": [123, 124], "dry_run": false}}
```

From PHP:

```php
$ability = wp_get_ability( 'tidy-resize-images/find-images' );
$result  = $ability instanceof WP_Ability ? $ability->execute( array( 'used_by_post_ids' => array( 42 ) ) ) : null;
```

Over MCP, the MCP Adapter's default server lists them through its `discover-abilities` tool and
runs them through `execute-ability`. Every ability sets `meta.mcp.public` (and `meta.public`,
read by WordPress 7.1+).

Dates are ISO 8601 in UTC (`2026-11-23T09:56:36+00:00`); `null` means none is recorded.

## Permission

The caller needs `manage_options`, or the capability returned by
[`tri_abilities_capability`](hooks-and-filters.md#tri_abilities_capability). A refusal is
`tri_ability_forbidden`, which the Abilities API reports as `ability_invalid_permissions`.

## Read-only abilities

### `tidy-resize-images/get-capabilities`

No input. Returns `gd` and `imagick` (booleans: extension loaded) and `formats`, a list of
`{ mime, gd, imagick, is_supported }`. `is_supported` is false when neither library can write
the format.

### `tidy-resize-images/get-configuration`

No input. Returns `max_longest_edge`, `lossy_target`, `lossy_quality`, `alpha_target`,
`alpha_quality`, `jpeg_quality`, `strip_metadata`, `excluded_mime_types`,
`is_backup_enabled`, `is_site_dry_run`, `trash_retention_days`, `rewrites_post_urls`,
`rewrites_meta_urls` and `batch_max`. `is_site_dry_run` governs uploads and bulk runs only;
abilities follow their own `dry_run` input.

### `tidy-resize-images/find-images`

All inputs optional; filters combine with AND. Results are in ID order.

| Input | Type | Meaning |
|-------|------|---------|
| `ids` | integer[] | Only these attachments |
| `used_by_post_ids` | integer[] (≤ 100) | Only images these posts use; see [Finding images](internals.md#finding-images) |
| `uploaded_by` | integer or string | User ID, login name or email; unknown is `tri_user_not_found` |
| `uploaded_after`, `uploaded_before` | string, ISO 8601 | Upload date range, inclusive |
| `mime_types` | string[] | Formats, e.g. `image/png` |
| `min_bytes` | integer | File at least this size |
| `min_longest_edge` | integer | Longest side at least this many pixels |
| `states` | string[] | Any of `unprocessed`, `processed`, `protected`, `unprotected`, `has_backup`, `skip_memo`, `candidate` (unprocessed and unprotected); all must hold |
| `limit` | integer, 1–200 | Default 50 |
| `offset` | integer | Default 0 |

**Output:** `total` (matches before paging), `offset`, `is_truncated`, `images` (image records).
With a size filter, at most 2,000 images matching the other filters are checked for size;
`is_truncated` is true when there were more.

**Image record:** `id`, `title`, `file`, `url`, `mime`, `width`, `height`, `bytes`, `uploaded`,
`author_id`, `is_protected`, `is_processed`, `processed_at`, `has_backup`, `has_skip_memo`,
`is_candidate`, `is_in_excluded_folder` (from 2.4.0), `used_by` (which of the requested `used_by_post_ids` use it; otherwise empty).

### `tidy-resize-images/get-image-status`

**Input:** `id` (required). Not an image attachment: `tri_image_not_found`.

**Output:** the image record, plus `history` (up to five processing-log entries, newest first:
`at`, `action`, `reason`, `source_mime`, `target_mime`, `savings_bytes`), `original` (the
backed-up original's `mime`, `bytes`, `width`, `height`, `file`, `backed_up_at`,
`filename_changed`; `null` when there is no backup) and `skip_memo` (`reason`,
`attempted_target`, `attempted_at`; `null` when none).

### `tidy-resize-images/plan-images`

**Input:** `ids` (required, ≤ 50). **Output:** a batch result, every row `planned` or `skipped`.

## Abilities that change things

| Ability | Annotations | Input |
|---------|-------------|-------|
| `tidy-resize-images/process-images` | destructive | `ids` (≤ batch size), `dry_run` (default **true**) |
| `tidy-resize-images/restore-images` | destructive | `ids` (≤ batch size), `dry_run` (default **true**) |
| `tidy-resize-images/protect-images` | idempotent | `ids` (≤ 100) |
| `tidy-resize-images/unprotect-images` | idempotent | `ids` (≤ 100) |

The batch size is **Settings → Behaviour → AI agent batch size** (1–50, default 10), reported
as `batch_max` by `get-configuration`. More IDs than that is `tri_batch_too_large`; nothing is
processed. `process-images` with `dry_run: false` while backups are off is
`tri_backups_disabled`; nothing is processed.

An image in an excluded folder is skipped with the reason `excluded_folder`, by `plan-images` too,
unless the operator or the
[`tri_abilities_can_process_excluded_folders`](hooks-and-filters.md#tri_abilities_can_process_excluded_folders)
filter allows it. `get-configuration` reports `excluded_folders` and `can_process_excluded_folders`.
`is_candidate` and the `candidate` state still mean unprocessed and unprotected, wherever the image is.

`process-images` runs each image through the same pipeline as the Bulk page: back up, convert,
discard a larger result (recording a skip memo), swap in, rewrite URLs. `restore-images` puts
the original back and reverses the URL rewrites; the image becomes a candidate again.

**Batch result** (also `plan-images`): `dry_run`, `counts` (number of rows per action),
`bytes_saved`, and `results`, one row per requested ID: `id`, `title`, `action`, `reason`,
`error`, and for processing `source_mime`, `target_mime`, `quality`, `savings_bytes`,
`savings_percent`.

| `action` | Meaning |
|----------|---------|
| `committed` | Converted |
| `discarded` | The result was larger; the image is skipped on later runs (`skip_memo`) until settings change |
| `planned` | Dry run: would happen |
| `skipped` | Not done; `reason` says why (`protected`, `not_an_image`, `no_backup`, `excluded_mime`, `excluded_folder`, `skip_memo_match`, `already_processed`, `already_protected`, …) |
| `errored` | Failed; `error` says why, and the PHP error log has detail. `reason` `busy` means another request was changing images; try again |
| `protected`, `unprotected`, `restored` | Done |

## Not exposed

Purging or emptying the trash, changing settings, deleting the plugin's data and whole-library
runs. Those stay in the admin and WP-CLI.
