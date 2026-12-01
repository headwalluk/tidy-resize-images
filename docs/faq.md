# FAQ

## Does this replace Imsanity?

It can. Imsanity handles oversized dimensions well, but it doesn't act on file size alone and
has no way to restore an original. Tidy Resize Images does both, and converts formats too.
Deactivate Imsanity before activating this plugin so uploads aren't processed twice.

## Will my originals be lost?

No, unless you turn backups off. Every original the plugin changes is first moved to
`wp-content/uploads/tri-trash/{year}/{month}/`, and can be restored from **Tidy Images →
Trash**. Deleting the plugin leaves that directory in place.

## Is AVIF supported?

Yes, where the server's PHP supports it (GD with libavif, or Imagick with AVIF support). The
plugin checks at runtime and falls back to WebP otherwise.

## What happens when I delete the plugin?

By default, nothing is removed except its scheduled tasks: settings and per-image records
(protection flags, processing logs, backup records) stay, ready for a reinstall. To remove
them as well, tick **Settings → Behaviour → Uninstall** before deleting the plugin.

Backed-up originals in `wp-content/uploads/tri-trash/` are never deleted by uninstalling.
Purge them from **Tidy Images → Trash** first if you want them gone.
