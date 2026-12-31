<?php
/**
 * Network tests: each site's file is its own, and every site is prepared.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Lifecycle;
use LlmsTxt\Routing;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use LlmsTxt\Yoast;
use WP_UnitTestCase;

/**
 * Multisite lifecycle and isolation tests.
 *
 * @group ms-required
 */
class Test_Multisite extends WP_UnitTestCase {

	/**
	 * Skips on a single site, and starts with no rebuild pending on the main site.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->skipWithoutMultisite();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * A site's rebuild lists only its own ticked posts, at its own URLs, and writes only its own option.
	 *
	 * @return void
	 */
	public function test_rebuild_lists_only_the_sites_own_posts(): void {
		$this->ticked_post( 'Main site post' );
		$site_id = self::factory()->blog->create( [ 'path' => '/fr/' ] );

		switch_to_blog( $site_id );
		$this->ticked_post( 'French post' );
		do_action( Scheduler\HOOK_REBUILD );
		$french = Storage\get();
		$home   = untrailingslashit( home_url() );
		restore_current_blog();

		$this->assertStringEndsWith( '/fr', $home );
		$this->assertStringContainsString( "- [French post]($home/", $french );
		$this->assertStringNotContainsString( 'Main site post', $french );
		$this->assertSame( '', Storage\get() );
	}

	/**
	 * A subdirectory site's /fr/llms.txt matches the rule under pretty permalinks, so the query var survives.
	 *
	 * @return void
	 */
	public function test_subdirectory_site_llms_txt_matches_the_rule(): void {
		$site_id = self::factory()->blog->create( [ 'path' => '/fr/' ] );
		switch_to_blog( $site_id );
		$this->set_permalink_structure( '/%postname%/' );

		$this->go_to( home_url( '/llms.txt' ) );
		$matched = $GLOBALS['wp']->matched_rule;
		$var     = get_query_var( Routing\QUERY_VAR );

		$this->set_permalink_structure( '' );
		restore_current_blog();

		$this->assertSame( Routing\RULE_REGEX, $matched );
		$this->assertSame( '1', $var );
	}

