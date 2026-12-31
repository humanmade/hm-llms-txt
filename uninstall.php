<?php
/**
 * Deletes the plugin's options and pending jobs on every site when the plugin is deleted.
 *
 * Editors' "Include in llms.txt" ticks stay in post meta, so reinstalling restores them.
 * WordPress runs this without loading the plugin; the module files below only declare
 * functions and constants, so requiring them for their names has no side effects.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Uninstall;

use LlmsTxt\Lifecycle;
use LlmsTxt\Save_Lock;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Storage;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/inc/lifecycle.php';
require_once __DIR__ . '/inc/save-lock.php';
require_once __DIR__ . '/inc/scheduler.php';
require_once __DIR__ . '/inc/settings.php';
require_once __DIR__ . '/inc/storage.php';

/**
 * Returns the name of every option the plugin stores on a site.
 *
 * Not a constant: coding standards put those above the `require_once` lines, where the names are not yet defined.
 *
 * @return string[]
 */
function option_names(): array {
	return [
		Settings\OPTION,
		Storage\OPTION,
		Storage\LISTED_OPTION,
		Storage\INPUTS_OPTION,
		Storage\REQUESTED_INPUTS_OPTION,
		Storage\BUILD_STARTED_OPTION,
		Save_Lock\OPTION,
	];
}

/**
 * Deletes the current site's options and pending rebuild.
 *
 * @return void
 */
function clean_site(): void {
	foreach ( option_names() as $option ) {
		delete_option( $option );
	}

	wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
}

/**
 * Deletes a site's options in one query, switching to the site only to clear its cache.
 *
 * Pending rebuilds are left to fire without a handler, as network deactivation already
 * leaves them: clearing them would load every site's cron array.
 *
 * @param int $site_id Site ID.
 * @return void
 */
function clean_network_site( int $site_id ): void {
	global $wpdb;

	$options = option_names();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One query per site, against a SELECT and a DELETE per option through delete_option(). The cache is cleared below.
	$deleted = $wpdb->query( $wpdb->prepare(
		'DELETE FROM %i WHERE option_name IN (' . implode( ', ', array_fill( 0, count( $options ), '%s' ) ) . ')',
		array_merge( [ $wpdb->get_blog_prefix( $site_id ) . 'options' ], $options )
	) );

	if ( ! $deleted ) {
		return;
	}

	switch_to_blog( $site_id );
	wp_cache_delete_multiple( $options, 'options' );
	// The settings option is autoloaded once saved, so the site's autoloaded set holds a copy.
	wp_cache_delete( 'alloptions', 'options' );
	restore_current_blog();
}

/**
 * Cleans every site, archived ones included, or the only site.
 *
 * @return void
 */
function uninstall(): void {
	if ( ! is_multisite() ) {
		clean_site();
		return;
	}

	foreach ( get_sites( [
		'fields' => 'ids',
		'number' => 0,
	] ) as $site_id ) {
		clean_network_site( (int) $site_id );
	}

	// Network activation queues its batches on the site it ran from, normally the main site.
	wp_unschedule_hook( Lifecycle\HOOK_FANOUT );
}

uninstall();
