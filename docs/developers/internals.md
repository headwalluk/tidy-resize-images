# Internals

How parts of the plugin work, and why, for anyone changing its code. The public extension
surface is in [hooks-and-filters.md](hooks-and-filters.md).

## Skip memo

When converting an image would make the file larger, the result is discarded and the
attachment gets a skip memo (`_tri_conversion_skipped`) so later runs don't retry it. The memo
records a hash of the processing rules (`get_rules_hash()`), and is ignored once the hash no
longer matches, so changing a setting re-admits memoised images.

The hash covers every rule that changes the encoded bytes: `max_edge`, both targets and
qualities, `jpeg_quality` and `strip_exif`.

- `max_edge` is included because the "larger than source" rule applies even when the image
  was resized; a discard can follow directly from the resize dimensions, so a new `max_edge`
  must allow another attempt
- `excluded_mimes` is left out: it decides *whether* an image is processed, not how
- `dry_run` is left out: it has no effect on output bytes

## The queue

A pending image is unprotected and unprocessed. `Bulk_Processor` leaves some of them out, in the
query rather than while processing, so they don't use up a batch or inflate the count
(`get_left_out_conditions()`):

- `excluded_mime`: its type is always skipped
- `excluded_folder`: `_wp_attached_file` starts with an excluded folder. `is_in_excluded_folder()` is
  the same test in PHP, for uploads and agents. Both ignore case, as the database does
- `skip_memo_match`: its skip memo holds the current settings hash, matched inside the serialised memo
- `source_unreadable`: `_tri_failed_at` is less than 30 days old. The mark expires because a missing file
  can be a storage fault that passes; any other result clears it. A failed backup sets no mark, since
  a full disk is temporary

Candidates and these counts add up to every pending image.

Other images are examined but never marked: animated GIFs, HEICs the server can't read, anything a
`tri_format_decision` filter skips. The filter can change at any time, so they aren't remembered.
Instead the daily run saves its place (`tri_bulk_cursor`) and starts again at the end, so they can't
hold up the rest.

On 12,000 images, the counts together took about 35 ms.

**Who may process an excluded folder:** a person choosing an image (Optimize Now, WP-CLI with IDs)
overrides the setting, which is a guardrail for automatic runs. An agent chooses images too, but it
counts as automation unless the operator says otherwise.

## Colour profiles

`Imagick::stripImage()` removes every embedded profile, the ICC colour profile included, not
only the EXIF, XMP and IPTC the plugin means to drop. Browsers read an untagged image as sRGB,
so stripping the profile from a wide-gamut file reinterprets its pixels through a narrower
gamut: the stored RGB numbers don't change, only their meaning, and the image looks flat.
ProPhoto RGB sources (often from Lightroom exports) are the worst case, rendering with about
41% less chroma across typical photographic colours.

So `Image_Library::normalise_profile_and_strip_metadata()` converts the pixels to sRGB with the
bundled profile (`assets/icc/sRGB2014.icc`) *before* stripping, and both happen on the editor's open
image *before* it is encoded. The output is then genuinely sRGB
and renders correctly untagged, and the profile bytes can go. If the conversion fails, the
original profile is put back: a slightly larger image beats one with the wrong colour. Images
with no profile are already read as sRGB and are left alone.

Stripping also removes the EXIF orientation tag, so the image is rotated to it first, with
WordPress's `maybe_exif_rotate()` (JPEG only). If that fails, the metadata is kept.

GD writes no metadata or profile, so with GD there is nothing to strip, and no sRGB conversion.

## Encoding

Each output is compressed once. Up to 2.1.2 the finished file was reopened to strip it and written
again, a second lossy pass at the encoder's default quality.

`WP_Image_Editor::save()` discards the quality set on the editor when the target format differs from
the source, and asks the `wp_editor_set_quality` and `jpeg_quality` filters for a new one.
`save_at_quality()` hooks both, last, for the length of the save, so the plan's quality wins over a
site's own filters. Sizes WordPress makes afterwards use WordPress's quality, not the plan's.

