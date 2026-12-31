# Rebuilds and caching

A change schedules a rebuild of that site's file 5 minutes later. The
`llms_txt_rebuild_delay` filter changes the delay.

## What triggers a rebuild

### Posts

- Ticking or unticking a post.
- Publishing, updating or unpublishing a ticked post.
- Changing a ticked post's Yoast SEO description, noindex or cornerstone setting,
  including from Yoast SEO's bulk editor.
- Making a ticked page the static front page, or replacing it, because its URL
  changes.
- Changing the slug or parent of a page with a published page anywhere below it,
  or trashing, restoring or deleting it, because the URLs below it change. Other
  hierarchical post types with the checkbox work the same way.

### Terms

- Editing or deleting a term in a listed taxonomy.
- A change to a term's post count.

### Site settings

- Saving a change on **Settings → llms.txt**.
- Changing the site title, while the site uses the default template.
- Changing search engine visibility, the site's URLs, permalinks or Yoast SEO's
  settings.

Changing the tagline triggers nothing, because the file does not show it.

### Yoast SEO variables

A Yoast SEO description can show data from elsewhere through a variable. A change
to that data triggers a rebuild when a ticked post's description uses it:

| Variable | Change |
| --- | --- |
| `%%parent_title%%` | The parent's title |
| `%%category%%`, `%%tag%%`, `%%primary_category%%`, `%%ct_…%%` | The post's terms, or a term's name or description |
| `%%cf_…%%` | The custom field |
| `%%focuskw%%` | The focus keyphrase |
| `%%name%%`, `%%author_first_name%%`, `%%author_last_name%%`, `%%user_description%%` | The author's profile |
| `%%current…%%`, such as `%%currentyear%%` | The date: rebuilds just after midnight in the site's timezone |

An author can write for several sites on a network. Only the site where the
profile was changed rebuilds, and the others show the change after their next
rebuild.

Midnight rebuilds are spread over 15 minutes by site ID, so a network's sites do
not all run at once.

### Code changes

A deploy changes no content, so nothing above catches it. Each request for the
file compares what it depends on with what the last build used. If they differ, the
old file is served and a rebuild is scheduled. This covers:

- a new version of this plugin
- Yoast SEO being activated or deactivated
- a change to the listed post types or taxonomies
- a change to the values from `llms_txt_posts_per_type`, `llms_txt_max_age` or
  `llms_txt_terms_per_taxonomy`

A change to `llms_txt_query_args` is not detected. Run `wp llms-txt regenerate`
after deploying one.

## Several changes at once

WordPress drops an event scheduled within 10 minutes of an identical one, so a
burst of edits causes one rebuild.

Cavalcade, which runs background jobs on Altis, also drops an event that matches a
running job. A change made during a rebuild would be lost, so the plugin schedules
a second rebuild about 10 minutes later.

Rebuilds of one site can overlap. The one that started last wins, and an older one
that finishes after it saves nothing. `wp llms-txt regenerate` warns when this
happens and schedules another rebuild.

## Caching

The file is sent with `Cache-Control: public, s-maxage=300, max-age=3600`.

| Cache | Lifetime | After a rebuild |
| --- | --- | --- |
| CDN | 5 minutes | Keeps its copy until it expires |
| Batcache | 1 hour | Cleared for the site's home domain |
| Browser | 1 hour | Keeps its copy, so hard-refresh while testing |

The plugin does not purge the CDN, because Altis bills for purged paths beyond
1,000 a month.

A site with the file turned off returns a 404 that is cached for the rebuild delay,
so turning it on takes up to 5 minutes to show. Before a site's first build, the
file returns a 503 that is not cached.