	/**
	 * A new site has its stored rules cleared and its first build scheduled in its own cron.
	 *
	 * @return void
	 */
	public function test_new_site_is_prepared(): void {
		$site_id = self::factory()->blog->create();

		$this->assertTrue( $this->is_prepared( $site_id ) );
		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * Network activation prepares every live site in batches; an archived site gets its rules cleared but no build.
	 *
	 * @return void
	 */
	public function test_network_activation_prepares_every_site_in_batches(): void {
		add_filter( 'llms_txt_network_batch_size', fn (): int => 2 );
		$main     = get_current_blog_id();
		$second   = self::factory()->blog->create();
		$archived = self::factory()->blog->create();
		update_blog_status( $archived, 'archived', '1' );
		$sites = [ $main, $second, $archived ];
		$this->reset( $sites );

		Lifecycle\activate( true );

		$this->assertNotFalse( wp_next_scheduled( Lifecycle\HOOK_FANOUT, [ 0 ] ) );
		$this->assertSame( [], array_filter( $sites, [ $this, 'is_prepared' ] ) );

		Lifecycle\prepare_sites( 0 );

		$this->assertSame( [ $main, $second ], array_values( array_filter( $sites, [ $this, 'is_prepared' ] ) ) );
		$this->assertNotFalse( wp_next_scheduled( Lifecycle\HOOK_FANOUT, [ $second ] ) );

		Lifecycle\prepare_sites( $second );

		$this->assertSame( [ $main, $second ], array_values( array_filter( $sites, [ $this, 'is_prepared' ] ) ) );
		$this->assertTrue( $this->has_no_stored_rules( $archived ), 'The archived site kept rules without the llms.txt route.' );
		$this->assertFalse( wp_next_scheduled( Lifecycle\HOOK_FANOUT, [ $archived ] ) );
	}

	/**
	 * A site created already archived gets its rules cleared but no build, as at network activation.
	 *
	 * @return void
	 */
	public function test_site_created_out_of_service_gets_no_build(): void {
		$site_id = self::factory()->blog->create( [ 'archived' => 1 ] );

		$this->assertTrue( $this->has_no_stored_rules( $site_id ) );
		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * A site not yet activated, which core marks `deleted = 2`, gets no build at network activation.
	 *
	 * @return void
	 */
	public function test_network_activation_skips_a_site_awaiting_activation(): void {
		$site_id = self::factory()->blog->create();
		update_blog_status( $site_id, 'deleted', '2' );
		$this->reset( [ $site_id ] );

		Lifecycle\prepare_sites( $site_id - 1 );

		$this->assertTrue( $this->has_no_stored_rules( $site_id ) );
		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * A site restored from archived, spam or deleted gets a build scheduled, whether or not it was built before.
	 *
	 * @dataProvider status_provider
	 *
	 * @param string $status Site status field.
	 * @return void
	 */
	public function test_restored_site_gets_a_build( string $status ): void {
		$site_id = self::factory()->blog->create();
		update_blog_status( $site_id, $status, '1' );
		$this->reset( [ $site_id ] );

		update_blog_status( $site_id, $status, '0' );

		$this->assertTrue( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * Returns each site status that takes a site out of service.
	 *
	 * @return array<string, array{string}>
	 */
	public static function status_provider(): array {
		return [
			'archived' => [ 'archived' ],
			'spam'     => [ 'spam' ],
			'deleted'  => [ 'deleted' ],
		];
	}

	/**
	 * With the plugin listed on the main site only, restoring a site where it is inactive queues nothing there.
	 *
	 * @return void
	 */
	public function test_restored_site_without_the_plugin_gets_no_build(): void {
		$this->activate_on_main_site_only();
		$site_id = self::factory()->blog->create( [ 'archived' => 1 ] );
		$this->reset( [ $site_id ] );

		update_blog_status( $site_id, 'archived', '0' );

		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * With the plugin listed on the main site only, restoring a site that lists it too schedules its build.
	 *
	 * @return void
	 */
	public function test_restored_site_with_the_plugin_gets_a_build(): void {
		$this->activate_on_main_site_only();
		$site_id = self::factory()->blog->create( [ 'archived' => 1 ] );
		update_blog_option( $site_id, 'active_plugins', [ plugin_basename( LlmsTxt\PLUGIN_FILE ) ] );
		$this->reset( [ $site_id ] );

		update_blog_status( $site_id, 'archived', '0' );

		$this->assertTrue( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * With the plugin listed on the main site only, a new site where it is inactive gets no build.
	 *
	 * @return void
	 */
	public function test_new_site_without_the_plugin_gets_no_build(): void {
		$this->activate_on_main_site_only();

		$site_id = self::factory()->blog->create();

		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * Restoring a site while switched to it still judges by the request's site, not the switched one.
	 *
	 * @return void
	 */
	public function test_restore_while_switched_judges_by_the_requests_site(): void {
		$this->activate_on_main_site_only();
		$site_id = self::factory()->blog->create( [ 'archived' => 1 ] );
		$this->reset( [ $site_id ] );

		switch_to_blog( $site_id );
		update_blog_status( $site_id, 'archived', '0' );
		restore_current_blog();

		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * A network-active plugin runs on every site, even when the main site's own list also names it.
	 *
	 * @return void
	 */
	public function test_restored_site_gets_a_build_when_network_active(): void {
		$this->activate_on_main_site_only();
		update_site_option( 'active_sitewide_plugins', [ plugin_basename( LlmsTxt\PLUGIN_FILE ) => time() ] );
		$site_id = self::factory()->blog->create( [ 'archived' => 1 ] );
		$this->reset( [ $site_id ] );

		update_blog_status( $site_id, 'archived', '0' );

		$this->assertTrue( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * A site taken out of one status but still in another gets no build.
	 *
	 * @return void
	 */
	public function test_site_still_out_of_service_gets_no_build(): void {
		$site_id = self::factory()->blog->create();
		update_blog_status( $site_id, 'archived', '1' );
		update_blog_status( $site_id, 'spam', '1' );
		$this->reset( [ $site_id ] );

		update_blog_status( $site_id, 'archived', '0' );

		$this->assertFalse( $this->has_pending_rebuild( $site_id ) );
	}

	/**
	 * A site deleted between batches does not shift the next batch past a site that is still there.
	 *
	 * Each batch runs with the arguments the previous one queued, as cron would run it.
	 *
	 * @return void
	 */
	public function test_site_deleted_between_batches_skips_no_site(): void {
		global $wpdb;

		add_filter( 'llms_txt_network_batch_size', fn (): int => 2 );
		$first = self::factory()->blog->create();
		$sites = [ self::factory()->blog->create(), self::factory()->blog->create() ];
		$this->reset( $sites );
		Lifecycle\prepare_sites( 0 );

		// The fan-out reads only the blogs table, so removing the row is the deletion it sees.
		$wpdb->delete( $wpdb->blogs, [ 'blog_id' => $first ] );
		wp_cache_set_sites_last_changed();
		Lifecycle\prepare_sites( ...$this->queued_batch_args() );

		$this->assertSame( $sites, array_values( array_filter( $sites, [ $this, 'is_prepared' ] ) ) );
	}

	/**
	 * The next batch is queued before this one is prepared, so a fatal error mid-batch cannot end the chain.
	 *
	 * @return void
	 */
	public function test_next_batch_is_queued_before_this_one_is_prepared(): void {
		add_filter( 'llms_txt_network_batch_size', fn (): int => 1 );
		// delete_option() fires its action only for a row that exists.
		$this->reset( [ get_main_site_id() ] );
		$queued = null;
		add_action( 'delete_option_rewrite_rules', function () use ( &$queued ): void {
			$queued ??= wp_next_scheduled( Lifecycle\HOOK_FANOUT, [ get_main_site_id() ] );
		} );

		Lifecycle\prepare_sites( 0 );

		$this->assertIsInt( $queued, 'The next batch was not queued when the first site was prepared.' );
	}

	/**
	 * Network deactivation removes every site's stored rules once core saves the network's active plugin list.
	 *
	 * Rules cleared while the plugin is still active could be rebuilt with the llms.txt rule, routing /llms.txt to a dead query var.
	 *
	 * @return void
	 */
	public function test_network_deactivation_clears_every_sites_rules(): void {
		$archived = self::factory()->blog->create();
		update_blog_status( $archived, 'archived', '1' );
		$sites = [ get_current_blog_id(), self::factory()->blog->create(), $archived ];
		$this->reset( $sites );
		update_site_option( 'active_sitewide_plugins', [ plugin_basename( LlmsTxt\PLUGIN_FILE ) => time() ] );

		Lifecycle\deactivate( true );

		$this->assertNotFalse( get_option( 'rewrite_rules' ), 'Rules were cleared while the plugin was still active.' );

		update_site_option( 'active_sitewide_plugins', [] );

		foreach ( $sites as $site_id ) {
			switch_to_blog( $site_id );
			$rules = get_option( 'rewrite_rules' );
			restore_current_blog();

			$this->assertFalse( $rules, "Site $site_id still has stored rewrite rules." );
		}
	}

	/**
	 * Renaming an author on one site leaves other sites to pick it up at their next rebuild, since each site refreshes only its own file.
	 *
	 * @return void
	 */
	public function test_author_rename_schedules_nothing_on_other_sites(): void {
		$shown = $this->author_shown_on_another_site();

		wp_update_user( [
			'ID'           => $shown['user'],
			'display_name' => 'Renamed',
		] );

		$this->assertFalse( $this->has_pending_rebuild( $shown['site'] ) );
	}

	/**
	 * Creates a site with a ticked post by a new author whose description shows the author's name.
	 *
	 * @return array{user: int, site: int} User and site IDs.
	 */
	private function author_shown_on_another_site(): array {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $user_id, 'author' );

		switch_to_blog( $site_id );
		$post_id = self::factory()->post->create( [ 'post_author' => $user_id ] );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );
		update_post_meta( $post_id, Yoast\META_DESCRIPTION, 'By %%name%%' );
		restore_current_blog();

		$this->reset( [ $site_id ] );

		return [
			'user' => $user_id,
			'site' => $site_id,
		];
	}

	/**
	 * Whether a site has no stored rewrite rules and a rebuild pending in its own cron.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	public function is_prepared( int $site_id ): bool {
		return $this->has_no_stored_rules( $site_id ) && $this->has_pending_rebuild( $site_id );
	}

	/**
	 * Whether a site has no stored rewrite rules, so its next request rebuilds them.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	private function has_no_stored_rules( int $site_id ): bool {
		switch_to_blog( $site_id );
		$cleared = get_option( 'rewrite_rules' ) === false;
		restore_current_blog();

		return $cleared;
	}

	/**
	 * Whether a site has a rebuild pending in its own cron.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	private function has_pending_rebuild( int $site_id ): bool {
		switch_to_blog( $site_id );
		$pending = wp_next_scheduled( Scheduler\HOOK_REBUILD ) !== false;
		restore_current_blog();

		return $pending;
	}

	/**
	 * Returns the arguments of the one queued fan-out batch on the current site.
	 *
	 * @return array
	 */
	private function queued_batch_args(): array {
		$queued = [];

		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ Lifecycle\HOOK_FANOUT ] ?? [] as $event ) {
				$queued[] = $event['args'];
			}
		}

		$this->assertCount( 1, $queued, 'Expected exactly one queued batch.' );

		return $queued[0];
	}

	/**
	 * Lists the plugin as active on the main site only, as a single site converted to a network leaves it.
	 *
	 * The suite loads the plugin outside both plugin lists, which counts as running on every site.
	 *
	 * @return void
	 */
	private function activate_on_main_site_only(): void {
		update_site_option( 'active_sitewide_plugins', [] );
		update_option( 'active_plugins', [ plugin_basename( LlmsTxt\PLUGIN_FILE ) ] );
	}

	/**
	 * Gives each site stored rewrite rules and no pending rebuild, undoing what site creation did.
	 *
	 * @param int[] $site_ids Site IDs.
	 * @return void
	 */
	private function reset( array $site_ids ): void {
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			update_option( 'rewrite_rules', [ 'stale' => 'index.php' ] );
			wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
			restore_current_blog();
		}
	}

	/**
	 * Creates a published, ticked post on the current site.
	 *
	 * @param string $title Post title.
	 * @return int Post ID.
	 */
	private function ticked_post( string $title ): int {
		$post_id = self::factory()->post->create( [
			'post_title'   => $title,
			'post_excerpt' => '',
		] );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		return $post_id;
	}
}
