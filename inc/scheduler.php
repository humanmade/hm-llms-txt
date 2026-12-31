<?php
/**
 * Schedules the background rebuild of a site's llms.txt text.
 *
 * Every caller schedules the same event with no arguments. Core WP-Cron and Cavalcade
 * both drop an identical event scheduled within 10 minutes of a pending one, so a
 * burst of changes produces one rebuild. Cavalcade drops one near a running event too,
 * which `schedule()` answers with a follow-up event.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Scheduler;

defined( 'ABSPATH' ) || exit;

const HOOK_REBUILD  = 'llms_txt_rebuild';
const DEFAULT_DELAY = 300;

/**
 * Seconds either side of an event within which core WP-Cron and Cavalcade drop an identical one.
 */
const DUPLICATE_WINDOW = 600;

/**
 * Seconds past the duplicate window for a follow-up rebuild, so a clock tick between calls cannot pull it back inside.
 */
const FOLLOW_UP_MARGIN = 10;

/**
 * Schedules a rebuild of the current site, `llms_txt_rebuild_delay` seconds from now.
 *
 * Cavalcade's duplicate check also matches a running rebuild, which may have collected its
 * posts before this change. Only a delay shorter than the duplicate window searches back that
 * far, so when its event is dropped a follow-up goes just past the window: clear of a running
 * rebuild, still within a waiting one's window.
 *
 * @return void
 */
function schedule(): void {
	$delay = delay();

	// No arguments: an argument that varies per call would make each event unique and defeat the debounce.
	if ( wp_schedule_single_event( time() + $delay, HOOK_REBUILD ) || $delay >= DUPLICATE_WINDOW ) {
		return;
	}

	wp_schedule_single_event( time() + DUPLICATE_WINDOW + FOLLOW_UP_MARGIN, HOOK_REBUILD );
}

/**
 * Returns the seconds between a change and its rebuild, from `llms_txt_rebuild_delay`.
 *
 * @return int
 */
function delay(): int {
	return (int) apply_filters( 'llms_txt_rebuild_delay', DEFAULT_DELAY );
}
