# Bundled ICC profile

## `sRGB.icc` (2,576 bytes)

The colour profile every optimised image is converted *to* before its
metadata is stripped.

**Why it's bundled rather than read from the host.** Stripping an image's
ICC profile without first converting its pixels leaves wide-gamut data
untagged, and every browser then reads it as sRGB — which desaturates it
badly (see `Image_Library::normalise_profile_and_strip_metadata()`). The
conversion needs a real sRGB profile to target, and we cannot rely on one
existing at a predictable path on an arbitrary host. Falling back to
"skip the conversion" on hosts without a system profile would reintroduce
the exact bug on precisely the machines least likely to notice, so the
profile ships with the plugin.

**Provenance.** Taken from Ghostscript's ICC profile set
(`/usr/share/color/icc/ghostscript/srgb.icc` on Debian). Verified against
the larger lcms-generated profile in the `colord` package
(`/usr/share/color/icc/colord/sRGB.icc`, 16,508 bytes) by converting
representative photographic colours from ProPhoto RGB through both: the
two agree to **0/255 on every channel**. The compact profile is bundled
because it is 6× smaller at no accuracy cost.

**Replacing it.** Any valid sRGB profile works. `sRGB2014.icc` from
color.org is the canonical public-domain choice if this plugin is ever
distributed publicly and the Ghostscript profile's licensing needs to be
avoided.
