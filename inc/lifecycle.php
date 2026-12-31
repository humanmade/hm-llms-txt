<?php
/**
 * Prepares sites when the plugin is activated or a site is created, and cleans up on deactivation.
 *
 * Clearing a site's `rewrite_rules` makes WordPress rebuild its rules on that site's next
 * request, with the llms.txt rule present while the plugin is active and gone after.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Lifecycle;

use LlmsTxt;
use LlmsTxt\Scheduler;
use WP_Site;

defined( 'ABSPATH' ) || exit;

const HOOK_FANOUT        = 'llms_txt_network_fanout';
const DEFAULT_BATCH_SIZE = 100;

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	register_activation_hook( LlmsTxt\PLUGIN_FILE, __NAMESPACE__ . '\\activate' );
	register_deactivation_hook( LlmsTxt\PLUGIN_FILE, __NAMESPACE__ . '\\deactivate' );
	add_action( HOOK_FANOUT, __NAMESPACE__ . '\\prepare_sites' );
	// After core's own handler at 10 has created the site's tables.
	add_action( 'wp_initialize_site', __NAMESPACE__ . '\\on_new_site', 20 );

	foreach ( [ 'unarchive_blog', 'make_ham_blog', 'make_undelete_blog' ] as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\\on_site_restored' );
	}
}

/**
 * Prepares the current site, or on network activation queues a background job that prepares every site.
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 * @return void
 */
function activate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		wp_schedule_single_event( time(), HOOK_FANOUT, [ 0 ] );
		return;
	}

	prepare_current_site();
}

/**
 * Removes the llms.txt rule from the current site, or from every site on network deactivation, once core saves the active plugin list.
 *
 * Core fires this hook before it saves the list, and until then every request still loads
 * the plugin. A site cleared earlier could rebuild its rules with the llms.txt rule, which
 * maps /llms.txt to a dead query var once the plugin is inactive, serving the home page.
 *
 * @param bool $network_wide Whether the plugin is being network-deactivated.
 * @return void
 */
function deactivate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		add_action( 'update_site_option_active_sitewide_plugins', __NAMESPACE__ . '\\clear_network_rules', 10, 0 );
		return;
	}

	add_action( 'update_option_active_plugins', __NAMESPACE__ . '\\clear_site_rules', 10, 0 );
	wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
}

/**
 * Clears the current site's stored rewrite rules, so they are rebuilt without the llms.txt rule.
 *
 * @return void
 */
function clear_site_rules(): void {
	delete_option( 'rewrite_rules' );
}

/**
 * Clears every site's stored rewrite rules, in the request.
 *
 * Once the plugin is inactive, nothing would handle a background job. Pending rebuild
 * events lose their handler and are discarded.
 *
 * @return void
 */
function clear_network_rules(): void {
	foreach ( get_sites( [
		'fields' => 'ids',
		'number' => 0,
	] ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		clear_site_rules();
		restore_current_blog();
	}
}

/**
 * Queues the job for the next batch of sites, then prepares every site in this batch.
 *
 * Batches are paged by site ID, so a site deleted between batches cannot shift the next one
 * past a site, as an offset would. An archived, spam or deleted site gets its rules cleared
 * but no build: `on_site_restored()` schedules one when it returns. Queueing first means a
 * fatal error stops only this batch.
 *
 * @param int $after_id ID of the last site already prepared, or 0.
 * @return void
 */
function prepare_sites( int $after_id ): void {
	$batch_size = (int) apply_filters( 'llms_txt_network_batch_size', DEFAULT_BATCH_SIZE );
	$site_ids   = site_ids_after( $after_id, $batch_size );

	if ( count( $site_ids ) === $batch_size ) {
		// The last ID makes each batch's event unique, so core's and Cavalcade's 10-minute duplicate check keeps it.
		wp_schedule_single_event( time(), HOOK_FANOUT, [ max( $site_ids ) ] );
	}

	foreach ( $site_ids as $site_id ) {
		prepare_site( $site_id );
	}
}

/**
 * Prepares a site in service; clears only the rules of one archived, marked spam, deleted or awaiting activation.
 *
 * @param int $site_id Site ID.
 * @return void
 */
function prepare_site( int $site_id ): void {
	switch_to_blog( $site_id );

	if ( is_in_service( $site_id ) ) {
		prepare_current_site();
	} else {
		clear_site_rules();
	}

	restore_current_blog();
}

/**
 * Schedules a build of a site that is back in service after being archived, marked spam or deleted, if the plugin runs there.
 *
 * @param int $site_id Site ID.
 * @return void
 */
function on_site_restored( int $site_id ): void {
	if ( ! is_in_service( $site_id ) || ! runs_on_site( $site_id ) ) {
		return;
	}

	switch_to_blog( $site_id );
	Scheduler\schedule();
	restore_current_blog();
}

/**
 * Whether the plugin runs on a site: network-active, loaded outside the plugin lists, or active on that site.
 *
 * Site hooks fire in the context of the site handling the request, usually the main site.
 * `$current_blog` stays that site while switched. If the plugin is not in that site's list,
 * a must-use loader or a platform loaded it, and this assumes such a loader loads it on every
 * site. The plugin is network-only, so a site's own list holds it only after a single site
 * was converted to a network.
 *
 * @param int $site_id Site ID.
 * @return bool
 */
function runs_on_site( int $site_id ): bool {
	global $current_blog;

	$basename = plugin_basename( LlmsTxt\PLUGIN_FILE );

	if ( array_key_exists( $basename, (array) get_site_option( 'active_sitewide_plugins', [] ) ) ) {
		return true;
	}

	if ( ! in_array( $basename, (array) get_blog_option( (int) $current_blog->blog_id, 'active_plugins', [] ), true ) ) {
		return true;
	}

	return in_array( $basename, (array) get_blog_option( $site_id, 'active_plugins', [] ), true );
}

/**
 * Whether a site can serve requests: not archived, marked spam, deleted, or awaiting activation.
 *
 * Core's `ms_site_check()` refuses `deleted = 2` too, as a site not yet activated.
 *
 * @param int $site_id Site ID.
 * @return bool
 */
function is_in_service( int $site_id ): bool {
	$site = get_site( $site_id );

	return $site instanceof WP_Site && $site->archived === '0' && $site->spam === '0' && $site->deleted === '0';
}

/**
 * Returns up to `$limit` site IDs above `$after_id`, in ascending order, across every status.
 *
 * `get_sites()` pages by offset only.
 *
 * @param int $after_id Site ID to start after.
 * @param int $limit    Maximum number of IDs.
 * @return int[]
 */
function site_ids_after( int $after_id, int $limit ): array {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API pages sites by ID, and a background job reads each page once.
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id > %d ORDER BY blog_id ASC LIMIT %d",
		$after_id,
		$limit
	) );

	return array_map( 'intval', $ids );
}

/**
 * Prepares a new site the plugin runs on, unless it was created out of service.
 *
 * @param WP_Site $site New site.
 * @return void
 */
function on_new_site( WP_Site $site ): void {
	if ( runs_on_site( (int) $site->blog_id ) ) {
		prepare_site( (int) $site->blog_id );
	}
}

/**
 * Clears the current site's stored rewrite rules and schedules its first build.
 *
 * @return void
 */
function prepare_current_site(): void {
	clear_site_rules();
	Scheduler\schedule();
}
