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

## Colour profiles

`Imagick::stripImage()` removes every embedded profile, the ICC colour profile included, not
only the EXIF, XMP and IPTC the plugin means to drop. Browsers read an untagged image as sRGB,
so stripping the profile from a wide-gamut file reinterprets its pixels through a narrower
gamut: the stored RGB numbers don't change, only their meaning, and the image looks flat.
ProPhoto RGB sources (often from Lightroom exports) are the worst case, rendering with about
41% less chroma across typical photographic colours.

So `Image_Library::normalise_profile_and_strip_metadata()` converts the pixels to sRGB with the
bundled profile (`assets/icc/sRGB2014.icc`) *before* stripping. The output is then genuinely sRGB
and renders correctly untagged, and the profile bytes can go. If the conversion fails, the
original profile is put back: a slightly larger image beats one with the wrong colour. Images
with no profile are already read as sRGB and are left alone. SVG is skipped; stripping XML
metadata is a different problem.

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
what nobody else uses. If the database can't answer, every file counts as in use.

Not covered: a plugin that makes WordPress write sizes in another format
(`image_editor_output_format`), or lowers the big-image threshold below the maximum edge, can make
WordPress write names the check doesn't look for.

## One request at a time

Cron, the Bulk page, WP-CLI and an upload can all run at once, and a name that is free when checked
could be taken before the file is moved. `acquire_file_lock()` takes a MySQL named lock
(`GET_LOCK()`) around each live conversion and each restore, so only one runs at a time on a site.
The database releases it if the request dies, so it can't be left behind as an option or lock file
can. A request waits up to 30 seconds, then reports `busy` and leaves the image as it was; a batch
stops at the first `busy`. If another run finished the same image during the wait, it is skipped as
`already_processed`.

WordPress doesn't take this lock when it saves an upload, so an upload that claims a name in the
moment between the check and the move can still collide.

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

A backup always holds the first original. Processing an image again keeps it, and a run that is
discarded or fails removes only a backup it made itself.

A restore is refused, and the backup kept, when a path it would write to belongs to another
attachment or holds a different image.

Restoring copies each backed-up file beside its target, then renames them into place, the main file
last. If any step fails, the current image and the backup are both kept. Only then are the replaced
files deleted, the old metadata written back, the URL rewrites reversed, and `_tri_processed_at` and
the skip memo cleared, so the image is a candidate again. A size the backup lacks is regenerated
from the original, or dropped from the metadata if it can't be. Purging deletes the backup files and record and prunes empty directories.
Uninstalling never deletes the trash.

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
