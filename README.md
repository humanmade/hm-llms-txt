# HM llms.txt

A WordPress plugin that serves an [llms.txt](https://llmstxt.org/) file on every
site of a network, listing the posts editors choose. Each site has its own file
at its own home path, such as `example.com/fr/llms.txt`. Nothing is listed until
an editor ticks **Include in llms.txt**.

Requires WordPress 7.1, PHP 8.4 and pretty permalinks. With plain permalinks the
file is only at `/?llms_txt=1`. Yoast SEO is optional.

## What it adds

- **Include in llms.txt**: a checkbox in the Summary panel of the block editor,
  on posts and pages by default. The classic editor does not have it.
- **Settings → llms.txt**: a settings page on each site.
- **llms.txt column**: on each post list with the checkbox, showing what is
  listed and why a ticked post is not. A filter above the list does the same.
- **Bulk Edit**: an llms.txt field to include or exclude many posts at once.
  Posts set to noindex in Yoast SEO are skipped when including.
- **`wp llms-txt regenerate`**: a WP-CLI command that rebuilds the file.

## What gets listed

A ticked post is listed when all of these hold:

- It is published and has no password.
- Yoast SEO does not set it to noindex. The checkbox cannot be ticked while it does.
- It was published in the last 12 months. This applies to posts, not to pages or
  other post types.
- It is within its post type's limit, which is 5 by default. The most recently
  modified posts come first.

With **Cornerstone content** on, Yoast SEO's cornerstone content is listed first
and can be older than 12 months. It still counts towards the limit.

The llms.txt column shows the state of each ticked post:

| Status | Meaning |
| --- | --- |
| ✅ Listed | In the file |
| 🚫 llms.txt is off for this site | **Enable llms.txt** is off, or the site is not public |
| 🚫 Not published | A draft, or scheduled, private or in the bin |
| 🚫 Password protected | Left out until the password is removed |
| 🚫 Set to noindex in Yoast SEO | Yoast SEO keeps it out of search |
| 🚫 Published more than 1 year ago | Past the age limit for its type |
| ⏳ Waiting for the first build | The site has no file yet |
| ☑️ with no text | Over the type's limit, or ticked since the last build |

## What the file contains

The file is written from a Markdown template on **Settings → llms.txt**. A line
such as `{{posts}}` is replaced by links, and the heading above it names the
section:

```markdown
# Site title

This file lists the main content of this site for large language models (LLMs), with a link to each page and a short description of it.

## Pages
{{pages}}

## Posts
{{posts}}

## Categories
{{categories}}
```

- **Post types**: each link has the post's Yoast SEO meta description, or its
  excerpt when there is none.
- **Taxonomies**: the 5 terms with the most posts, for each public taxonomy.
- **Optional**: a link to the sitemap index, always last.

A section with no links is left out, along with its heading. See
[Template](docs/template.md) for how tokens are named and what is removed from
the text.

## Settings

Each site has its own, under **Settings → llms.txt**:

| Setting | Default | Meaning |
| --- | --- | --- |
| Enable llms.txt | On | Off returns a 404 and stops rebuilds |
| Enable while search engines are discouraged | Off | Serves the file on a site that is not public, which returns a 404 without it. Greyed out on a public site |
| Template | The one above | The Markdown the file is written from. Clear it to restore the default |
| Post types with the checkbox | Posts, Pages | Public post types that use the block editor and support `custom-fields` |
| Most listed | 5 | The limit for each ticked post type, from 1 to 50 |
| Categories | All ticked | Untick a category to leave it out |
| Cornerstone content | Off | Lists Yoast SEO's cornerstone content first. Needs that feature on in Yoast SEO |
| Optional section | On | Links the sitemap index |

The settings from Template down stay editable while the file is off, so a site
can prepare its template before serving it. A notice under the two switches
says why the file is off.

## When the file updates

A background job rebuilds the file 5 minutes after a change to something it
shows. The CDN then keeps its old copy for up to 5 minutes, and browsers keep
theirs for up to an hour.

A post you unpublish therefore stays in the file for up to 10 minutes, or 15 if a
rebuild was already running. To remove it sooner, rebuild the file, then purge
the site's `llms.txt` path from your CDN:

```sh
wp llms-txt regenerate                         # this site, now
wp llms-txt regenerate --url=example.com/fr/   # another site, now
wp llms-txt regenerate --network               # every site, in the background
```

The text is stored in the site's options table, never on disk, so the plugin runs
on hosts with a read-only filesystem such as Altis. See
[Rebuilds and caching](docs/rebuilds.md) for every change that triggers a rebuild.

## Yoast SEO

With Yoast SEO active, the plugin uses its meta descriptions, noindex settings and
sitemap. Post types and taxonomies that Yoast SEO keeps out of search are left
out. To use core's data instead, see `llms_txt_use_yoast` below.

Yoast SEO has an llms.txt feature of its own, which writes a file to disk on a
single site. The web server sends that file before WordPress runs, so turn the
feature off. The admin shows a warning while it is on.

## Filters

A filter overrides the matching setting. `llms_txt_post_types` is the exception.

### `llms_txt_post_types`

Which post types have the checkbox, in section order. Defaults to `page` and
`post`. It applies until the site saves its settings page, and then the saved
choice is used.

```php
add_filter( 'llms_txt_post_types', fn (): array => [ 'page', 'post', 'recipe' ] );
```

A post type without `custom-fields` support is dropped, because WordPress would
not save the tick.

### `llms_txt_posts_per_type`

The most posts listed for a post type, from 1 to 50. Defaults to the limit on the
settings page.

```php
add_filter(
	'llms_txt_posts_per_type',
	fn ( int $limit, string $post_type ): int => $post_type === 'recipe' ? 20 : $limit,
	10,
	2
);
```

### `llms_txt_max_age`

How long after publishing a post can be listed, in seconds. Defaults to a year for
`post` and `0`, no limit, for everything else.

```php
add_filter( 'llms_txt_max_age', '__return_zero' );
```

### `llms_txt_query_args`

The `WP_Query` arguments that select posts. `$group` is `cornerstone` or `recent`.

```php
add_filter(
	'llms_txt_query_args',
	static function ( array $args, string $post_type, string $group ): array {
		if ( $post_type === 'post' ) {
			$args['category__not_in'] = [ 12 ];
		}

		return $args;
	},
	10,
	3
);
```

Drafts and password-protected posts stay out whatever this returns. Run
`wp llms-txt regenerate` after deploying a change to it, because the plugin cannot
detect one.

### `llms_txt_link_description`

The text after a link. Defaults to the Yoast SEO meta description, or the excerpt.
Return plain text.

```php
add_filter(
	'llms_txt_link_description',
	static function ( string $description, int $post_id, string $post_type ): string {
		return $post_type === 'recipe' ? (string) get_post_meta( $post_id, 'summary', true ) : $description;
	},
	10,
	3
);
```

### `llms_txt_sections`

The sections of the file, before they are escaped. This adds one above Optional:

```php
add_filter(
	'llms_txt_sections',
	static function ( array $sections ): array {
		$section = [
			'type'    => 'list',
			'heading' => 'Support',
			'links'   => [
				[
					'text'        => 'Help centre',
					'url'         => 'https://help.example.com/',
					'description' => 'Guides and contact details.',
				],
			],
		];

		array_splice( $sections, -1, 0, [ $section ] );

		return $sections;
	}
);
```

Text from the template arrives as `header` sections. They can be moved or removed,
but not changed. Keep the `post_id` on each post's link, because the llms.txt
column reads it.

### `llms_txt_use_yoast`

Whether to use Yoast SEO's data while it is active. Defaults to `true`.

```php
add_filter( 'llms_txt_use_yoast', '__return_false' );
```

### Other filters

| Filter | Arguments | Default | Meaning |
| --- | --- | --- | --- |
| `llms_txt_enabled` | `bool $enabled, int $blog_id` | The **Enable llms.txt** setting, or `false` on a site that is not public | Whether the site serves and rebuilds the file |
| `llms_txt_taxonomies` | `string[] $taxonomies` | Public taxonomies except post formats | Which taxonomies get a section |
| `llms_txt_taxonomy_post_types` | `string[] $post_types` | Public post types except `attachment` | A taxonomy is listed only if it belongs to one of these |
| `llms_txt_terms_per_taxonomy` | `int $number, string $taxonomy` | `5` | The most terms listed for a taxonomy, from 1 to 50 |
| `llms_txt_content` | `string $markdown, int $blog_id` | | The finished text. It is already escaped, so escape anything you add |
| `llms_txt_rebuild_delay` | `int $seconds` | `300` | Time between a change and its rebuild |
| `llms_txt_cache_ttl` | `int $seconds` | `3600` | How long Batcache and browsers keep the file |
| `llms_txt_cdn_ttl` | `int $seconds` | `300` | How long the CDN keeps the file |
| `llms_txt_network_batch_size` | `int $size` | `100` | Sites prepared per background job on network activation |

A post removed with `llms_txt_content` still shows as listed in the llms.txt
column. Remove it with `llms_txt_sections` instead.

## Actions

| Action | Arguments | When it runs |
| --- | --- | --- |
| `llms_txt_rebuilt` | `string $markdown, int $blog_id` | After a site's file is built and stored |
| `llms_txt_rebuild` | none | The scheduled event that rebuilds the current site's file |
| `llms_txt_network_fanout` | `int $after_id` | The scheduled event that prepares the next batch of sites |

## Install

The package is not on public Packagist, so point Composer at the repository first:

```sh
composer config repositories.llms-txt vcs https://github.com/humanmade/hm-llms-txt
composer require humanmade/llms-txt
```

It is typed `wordpress-plugin`, so the root project needs `composer/installers`
for it to land in the plugins directory.

A tagged version and the `release` branch carry the built assets, so both work as
installed. `main` does not, and needs the build below. Without it the editor has
no checkbox.

On a network, network-activate the plugin. Each site's file is built in the
background, and `/llms.txt` returns a 503 until then. On a large network,
deactivate and uninstall with WP-CLI: see [Networks](docs/networks.md).

## Development install

```sh
composer install
npm ci
npm run build
npm run env:start
```

The site runs at `http://localhost:3032`, as a network with Yoast SEO and Query
Monitor.

The tests run in an environment of their own:

```sh
npm run env:test:start
npm test                 # single site
npm run test:multisite   # network
```

## Build

```sh
npm run build     # or `npm start` to watch
```

Output lands in `build/`, which is not committed. `npm run lint` runs PHPCS,
PHPStan and ESLint.

## Releases

Every push to `main` builds the plugin and updates the `release` branch. That
branch has to exist first, so create it once with
`git push origin main:release`. The next push to `main` has to change a file, or
the first build fails with `No valid patches in input`.

A release is cut by the **Tag and Release** workflow, run by hand from the Actions
tab with the version to ship, written `v1.2.3`. Raise the version in
`llms-txt.php` first, in both the plugin header and the `VERSION` constant. The
workflow stops if the tag exists or either one does not match.