For a lossless WebP source the editor forces quality 100 whatever the target, so the editor is told
the source is a PNG when converting it to another format. A lossless WebP recompressed as WebP stays
lossless.

## Bulk actions

The Media Library's bulk actions are only Protect and Unprotect. Bulk Optimize belongs on the
Bulk page (Tidy Images → Bulk), which has progress, a stop button, a trial run and the daily
cron. Bulk Restore is on the Trash page, where the selection is deliberate and the confirmation
names the count: restoring throws away the optimised version, so it shouldn't be one click
away from the Media Library's selection checkboxes.

## File names

A conversion swaps the extension in place (`photo.png` becomes `photo.webp`), so two sources with
one stem want the same name: `photo.jpg` beside `photo.png`, or `photo.jpg` uploaded again after
the first was converted, which WordPress allows because the first `photo.jpg` is gone.
`get_available_final_path()` adds a number (`photo-1.webp`) when the name is taken, which means
any of:

- the file exists
- a file exists that WordPress would name after it (`photo-300x200.webp`, `photo-scaled.webp`),
  unless it is one of the attachment's own
- another attachment records the path, even if its file is missing
- the attachment's own main file or sizes are shared with another attachment. This applies to a
  recompress in the same format too, which would otherwise overwrite the shared file

A number is added only when needed, so most names are unchanged. `wp_unique_filename()` isn't
used because it always numbers names ending in `-scaled`.

Old sizes the theme no longer registers are regenerated under the new file's stem, so a free stem
means free size names.

Two attachments can share files: translation plugins duplicate attachments that way, and versions
before 2.1.2 could cause it by overwriting. `get_paths_used_by_others()` checks the main file,
sizes and unscaled original of every other attachment, and `delete_attachment_files()` deletes only
what nobody else uses. If the database can't answer, every file counts as in use. Paths are compared
with symlinks and `.` segments resolved, since a migration can leave two spellings of one path.

`publish_file()` moves a file to a new name by first creating an empty file there in exclusive mode,
which fails if the name exists. So a file that appears after the check, an ordinary upload included,
is never overwritten: a conversion picks another name, and a restore stops.

Not covered: a plugin that makes WordPress write sizes in another format
(`image_editor_output_format`), or lowers the big-image threshold below the maximum edge, can make
WordPress write names the check doesn't look for.

## One request at a time

Cron, the Bulk page, WP-CLI and an upload can all run at once, and a name that is free when checked
could be taken before the file is moved. `acquire_file_lock()` takes a MySQL named lock
(`GET_LOCK()`) around each live conversion, restore and purge, so only one runs at a time on a site.
The database releases it if the request dies, so it can't be left behind as an option or lock file
can. A request waits up to 30 seconds, then reports `busy` and leaves the image as it was. A bulk run
ends at the first `busy`; the image is still a candidate for the next. If another run finished the
same image during the wait, it is skipped as `already_processed`.

The lock belongs to the database connection, which can time out during a long encode, so it is
checked again (`renew_file_lock()`) just before files move. A database that can't provide the lock
(some clusters reject `GET_LOCK()`) also gives `busy`, with the database's own error: changing images
without it isn't safe.

## Search-replace

When a conversion renames a file (`photo.png` → `photo.webp`), `Search_Replace` rewrites every
URL of the attachment and its sizes in `wp_posts.post_content` and `wp_postmeta.meta_value`,
both raw and JSON-escaped (`https:\/\/…`, as Elementor and the block editor store them).
Serialised meta is unserialised (`allowed_classes => false`), walked, and serialised again so
string lengths stay correct. The plugin's own `_tri_` meta is never rewritten: it records
original paths.

It also runs when only the size names change: recompressing `photo-scaled.webp` renames
`photo-300x200.webp` to `photo-scaled-300x200.webp`. An old file with no replacement, such as a
size larger than the new image or the unscaled original, has its links sent to the new full-size
file. A restore can't tell those links from ordinary full-size ones, so it points them at the
restored full-size file.

Links to a file another attachment still uses are left alone. A bare URL doesn't say which
attachment it meant, and the file is still there, so the link works. Once the last of the sharers is
converted, the remaining links follow it.

