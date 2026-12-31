<?php
/**
 * Page cache tests: a rebuild expires Batcache's copy of the file.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt\Scheduler;
use WP_UnitTestCase;

/**
 * Batcache expiry tests.
 */
class Test_Page_Cache extends WP_UnitTestCase {

	/**
	 * Whether the object cache was persistent before the test.
	 *
	 * @var bool
	 */
	private bool $was_external;

	/**
	 * Treats the object cache as persistent, as Batcache needs, and loads the Batcache stub.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		require_once __DIR__ . '/stubs/batcache.php';
		$this->was_external = (bool) wp_using_ext_object_cache( true );
	}

	/**
	 * Restores the object cache flag, removes the Batcache global and restores plain permalinks.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_using_ext_object_cache( $this->was_external );
		unset( $GLOBALS['batcache'] );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Each rebuild raises the version key Batcache keeps for the file's URL, in the group the Batcache global names, so its cached copies expire.
	 *
	 * @return void
	 */
	public function test_rebuild_expires_the_files_batcache_copy(): void {
		$GLOBALS['batcache']        = new \batcache();
		$GLOBALS['batcache']->group = 'batcache_configured';
		$this->set_permalink_structure( '/%postname%/' );
		$key = $this->version_key( home_url( '/llms.txt' ) );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( 1, wp_cache_get( $key, 'batcache_configured' ) );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( 2, wp_cache_get( $key, 'batcache_configured' ) );
	}

	/**
	 * A cron process that did not set up the Batcache global still expires the copy, in Batcache's default group.
	 *
	 * @return void
	 */
	public function test_rebuild_without_the_batcache_global_uses_the_default_group(): void {
		$this->set_permalink_structure( '/%postname%/' );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( 1, wp_cache_get( $this->version_key( home_url( '/llms.txt' ) ), 'batcache' ) );
	}

	/**
	 * With plain permalinks the file is served at the home URL, which is the key Batcache uses for it.
	 *
	 * @return void
	 */
	public function test_plain_permalinks_expire_the_home_url(): void {
		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( 1, wp_cache_get( $this->version_key( home_url( '/' ) ), 'batcache' ) );
	}

	/**
	 * Without a persistent object cache there is no Batcache, so nothing is written.
	 *
	 * @return void
	 */
	public function test_non_persistent_object_cache_expires_nothing(): void {
		wp_using_ext_object_cache( false );
		$this->set_permalink_structure( '/%postname%/' );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertFalse( wp_cache_get( $this->version_key( home_url( '/llms.txt' ) ), 'batcache' ) );
	}

	/**
	 * Returns Batcache's version key for a URL, built as `advanced-cache.php` builds it: always http, no query.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function version_key( string $url ): string {
		return md5( (string) preg_replace( '#^https://#', 'http://', $url ) ) . '_version';
	}
}
