# Networks

## Activating

Network activation prepares sites in background jobs of 100. The
`llms_txt_network_batch_size` filter changes the number. A site created later is
prepared when it is created.

A site that is archived, marked as spam, deleted or awaiting activation gets no
file. Restoring it schedules a build. `wp llms-txt regenerate --network` skips
these sites too.

## Deactivating

Deactivating clears the rewrite rules of every site during the request, because a
deactivated plugin cannot run a background job. With a few thousand sites that can
pass a 60-second request limit, so use WP-CLI:

```sh
wp plugin deactivate llms-txt --network
```

A Composer deploy can remove the plugin without deactivating it. Each site's rule
then stays in place, and `/llms.txt` returns a 404.

## Uninstalling

Uninstalling deletes the plugin's options on every site, also during the request:

```sh
wp plugin uninstall llms-txt
```

The posts editors ticked stay ticked in post meta, so reinstalling the plugin
restores the lists. Rebuilds already scheduled on a network are left, and do
nothing when they run.
