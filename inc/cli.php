<?php
/**
 * Adds `wp llms-txt regenerate`. Loaded only under WP-CLI.
 *
 * WP-CLI is not a web request, so building here keeps to "never rebuild during a web request".
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\CLI;

use LlmsTxt;
use LlmsTxt\Lifecycle;
use LlmsTxt\Rebuild;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the command.
 *
 * @return void
 */
function bootstrap(): void {
	WP_CLI::add_command( 'llms-txt regenerate', __NAMESPACE__ . '\\regenerate', [
		'shortdesc' => 'Rebuilds llms.txt now for this site, or schedules a rebuild on every site.',
		'synopsis'  => [
			[
				'type'        => 'flag',
				'name'        => 'network',
				'description' => 'Schedule a background rebuild on every site that serves llms.txt, instead of building this site now.',
				'optional'    => true,
			],
		],
		'longdesc'  => "## EXAMPLES\n\n    wp llms-txt regenerate\n    wp llms-txt regenerate --url=example.com/fr/\n    wp llms-txt regenerate --network",
	] );
}

/**
 * Rebuilds the current site's llms.txt, or with `--network` schedules every site's rebuild.
 *
 * @param string[] $args       Positional arguments; none are accepted.
 * @param array    $assoc_args Flags.
 * @return void
 */
function regenerate( array $args, array $assoc_args ): void {
	if ( Utils\get_flag_value( $assoc_args, 'network', false ) ) {
		schedule_network();
		return;
	}

	if ( ! LlmsTxt\is_enabled( get_current_blog_id() ) ) {
		WP_CLI::warning( 'llms.txt is off for this site, so it was not rebuilt.' );
		return;
	}

	if ( ! Rebuild\try_rebuild() ) {
		WP_CLI::warning( 'Another rebuild was saving this site\'s file, so this one was scheduled to run again.' );
		return;
	}

	WP_CLI::success( sprintf( 'Rebuilt %s with %d listed posts.', home_url( '/llms.txt' ), count( Storage\listed_ids() ?? [] ) ) );
}

/**
 * Schedules a rebuild on every site in service that serves llms.txt.
 *
 * Sites out of service are skipped, as at network activation: restoring one schedules its build.
 *
 * Each rebuild runs later in its own site's context: a site switched to here would keep the
 * current site's registered post types and taxonomies, so it is not built inline.
 *
 * @return void
 */
function schedule_network(): void {
	if ( ! is_multisite() ) {
		WP_CLI::error( '--network needs a multisite install.' );
	}

	$scheduled = 0;

	// Full objects, not IDs: core primes the site cache for them, so is_in_service() runs no query per site.
	foreach ( get_sites( [ 'number' => 0 ] ) as $site ) {
		$site_id = (int) $site->blog_id;

		if ( ! Lifecycle\is_in_service( $site_id ) ) {
			continue;
		}

		switch_to_blog( $site_id );

		if ( LlmsTxt\is_enabled( $site_id ) ) {
			Scheduler\schedule();
			++$scheduled;
		}

		restore_current_blog();
	}

	WP_CLI::success( network_summary( $scheduled ) );
}

/**
 * Returns the `--network` success message for a number of scheduled sites.
 *
 * @param int $scheduled Sites a rebuild was scheduled on.
 * @return string
 */
function network_summary( int $scheduled ): string {
	return sprintf(
		'Scheduled a rebuild on %d %s. Each runs within the rebuild delay.',
		$scheduled,
		$scheduled === 1 ? 'site' : 'sites'
	);
}
