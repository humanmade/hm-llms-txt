<?php
/**
 * Rebuild tests: the stored text and the action other code relies on.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt\Rebuild;
use LlmsTxt\Save_Lock;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use MockAction;
use WP_UnitTestCase;

/**
 * Background rebuild tests.
 */
class Test_Rebuild extends WP_UnitTestCase {

	/**
	 * The rebuild job stores the text with autoload off and passes it to `llms_txt_rebuilt`.
	 *
	 * An autoloaded copy would be loaded on every request to every site.
	 *
	 * @return void
	 */
	public function test_rebuild_stores_the_text_without_autoload_and_announces_it(): void {
		$rebuilt = new MockAction();
		add_action( 'llms_txt_rebuilt', [ $rebuilt, 'action' ], 10, 2 );

		do_action( Scheduler\HOOK_REBUILD );

		$stored = Storage\get();
		$this->assertStringStartsWith( '# ', $stored );
		$this->assertArrayNotHasKey( Storage\OPTION, wp_load_alloptions() );
		$this->assertSame( [ [ $stored, get_current_blog_id() ] ], $rebuilt->get_args() );
	}

	/**
	 * An older rebuild that finishes after a newer one leaves the newer text in place.
	 *
	 * The newer rebuild read later posts, and a rebuild can outlast the follow-up scheduled behind it.
	 *
	 * @return void
	 */
	public function test_older_rebuild_finishing_last_keeps_the_newer_text(): void {
		Storage\save( "# Newer\n" );
		Storage\save_build_started( microtime( true ) + 60 );

		$this->assertTrue( Rebuild\try_rebuild() );
		$this->assertSame( "# Newer\n", Storage\get() );
	}

	/**
	 * A rebuild holds no lock while it builds, so a fatal error there leaves none behind.
	 *
	 * A fatal error skips `finally`, and under WP-CLI it also skips later shutdown functions.
	 *
	 * @return void
	 */
	public function test_no_lock_is_held_while_building(): void {
		$locked = null;
		add_filter( 'llms_txt_sections', function ( array $sections ) use ( &$locked ): array {
			$token  = Save_Lock\acquire();
			$locked = $token === null;
			$token && Save_Lock\release( $token );

			return $sections;
		} );

		Rebuild\try_rebuild();

		$this->assertFalse( $locked );
	}

	/**
	 * While another rebuild is saving, a rebuild stores nothing and schedules itself again.
	 *
	 * @return void
	 */
	public function test_rebuild_that_cannot_save_now_runs_again(): void {
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
		$this->assertNotNull( Save_Lock\acquire() );

		$this->assertFalse( Rebuild\try_rebuild() );
		$this->assertSame( '', Storage\get() );
		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A save lock left by a process that died is taken over, and released after the save.
	 *
	 * @return void
	 */
	public function test_abandoned_lock_is_taken_over_and_released(): void {
		add_option( Save_Lock\OPTION, (string) ( time() - Save_Lock\TIMEOUT - 1 ), '', false );

		$this->assertTrue( Rebuild\try_rebuild() );
		$this->assertNotSame( '', Storage\get() );
		$this->assertNotNull( Save_Lock\acquire(), 'The rebuild kept the lock.' );
	}

	/**
	 * A process whose lock was taken over cannot release the new holder's lock when it resumes.
	 *
	 * @return void
	 */
	public function test_late_release_keeps_a_newer_holders_lock(): void {
		$first = Save_Lock\acquire();
		Save_Lock\release( $first );
		$this->assertNotNull( Save_Lock\acquire() );

		Save_Lock\release( $first );

		$this->assertNull( Save_Lock\acquire(), 'A late release freed a newer holder\'s lock.' );
	}

	/**
	 * A site with llms.txt disabled is not rebuilt.
	 *
	 * @return void
	 */
	public function test_disabled_site_is_not_rebuilt(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( '', Storage\get() );
	}
}
