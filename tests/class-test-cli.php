<?php
/**
 * WP-CLI tests: regenerate builds this site now, and --network schedules only sites that serve llms.txt.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt\CLI;
use LlmsTxt\Save_Lock;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Storage;
use RuntimeException;
use WP_CLI;
use WP_UnitTestCase;

/**
 * WP-CLI command tests.
 */
class Test_CLI extends WP_UnitTestCase {

	/**
	 * Loads the WP-CLI double and the command, which the plugin loads only under WP-CLI.
	 *
	 * @return void
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once __DIR__ . '/doubles/wp-cli.php';
		require_once dirname( __DIR__ ) . '/inc/cli.php';
	}

	/**
	 * Starts with no messages and no rebuild pending.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		WP_CLI::$messages = [];
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Regenerate builds and stores this site's file now.
	 *
	 * @return void
	 */
	public function test_regenerate_builds_this_site_now(): void {
		CLI\regenerate( [], [] );

		$this->assertStringStartsWith( '# ', Storage\get() );
		$this->assertSame( 'success', WP_CLI::$messages[0][0] );
	}

	/**
	 * A site with llms.txt off is not built, and the command says so.
	 *
	 * @return void
	 */
	public function test_regenerate_warns_on_a_disabled_site(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );

		CLI\regenerate( [], [] );

		$this->assertSame( '', Storage\get() );
		$this->assertSame( 'warning', WP_CLI::$messages[0][0] );
	}

	/**
	 * While another rebuild is saving, regenerate stores nothing and says it scheduled one.
	 *
	 * @return void
	 */
	public function test_regenerate_warns_while_another_rebuild_saves(): void {
		Save_Lock\acquire();

		CLI\regenerate( [], [] );

		$this->assertSame( '', Storage\get() );
		$this->assertSame( 'warning', WP_CLI::$messages[0][0] );
		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * --network schedules a rebuild on each site that serves llms.txt, and skips the rest, archived sites included.
	 *
	 * The skipped site is turned off by its setting, not `blog_public`: updating that option on a
	 * new site makes the SEO plugin run its migrations, whose COMMITs end the test transaction and
	 * leave both sites behind for later tests.
	 *
	 * @group ms-required
	 *
	 * @return void
	 */
	public function test_network_schedules_only_sites_that_serve(): void {
		$this->skipWithoutMultisite();
		$public   = self::factory()->blog->create();
		$off      = self::factory()->blog->create();
		$archived = self::factory()->blog->create( [ 'archived' => 1 ] );
		switch_to_blog( $off );
		update_option( Settings\OPTION, [ 'enabled' => false ] );
		restore_current_blog();

		foreach ( [ get_current_blog_id(), $public, $off, $archived ] as $site_id ) {
			switch_to_blog( $site_id );
			wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
			restore_current_blog();
		}

		CLI\regenerate( [], [ 'network' => true ] );

		foreach ( [
			get_current_blog_id() => true,
			$public   => true,
			$off      => false,
			$archived => false,
		] as $site_id => $expected ) {
			switch_to_blog( $site_id );
			$pending = wp_next_scheduled( Scheduler\HOOK_REBUILD );
			restore_current_blog();

			$this->assertSame( $expected, $pending !== false, "Site $site_id has the wrong rebuild state." );
		}

		$this->assertSame( [ 'success', 'Scheduled a rebuild on 2 sites. Each runs within the rebuild delay.' ], WP_CLI::$messages[0] );
	}

	/**
	 * The --network summary says "site" for one site and "sites" otherwise.
	 *
	 * @return void
	 */
	public function test_network_summary_matches_the_count(): void {
		$this->assertSame( 'Scheduled a rebuild on 1 site. Each runs within the rebuild delay.', CLI\network_summary( 1 ) );
		$this->assertSame( 'Scheduled a rebuild on 2 sites. Each runs within the rebuild delay.', CLI\network_summary( 2 ) );
		$this->assertSame( 'Scheduled a rebuild on 0 sites. Each runs within the rebuild delay.', CLI\network_summary( 0 ) );
	}

	/**
	 * --network on a single site stops with an error.
	 *
	 * @group ms-excluded
	 *
	 * @return void
	 */
	public function test_network_flag_needs_multisite(): void {
		$this->expectException( RuntimeException::class );

		CLI\regenerate( [], [ 'network' => true ] );
	}
}
