# Tidy Resize Images

[![Version](https://img.shields.io/github/v/release/headwalluk/tidy-resize-images?label=version&color=blue)](https://github.com/headwalluk/tidy-resize-images/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.2+-purple.svg)](https://www.php.net/)
[![WordPress](https://img.shields.io/badge/WordPress-6.9+-21759B.svg)](https://wordpress.org/)
[![License](https://img.shields.io/badge/license-GPL--2.0+-green.svg)](LICENSE)

Tidy Resize Images keeps the WordPress Media Library lean. It resizes oversized images,
converts unsuitable formats (PNG and HEIC to WebP, or AVIF where the server supports it) and
recompresses bloated files. Every original it changes is backed up and can be restored, and a
dry-run mode shows what would change first.

It is for site operators whose Media Library has grown without limit, often on a site they
inherited, who want it fixed without losing the ability to undo. Logos and brand artwork can
be marked "do not touch". Everything in the admin is also available through WP-CLI.

## Documentation

### Site owners and operators

- [Getting started](docs/getting-started.md): what it does, requirements, installing
- [Brand new site](docs/use-cases/new-site.md): settings to start with, handling uploads as
  they arrive
- [Inherited site](docs/use-cases/inherited-site.md): the bulk workflow for a library full of
  old, oversized images
- [WP-CLI reference](docs/wp-cli.md): every command, with examples
- [AI agents](docs/ai-agents.md): letting an AI agent find and convert images, over REST or MCP
- [FAQ](docs/faq.md)

### Developers

- [Internals](docs/developers/internals.md): how parts of the plugin work, and why
- [Hooks and filters](docs/developers/hooks-and-filters.md): the public extension surface
- [Abilities API](docs/developers/abilities.md): every ability, its input and output
- [Changelog](CHANGELOG.md): every release

## Licence

GPL v2 or later. See [LICENSE](LICENSE).
