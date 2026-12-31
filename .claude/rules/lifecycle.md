---
paths:
  - "inc/{lifecycle,cli}.php"
  - "uninstall.php"
  - "tests/class-test-{multisite,cli}.php"
---

# Activation, sites and uninstall

- Clear each site's `rewrite_rules` option on network activation and on `wp_initialize_site`. Network activation runs per site in a background job, 100 sites per batch. Network deactivation clears each site's rewrite rules in the request, because an inactive plugin cannot handle a background job. The clear waits for core to save the active plugin list (`update_option_active_plugins`, `update_site_option_active_sitewide_plugins`): core fires the deactivation hook first, and until the save every request still loads the plugin and could rebuild a cleared site's rules with the llms.txt rule. On large networks, deactivate with WP-CLI.
- Build only sites in service (settled 29 November 2026). On network activation and when it is created, a site that is archived, marked spam, deleted or awaiting activation (`deleted = 2`) gets its `rewrite_rules` cleared but no build. `wp llms-txt regenerate --network` skips it. `Lifecycle\is_in_service()` decides. Core's `unarchive_blog`, `make_ham_blog` and `make_undelete_blog` schedule a build when such a site returns. A returning or new site is built only if the plugin runs there: network-active, loaded outside both plugin lists, or listed in that site's `active_plugins` (`Lifecycle\runs_on_site()`).
- Uninstall runs in the request, across every site (settled 29 November 2026). On a network it deletes each site's options with one prepared `DELETE` on that site's options table, then switches to the site only to clear its options cache, `alloptions` included, and only when a row was deleted. Never call `delete_option()` per option per site there: it costs a `SELECT` and a `DELETE` each. Network uninstall leaves pending rebuild events to fire without a handler, as network deactivation does, because clearing them loads every site's cron array. It unschedules the fan-out event once, on the current site. Single-site uninstall uses `delete_option()` and clears its pending rebuild. Editors' ticks stay in post meta.
