<?php
/**
 * Runs a scheduled rebuild: builds the current site's llms.txt text and stores it.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Rebuild;

use LlmsTxt;
use LlmsTxt\Builder;
use LlmsTxt\Save_Lock;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( Scheduler\HOOK_REBUILD, __NAMESPACE__ . '\\rebuild' );
}

/**
 * Builds and stores the current site's llms.txt text, as the rebuild event's callback.
 *
 * @return void
 */
function rebuild(): void {
	try_rebuild();
}

/**
 * Builds the current site's llms.txt text and stores it, unless a rebuild that started later already has.
 *
 * Rebuilds can overlap, and one that started later read later posts, so its text stands
 * whichever finishes last. If another rebuild is saving, this one schedules a rebuild instead.
 *
 * @return bool Whether the stored text is now at least as new as this rebuild: false when disabled or rescheduled.
 */
function try_rebuild(): bool {
	$blog_id = get_current_blog_id();

	if ( ! LlmsTxt\is_enabled( $blog_id ) ) {
		return false;
	}

	$started = microtime( true );
	// The request's hash, not this job's: a filter that lists other post types in cron would otherwise mismatch on every request.
	$inputs   = Storage\requested_inputs() ?: Builder\inputs();
	$sections = Builder\sections();
	$markdown = Builder\render( $sections );
	$lock     = Save_Lock\acquire();

	if ( $lock === null ) {
		Scheduler\schedule();
		return false;
	}

	try {
		if ( Storage\build_started() > $started ) {
			return true;
		}

		Storage\save( $markdown );
		Storage\save_listed_ids( Builder\post_ids( $sections ) );
		Storage\save_inputs( $inputs );
		Storage\save_build_started( $started );
	} finally {
		Save_Lock\release( $lock );
	}

	/**
	 * Fires after a site's llms.txt text is rebuilt and stored.
	 *
	 * @param string $markdown llms.txt text.
	 * @param int    $blog_id  Site ID.
	 */
	do_action( 'llms_txt_rebuilt', $markdown, $blog_id );

	return true;
}
