# Bundled ICC profile

## `sRGB2014.icc` (3,024 bytes)

The colour profile every optimised image is converted *to* before its metadata is stripped.
See `docs/developers/internals.md`, "Colour profiles", for why the conversion is needed and
why the profile ships with the plugin rather than being read from the host.

**Source.** `sRGB2014.icc` (description `sRGB2014`, copyright tag "Copyright International
Color Consortium, 2015") from the ICC's sRGB profiles page,
https://registry.color.org/rgb-registry/srgbprofiles, downloaded 2026-12-01, SHA-256
`384b832de3412066743b52a75ee906b6fb9fb8d9e09e936fc2c43223815c6e0a`. It is bundled unchanged.

**Licence.** The ICC's terms for profiles it owns
(https://registry.color.org/profile-library/#license): "This profile is made available by the
International Color Consortium, and may be copied, distributed, embedded, made, used, and sold
without restriction. Altered versions of this profile shall have the original identification
and copyright information removed and shall not be misrepresented as the original profile."

**Checked against the profile it replaced.** 1.x bundled Ghostscript's compact `srgb.icc`.
Representative colours converted from ProPhoto RGB and from Adobe RGB (1998) through both
profiles agree to 0/255 on every channel, so the switch changes no output.
