# Getting started

Tidy Resize Images fixes three kinds of problem in the Media Library:

- **Oversized dimensions.** Images uploaded at a needlessly high resolution are resized to a
  configurable longest edge
- **Oversized files.** Images that are the right size but bloated (a 4 MB PNG that should be
  a 400 KB WebP) are recompressed
- **Unsuitable formats.** PNG and HEIC are converted to WebP, or AVIF where the server
  supports it; JPEGs are recompressed in place

Every original it changes is backed up first and can be restored. A dry-run mode shows what
would change before anything does.

## Requirements

- WordPress and PHP at or above the versions in the plugin header (`Requires at least`,
  `Requires PHP`); WordPress refuses to activate it below them
- The GD or Imagick PHP extension. AVIF needs GD built with libavif, or Imagick with AVIF
  support; HEIC needs Imagick with libheif. `wp tidy-images caps` shows what the server can do

## Installing

1. Download `tidy-resize-images.zip` from the
   [latest release](https://github.com/headwalluk/tidy-resize-images/releases/latest)
2. In the admin, go to **Plugins → Add New → Upload Plugin**, upload the zip and activate it
3. Open **Tidy Images** in the admin menu to check the settings

Later versions arrive through the normal WordPress update screen. **View details** in the plugin's row
on the Plugins screen describes it and lists the changes in recent versions.

If another image optimizer is active (Imsanity, EWWW, ShortPixel, Smush and others), the
plugin shows a notice. It never deactivates another plugin; deactivate the other one yourself
so uploads aren't processed twice.

## Next steps

- [Brand new site](use-cases/new-site.md): settings to start with, and handling uploads as they
  arrive
- [Inherited site full of old, oversized images](use-cases/inherited-site.md): the bulk
  workflow
- [FAQ](faq.md)
