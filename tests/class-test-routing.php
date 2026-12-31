<?php
/**
 * Serving tests: the response contract, since cache expiry is the only invalidation.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Lifecycle;
use LlmsTxt\Rebuild;
use LlmsTxt\Routing;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use WP_UnitTestCase;

/**
 * /llms.txt routing and response tests.
 */
class Test_Routing extends WP_UnitTestCase {

	/**
	 * Starts each test with no rebuild pending; the SEO plugin's first load schedules one before any test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Restores plain permalinks; the base test case does not reset them for a plugin suite.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * A built file is served as plain text with a public cache lifetime.
	 *
	 * @return void
	 */
	public function test_built_file_is_served_with_a_cache_lifetime(): void {
		Storage\save( "# Acme\n" );

		$response = Routing\response();

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( "# Acme\n", $response['body'] );
		$this->assertSame( 'text/plain; charset=utf-8', $response['headers']['Content-Type'] );
		$this->assertSame( 'public, s-maxage=300, max-age=3600', $response['headers']['Cache-Control'] );
		$this->assertSame( 'nosniff', $response['headers']['X-Content-Type-Options'] );

		add_filter( 'llms_txt_cache_ttl', fn (): int => 60 );
		add_filter( 'llms_txt_cdn_ttl', fn (): int => 30 );

		$this->assertSame( 'public, s-maxage=30, max-age=60', Routing\response()['headers']['Cache-Control'] );
	}

	/**
	 * Before the first build, a rebuild is scheduled and a 503 that no cache may keep is returned.
	 *
	 * A cached 503 would hold for the whole cache lifetime, and building now would run in the request.
	 *
	 * @return void
	 */
	public function test_unbuilt_file_schedules_a_build_and_is_not_cached(): void {
		add_filter( 'llms_txt_rebuild_delay', fn (): int => 30 );

		$response = Routing\response();

		$this->assertSame( 503, $response['status'] );
		$this->assertSame( 'no-store', $response['headers']['Cache-Control'] );
		$this->assertSame( '30', $response['headers']['Retry-After'] );
		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
		$this->assertSame( '', Storage\get() );
	}

	/**
	 * A build that wrote no text is served empty, not treated as missing and built again on every request.
	 *
	 * @return void
	 */
	public function test_empty_build_is_served_and_not_rebuilt(): void {
		add_filter( 'llms_txt_content', '__return_empty_string' );
		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		$response = Routing\response();

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( '', $response['body'] );
		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A request in another language, whose type labels are translated, does not schedule a rebuild.
	 *
	 * @return void
	 */
	public function test_translated_labels_do_not_rebuild(): void {
		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
		$type        = get_post_type_object( 'post' );
		$label       = $type->label;
		$type->label = 'Beiträge';

		Routing\response();
		$type->label = $label;

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A file built with the SEO plugin, served after it stops being used, is still served and schedules a rebuild.
	 *
	 * Deactivating a plugin fires no change hook on the sites it served.
	 *
	 * @return void
	 */
	public function test_file_built_from_other_inputs_is_served_and_rebuilt(): void {
		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		$this->assertSame( 200, Routing\response()['status'] );
		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ), 'An unchanged file was rebuilt.' );

		add_filter( 'llms_txt_use_yoast', '__return_false' );
		$response = Routing\response();

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( Storage\get(), $response['body'] );
		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A deploy that changes only a listed type's limit or age cutoff, or a taxonomy's number of terms, through a filter schedules a rebuild on the next request.
	 *
	 * @dataProvider selection_filters
	 *
	 * @param string $filter Filter whose result changes.
	 * @return void
	 */
	public function test_changed_selection_filter_rebuilds( string $filter ): void {
		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		add_filter( $filter, fn (): int => 2 );
		Routing\response();

		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * Filters that change which ticked posts are selected.
	 *
	 * @return array<string, array{string}>
	 */
	public static function selection_filters(): array {
		return [
			'posts per type'     => [ 'llms_txt_posts_per_type' ],
			'maximum age'        => [ 'llms_txt_max_age' ],
			'terms per taxonomy' => [ 'llms_txt_terms_per_taxonomy' ],
		];
	}

	/**
	 * Requests with the same filters agree on the hash, so an unchanged site is not rebuilt on every request.
	 *
	 * @return void
	 */
	public function test_unchanged_selection_filters_do_not_rebuild(): void {
		add_filter( 'llms_txt_posts_per_type', fn (): int => 2 );
		add_filter( 'llms_txt_max_age', fn (): int => DAY_IN_SECONDS );
		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Routing\response();

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A rebuild that sees other inputs than requests do, as when a filter lists other post types in cron, still settles.
	 *
	 * The rebuild stores the hash the request asked for, so the next request does not ask again.
	 *
	 * @return void
	 */
	public function test_rebuild_answers_the_inputs_a_request_saw(): void {
		$cron_post_types = fn (): array => [ 'post' ];
		add_filter( 'llms_txt_post_types', $cron_post_types );
		Rebuild\rebuild();
		remove_filter( 'llms_txt_post_types', $cron_post_types );

		Routing\response();

		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );

		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
		add_filter( 'llms_txt_post_types', $cron_post_types );
		Rebuild\rebuild();
		remove_filter( 'llms_txt_post_types', $cron_post_types );

		Routing\response();

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ), 'A request asked again after the rebuild it asked for.' );
	}

