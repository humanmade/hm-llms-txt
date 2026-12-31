<?php
/**
 * Lets one rebuild at a time store its text on a site, so comparing build start times and saving cannot interleave.
 *
 * The lock covers only the save. A fatal error during the build, which skips `finally`
 * and, under WP-CLI, every later shutdown function, therefore holds no lock.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Save_Lock;

defined( 'ABSPATH' ) || exit;

const OPTION = 'llms_txt_save_lock';

/**
 * Seconds after which a held lock counts as abandoned: a save is a few option writes, so only a process that died holds it this long.
 */
const TIMEOUT = 60;

/**
 * Takes the current site's save lock, or a lock abandoned for longer than `TIMEOUT`.
 *
 * Reads and writes the options table directly: `add_option()` overwrites an existing row
 * rather than failing, and a cached read could miss another process's lock.
 *
 * @return string|null Token that releases the lock, or null while another rebuild holds it.
 */
function acquire(): ?string {
	global $wpdb;

	// The time lets a later rebuild judge whether the lock is abandoned; the UUID makes it this rebuild's own.
	$token = time() . ' ' . wp_generate_uuid4();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- INSERT IGNORE is the atomic claim.
	$claimed = $wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
		OPTION,
		$token
	) );

	if ( $claimed ) {
		return $token;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another process's lock, which no cache holds.
	$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", OPTION ) );

	if ( $held === null || (int) $held > time() - TIMEOUT ) {
		return null;
	}

	// Two rebuilds that both found it abandoned cannot both take it over: only one deletes this value.
	release( $held );

	return acquire();
}

/**
 * Releases the current site's save lock if the token still holds it, so a late release cannot free a lock taken over since.
 *
 * @param string $token Token `acquire()` returned.
 * @return void
 */
function release( string $token ): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Pairs with the direct claim in acquire().
	$wpdb->delete( $wpdb->options, [
		'option_name'  => OPTION,
		'option_value' => $token,
	] );
}
