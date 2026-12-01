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
bundled profile (`assets/icc/sRGB.icc`) *before* stripping. The output is then genuinely sRGB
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
