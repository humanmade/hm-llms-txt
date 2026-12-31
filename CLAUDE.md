# llms.txt plugin

A WordPress plugin that serves an llms.txt file for every site on a multisite network. It must run on Altis (Human Made's hosting) and on any standard WordPress host.

Design and research: https://claude.ai/artifact/7wWioeFgaAYdFZ7xWnAVdZ (private; covers Yoast SEO's implementation and the reasoning behind each architecture decision).

## Architecture decisions

Settled 23 October 2026. Ask before diverging from any of these, or from the detailed decisions in `.claude/rules/`. Each rule file loads when a file it covers is opened, so read the matching one before planning a change in its area:

- `routing-and-cache.md`: the rewrite rule, the query var, non-public sites, cache lifetimes and Batcache.
- `rebuilds.md`: scheduling, change triggers, overlapping rebuilds and the inputs hash.
- `lifecycle.md`: activation, deactivation, which sites are built, and uninstall.
- `selection-and-settings.md`: which posts and terms are listed, Yoast SEO, the template and the settings page.
- `release.md`: `build/` and the `release` branch.

These hold everywhere:

- Each site serves its own file at its own home path: `example.com/fr/llms.txt` on a subdirectory network.
- Never write a physical file. Store each site's generated text in that site's options table (autoload off), read through the object cache.
- Never rebuild during a web request. Rebuild in a background job scheduled per site.
- Posts are opt-in: nothing is listed until an editor ticks "Include in llms.txt".
- Never call `purge_cdn_paths()`: it purges the path for every domain on the network, and Altis bills beyond 1,000 purged paths a month.

## Conventions

- The slug is `llms-txt`: hook prefix `llms_txt_`, namespace `LlmsTxt`, main file `llms-txt.php`, text domain `llms-txt`. Every filter and action uses the prefix and is listed in the README.
- Never write a fully qualified `\LlmsTxt\…` name (settled 30 November 2026). Import namespaces with `use LlmsTxt\Settings;` and call `Settings\get()`. For the root namespace's own constants and functions, import it with `use LlmsTxt;` and write `LlmsTxt\META_INCLUDE` or `LlmsTxt\is_enabled()`, as altis-cloud does with `use Altis;`. Never `use const` or `use function`: HM's handbook advises against `use function`, and the HM ruleset's `PSR2R.Namespaces.UseInAlphabeticalOrder` and `PSR12.Files.FileHeader.IncorrectOrder` cannot both pass once a file has one.
- Code comments and docblocks don't mention Yoast SEO as a source or comparison. The exception is the Yoast integration module, whose docblocks may say they read Yoast SEO data.

## Altis constraints

From `altis-cloud/docs/limitations.md` and related docs in the humanmade/altis-cloud repo.

- The filesystem is read-only outside `wp_upload_dir()`, and `WP_Filesystem` is unsupported.
- Uploads live in S3 behind a stream wrapper, so no page render may read from the filesystem.
- Web requests time out at 60 seconds. Background jobs run on Cavalcade for up to an hour.
