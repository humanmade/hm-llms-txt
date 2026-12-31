<?php
/**
 * Expires Batcache's copy of the current site's llms.txt after a rebuild stores new text.
 *
 * The CDN keeps its copy for its own, shorter lifetime. Without a persistent object cache,
 * which Batcache needs, nothing happens.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Page_Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Batcache's object cache group when the `$batcache` global is not set up in this process.
 */
const DEFAULT_GROUP = 'batcache';

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'llms_txt_rebuilt', __NAMESPACE__ . '\\flush', 10, 0 );
}

/**
 * Expires every Batcache copy of the current site's llms.txt on its home domain.
 *
 * Batcache serves a copy only while it matches the URL's version key, so raising the key
 * expires them all. Copies under the site's other domains keep their lifetime. With plain
 * permalinks the file shares the home page's key, so the home page expires too. Rebuilds
 * run in cron, which may not set up the `$batcache` global, so the key is raised in
 * Batcache's default group whenever the object cache is persistent.
 *
 * @return void
 */
function flush(): void {
	global $batcache;

	if ( ! wp_using_ext_object_cache() ) {
		return;
	}

	$group = $batcache instanceof \batcache ? $batcache->group : DEFAULT_GROUP;
	$url   = wp_parse_url( get_option( 'permalink_structure' ) ? home_url( '/llms.txt' ) : home_url( '/' ) );
	$host  = $url['host'] . ( isset( $url['port'] ) ? ':' . $url['port'] : '' );
	$key   = md5( 'http://' . $host . ( $url['path'] ?? '/' ) ) . '_version';

	// Batcache reads the group across every site; core's wp_cache_init() dropped that registration if Batcache made it.
	wp_cache_add_global_groups( [ $group ] );
	wp_cache_add( $key, 0, $group );
	wp_cache_incr( $key, 1, $group );
}
