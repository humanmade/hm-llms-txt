---
paths:
  - "inc/{routing,page-cache,namespace}.php"
  - "tests/class-test-{routing,page-cache}.php"
---

# Routing and caching

- Route llms.txt with a rewrite rule (`^llms\.txt$` → `index.php?llms_txt=1&error=404`). While the plugin is active, a `request` filter drops `error`. A stored rule that outlives the plugin then answers 404, not the home page: Composer deploys remove the plugin without deactivating it (settled 30 October 2026).
- Return `false` from `redirect_canonical` for the query var, or WordPress redirects `/llms.txt` to `/llms.txt/`.
- With pretty permalinks, only a request that matched the rule serves the file (settled 29 November 2026). A `request` filter at priority 9, before the one that drops `error`, removes the query var when `WP::$matched_rule` is not the rule's regex, so `/any-path/?llms_txt=1` gets its normal response, including a 404. With plain permalinks there are no rules, and `/?llms_txt=1` stays the file's URL.
- A site that is not public serves no llms.txt and skips rebuilds, unless its `serve_when_private` setting is on. Not public means `blog_public` is 0 or below: 0 discourages search engines, and privacy plugins use negative values for members-only sites. The override is off by default, and the settings page greys it out on a public site, where it changes nothing.
- Cache llms.txt for 5 minutes on the CDN and 1 hour in Batcache (settled 30 November 2026): `Cache-Control: public, s-maxage=300, max-age=3600`. CloudFront uses `s-maxage`; Batcache takes the last `max-?age=` in the header (`advanced-cache.php`), so `max-age` stays last. Browsers also keep it for an hour. After a rebuild stores its text, `Page_Cache\flush()` raises Batcache's version key for the file's URL on the site's home domain, which expires every cached copy there; Altis loads Batcache's `advanced-cache.php` but not `batcache.php`, so `batcache_clear_url()` is unavailable. The flush runs whenever the object cache is persistent, using the `$batcache` global's group or Batcache's default `batcache`, because a cron process may not set up the global.
- Responses pass through CloudFront and then Batcache. CloudFront takes its lifetime from `s-maxage` when the response has one, otherwise `max-age`; Batcache takes the last `max-age` in `Cache-Control`.