Finding the rows: a leading-wildcard `LIKE` can't use an index, so the database checks every
condition against every row, and the cost is rows × conditions. One `LIKE` per URL is about 24
conditions for an attachment with 12 sizes, which took around 12 s on a 5,900-row Elementor
library. All of an attachment's URLs share a prefix (upload directory and file stem), so the
query matches on that one prefix, raw and JSON-escaped: two conditions however many sizes
there are, about 1 s on the same library. The prefix match is a deliberate superset;
`rewrite_string()` then applies each exact pair to the rows it found.

`wp_options` and multisite tables are out of scope. An image referenced only from an option
(an SEO plugin's default share image, say) breaks when it is renamed; protect such images.

## Stored dates

From 2.0.0 every date the plugin stores is a Unix timestamp: `_tri_processed_at`, a backup
record's `trashed_at`, a skip memo's `attempted_at`, and each processing-log entry's `at`. 1.x
stored formatted strings (`2026-05-04 18:32:11 BST`). There is no migration:
`parse_stored_time()` reads both, so old records keep working, including for trash retention.
The admin shows dates in the site's date and time format; `wp tidy-images trash list` keeps
the 1.x format so scripts parsing it don't break.

## Trash

Before an original is changed it is copied to
`wp-content/uploads/tri-trash/{year}/{month}/{attachment_id}-{timestamp}-{basename}`; the ID
and timestamp keep names unique when an image is backed up again after a purge. The
`_tri_backup` meta records the paths, MIME type, size and dimensions, and `filename_changed`
when a conversion renamed the file. The old size files are backed up too, with the full metadata,
so a restore puts back sizes the theme no longer registers. If any of these copies fails, nothing
is changed.

A backup always holds the first original, and processing an image again keeps it. A run that is
discarded or fails purges the backup only while the live file is still identical to it.

A restore is refused, and the backup kept, when a path it would write to belongs to another
attachment or holds a different image.

Restoring copies each backed-up file beside its target, and each current file it will replace, then
renames the backups into place, the main file last. If any step fails, the replaced files are put
back and the backup is kept. Only then are the replaced
files deleted, the old metadata written back, the URL rewrites reversed, and `_tri_processed_at` and
the skip memo cleared, so the image is a candidate again. A size the backup lacks is regenerated
from the original, or dropped from the metadata if it can't be. Purging deletes the backup files and record and prunes empty directories.
Uninstalling never deletes the trash.

The Trash page and `trash list` search the original filename and sort by the trashed date. Both are
inside the serialised record, so `Trash_Manager` picks them out in SQL (`get_record_field_sql()`).
Separate meta keys would need a migration and could drift from the record. On 10,000 records of 5 KB,
sorting took 0.5 s and searching 0.2 s.

A record whose backup file is missing can't be restored. The Trash page marks it and offers to remove
the record; nothing removes it automatically before retention does, because a moved site can still hold
the file at another path.

The retention purge ignores the dry-run setting, which governs changes to images, not the age
of backups. A retention of 0 turns it off.

## Finding images

`Image_Finder` backs the `find-images` ability. For `used_by_post_ids` it collects, for each post
(any post type, up to 100):

- the featured image (`_thumbnail_id`)
- images attached to the post (`post_parent`)
- the WooCommerce product gallery (`_product_image_gallery`)
- in `post_content` and Elementor's `_elementor_data`: `wp-image-N` classes, `data-id`
  attributes, `[gallery ids="…"]`, the `id`, `mediaId` or `ids` attributes of core image,
  cover, media-text and gallery blocks, and Elementor image controls
- upload URLs in that content, raw or JSON-escaped: size and `-scaled` suffixes are removed
  and the rest looked up with `attachment_url_to_postid()`, at most 200 distinct URLs per post

Every candidate ID is then checked to be an image attachment by the main query, so an ID that
points at something else drops out. Images referenced only from options, widgets or theme
settings are not found.

The other filters run in one `WP_Query`. Size filters (`min_bytes`, `min_longest_edge`) need
the attachment metadata, so up to 2,000 images matching the other filters are loaded and
checked in PHP; `is_truncated` reports when there were more.
