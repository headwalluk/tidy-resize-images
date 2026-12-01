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