	/**
	 * A site with llms.txt disabled answers 404 and queues no rebuild.
	 *
	 * @return void
	 */
	public function test_disabled_site_answers_404(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );

		$this->assertSame( 404, Routing\response()['status'] );
		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A disabled site's 404 is cacheable for the rebuild delay, so crawler hits stop at the CDN.
	 *
	 * @return void
	 */
	public function test_disabled_site_404_is_cached_for_the_rebuild_delay(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );
		add_filter( 'llms_txt_rebuild_delay', fn (): int => 30 );

		$this->assertSame( 'public, max-age=30', Routing\response()['headers']['Cache-Control'] ?? null );
	}

	/**
	 * A logged-in user's 404 is never cacheable: the theme renders it with their admin bar.
	 *
	 * @return void
	 */
	public function test_disabled_site_404_is_not_cached_for_logged_in_users(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$headers = Routing\response()['headers'];

		$this->assertStringContainsString( 'private', $headers['Cache-Control'] ?? '' );
		$this->assertStringNotContainsString( 'public', $headers['Cache-Control'] ?? '' );
		$this->assertNotContains( false, $headers, 'A header value would be sent as an empty string.' );
	}

	/**
	 * A negative rebuild delay gives a valid `max-age`, never a negative one.
	 *
	 * @return void
	 */
	public function test_disabled_site_404_max_age_is_never_negative(): void {
		add_filter( 'llms_txt_enabled', '__return_false' );
		add_filter( 'llms_txt_rebuild_delay', fn (): int => -60 );

		$this->assertSame( 'public, max-age=0', Routing\response()['headers']['Cache-Control'] ?? null );
	}

	/**
	 * Under a trailing-slash permalink structure, /llms.txt is not redirected to /llms.txt/.
	 *
	 * @return void
	 */
	public function test_llms_txt_is_not_redirected_to_a_trailing_slash(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$url = home_url( '/llms.txt' );

		$this->go_to( $url );

		$this->assertSame( '1', get_query_var( Routing\QUERY_VAR ) );
		$this->assertFalse( is_404(), 'The rule\'s fallback 404 applied while the plugin was active.' );
		$this->assertNull( redirect_canonical( $url, false ) );
	}

	/**
	 * A stored rule left behind once the plugin is gone answers 404, not the home page or a page slugged llms-txt.
	 *
	 * A deploy that removes the plugin fires no deactivation hook, so nothing clears the rule.
	 *
	 * @return void
	 */
	public function test_leftover_rule_answers_404_without_the_plugin(): void {
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create( [
			'post_type' => 'page',
			'post_name' => 'llms-txt',
		] );
		remove_filter( 'query_vars', 'LlmsTxt\\Routing\\add_query_var' );
		remove_filter( 'request', 'LlmsTxt\\Routing\\drop_fallback_404' );
		remove_filter( 'posts_pre_query', 'LlmsTxt\\Routing\\skip_main_query' );

		$this->go_to( home_url( '/llms.txt' ) );

		$this->assertTrue( is_404() );
		$this->assertSame( [], $GLOBALS['wp_query']->posts );
	}

	/**
	 * With pretty permalinks, the query var on any other path is ignored, so /llms.txt is the file's only URL.
	 *
	 * @return void
	 */
	public function test_query_var_elsewhere_is_ignored_with_pretty_permalinks(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create( [ 'post_name' => 'hello' ] );

		$this->go_to( add_query_arg( Routing\QUERY_VAR, '1', get_permalink( $post_id ) ) );

		$this->assertSame( '', get_query_var( Routing\QUERY_VAR ) );
		$this->assertTrue( is_single( $post_id ), 'The post was not served at its own URL.' );
	}

	/**
	 * With pretty permalinks, the query var cannot turn a URL that would 404 into a page.
	 *
	 * @return void
	 */
	public function test_query_var_on_an_unknown_path_still_404s_with_pretty_permalinks(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$this->go_to( home_url( '/a/b/c/?' . Routing\QUERY_VAR . '=1' ) );

		$this->assertTrue( is_404() );
		$this->assertSame( '', get_query_var( Routing\QUERY_VAR ) );
	}

	/**
	 * With plain permalinks there are no rewrite rules, so /?llms_txt=1 stays the file's URL.
	 *
	 * @return void
	 */
	public function test_query_var_on_home_serves_with_plain_permalinks(): void {
		$this->go_to( home_url( '/?' . Routing\QUERY_VAR . '=1' ) );

		$this->assertSame( '1', get_query_var( Routing\QUERY_VAR ) );
	}

	/**
	 * The main query for /llms.txt fetches no posts, while the home page's still does.
	 *
	 * @return void
	 */
	public function test_llms_txt_runs_no_posts_query(): void {
		self::factory()->post->create();

		$this->go_to( home_url( '/?' . Routing\QUERY_VAR . '=1' ) );

		$this->assertSame( [], $GLOBALS['wp_query']->posts );

		$this->go_to( home_url( '/' ) );

		$this->assertNotEmpty( $GLOBALS['wp_query']->posts );
	}

	/**
	 * Activation clears the stored rewrite rules, so the llms.txt rule is added on the next request, and schedules the first build.
	 *
	 * @return void
	 */
	public function test_activation_rebuilds_rules_and_schedules_the_first_build(): void {
		update_option( 'rewrite_rules', [ 'stale' => 'index.php' ] );

		Lifecycle\activate();

		$this->assertFalse( get_option( 'rewrite_rules' ) );
		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * Deactivation clears any pending rebuild, and the stored rewrite rules once core saves the active plugin list.
	 *
	 * Until then every request still registers the llms.txt rule, so rules cleared earlier could be rebuilt with it.
	 *
	 * @return void
	 */
	public function test_deactivation_removes_rules_after_the_plugin_list_is_saved(): void {
		update_option( 'active_plugins', [ plugin_basename( LlmsTxt\PLUGIN_FILE ) ] );
		update_option( 'rewrite_rules', [ 'stale' => 'index.php' ] );
		Scheduler\schedule();

		Lifecycle\deactivate();

		$this->assertNotFalse( get_option( 'rewrite_rules' ), 'Rules were cleared while the plugin was still active.' );
		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );

		update_option( 'active_plugins', [] );

		$this->assertFalse( get_option( 'rewrite_rules' ) );
	}
}
