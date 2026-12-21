# AI agents

Tidy Resize Images can let an AI agent work on your Media Library through the WordPress
Abilities API, over the REST API or MCP. The agent can find images, preview conversions, run
them in small batches, mark images do-not-touch and undo conversions.

The point is grouping you could never set up in advance. An agent can work out which images
matter (the images on your top ten landing pages, the products in one category, everything
Nigel uploaded in the last two weeks) and convert exactly those, using other tools to choose
the posts and this plugin to do the images.

It is **off by default**.

## Turning it on

**Tidy Images → Settings → Behaviour**: tick *Allow AI agents (Abilities API)* and save.

The agent connects as a WordPress user, usually with an
[Application Password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).
Only users who can manage options (administrators, on a standard site) can use the abilities. A
developer can change that with the
[`tri_abilities_capability`](developers/hooks-and-filters.md#tri_abilities_capability) filter.

For MCP, install the [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin.
The abilities are marked public, so its default server offers them to any connected agent.

## What an agent can do

| Ask | Ability |
|-----|---------|
| Which formats can this server write? Is AVIF available? | `get-capabilities` |
| What quality and target format will conversions use? Are backups on? | `get-configuration` |
| Which images do these pages use? Which PNGs over 1 MB were uploaded this month? Which images haven't been converted yet? | `find-images` |
| What happened to this image? Is its original backed up? | `get-image-status` |
| What would converting these images do? | `plan-images` |
| Convert these images | `process-images` |
| Never touch these logos / let these be converted again | `protect-images`, `unprotect-images` |
| Undo the conversion of these images | `restore-images` |

Every name starts with `tidy-resize-images/`. Developers: the full reference, with every field,
is [Abilities API](developers/abilities.md).

## Safeguards

- **Dry run by default.** `process-images` and `restore-images` only report what they would
  do unless the agent passes `dry_run: false`
- **Backups must be on.** A live conversion is refused while *Backup originals to Trash* is off,
  so everything an agent converts can be put back from **Tidy Images → Trash** or with
  `restore-images`
- **Small batches.** An agent can convert or restore at most *AI agent batch size* images per
  call (Settings → Behaviour, default 10). Keep it small enough to finish within your server's
  request time limit; large images take longer
- **Explicit IDs only.** There is no "convert everything": an agent names every image it works on.
  Use the Bulk page or WP-CLI for whole-library runs
- **Protected images are skipped**, as they are everywhere else
- **Excluded folders are off limits** unless you allow them. An agent that asks for an image in one
  is told it was skipped, and why. To let agents process specific images there, tick *AI agents and
  excluded folders* (Settings → Behaviour)
- **Not available to agents:** purging the trash, changing settings, and deleting the plugin's
  data. Those stay with you, on the Settings and Trash pages and in WP-CLI

## Example requests

- "Find the images used by the pages in the main menu that are larger than 500 KB, show me what
  converting them would save, then convert them."
- "Protect every image whose file name contains *logo*."
- "Convert the gallery images of the products in the *Summer* category."
- "Undo yesterday's conversions of the images on the About page."

## Security

An administrator's Application Password can already do far more through WordPress's own REST
API than these abilities add. Treat it like the administrator's password: give the agent its
own user where you can, and revoke the Application Password (**Users → Profile → Application
Passwords**) if it may have leaked.

## See also

- [Getting started](getting-started.md)
- [WP-CLI reference](wp-cli.md)
- [Abilities API](developers/abilities.md) *(for developers)*
