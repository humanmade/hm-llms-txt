<?php
/**
 * Helpers shared by the test classes.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt\Collector;
use LlmsTxt\Scheduler;

/**
 * Reads what the plugin scheduled and selected.
 */
trait Helpers {

	/**
	 * Counts pending rebuild events for the current site.
	 *
	 * @return int
	 */
	private function pending_rebuilds(): int {
		$count = 0;

		foreach ( _get_cron_array() as $hooks ) {
			$count += count( $hooks[ Scheduler\HOOK_REBUILD ] ?? [] );
		}

		return $count;
	}

	/**
	 * Returns the IDs `Collector\posts()` selects for a post type, in order.
	 *
	 * @param string $post_type Post type name.
	 * @return int[]
	 */
	private function selected_ids( string $post_type ): array {
		return wp_list_pluck( Collector\posts( $post_type ), 'ID' );
	}
}
