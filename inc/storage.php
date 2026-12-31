<?php
/**
 * Stores each site's generated llms.txt text in its own options table.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Storage;

defined( 'ABSPATH' ) || exit;

const OPTION        = 'llms_txt_content';
const LISTED_OPTION = 'llms_txt_listed_ids';
const INPUTS_OPTION = 'llms_txt_inputs';

const REQUESTED_INPUTS_OPTION = 'llms_txt_requested_inputs';

const BUILD_STARTED_OPTION = 'llms_txt_build_started';

/**
 * Returns the stored llms.txt text, or an empty string before the first build.
 *
 * @return string
 */
function get(): string {
	return (string) get_option( OPTION, '' );
}

/**
 * Whether a build has stored its text, which can be empty.
 *
 * @return bool
 */
function is_built(): bool {
	return get_option( OPTION, null ) !== null;
}

/**
 * Stores the llms.txt text with autoload off, so it is read only when /llms.txt is requested.
 *
 * @param string $markdown llms.txt text.
 * @return void
 */
function save( string $markdown ): void {
	update_option( OPTION, $markdown, false );
}

/**
 * Returns the IDs of the posts the last build listed, or null before the first build.
 *
 * @return int[]|null
 */
function listed_ids(): ?array {
	$ids = get_option( LISTED_OPTION, null );

	return is_array( $ids ) ? $ids : null;
}

/**
 * Stores the IDs of the posts the last build listed, with autoload off: only the post list reads them.
 *
 * @param int[] $post_ids Post IDs.
 * @return void
 */
function save_listed_ids( array $post_ids ): void {
	update_option( LISTED_OPTION, $post_ids, false );
}

/**
 * Returns the `Builder\inputs()` hash the stored text answers, or an empty string before the first build.
 *
 * @return string
 */
function inputs(): string {
	return (string) get_option( INPUTS_OPTION, '' );
}

/**
 * Stores the `Builder\inputs()` hash the text answers, with autoload off: only /llms.txt reads it.
 *
 * @param string $hash Inputs hash.
 * @return void
 */
function save_inputs( string $hash ): void {
	update_option( INPUTS_OPTION, $hash, false );
}

/**
 * Returns the `Builder\inputs()` hash a request last asked a rebuild for, or an empty string if none has.
 *
 * @return string
 */
function requested_inputs(): string {
	return (string) get_option( REQUESTED_INPUTS_OPTION, '' );
}

/**
 * Stores the `Builder\inputs()` hash a request saw when it asked for a rebuild, with autoload off.
 *
 * @param string $hash Inputs hash.
 * @return void
 */
function save_requested_inputs( string $hash ): void {
	update_option( REQUESTED_INPUTS_OPTION, $hash, false );
}

/**
 * Returns when the build behind the stored text started, in Unix seconds to the microsecond, or 0 before the first build.
 *
 * Read from the database, not the object cache: without a persistent cache, this process's
 * copy could predate another process's save.
 *
 * @return float
 */
function build_started(): float {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See the docblock: a cached copy could be stale.
	return (float) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", BUILD_STARTED_OPTION ) );
}

/**
 * Stores when the build behind the stored text started, with autoload off.
 *
 * @param float $started Unix seconds to the microsecond, from `microtime( true )`.
 * @return void
 */
function save_build_started( float $started ): void {
	update_option( BUILD_STARTED_OPTION, sprintf( '%.6F', $started ), false );
}
