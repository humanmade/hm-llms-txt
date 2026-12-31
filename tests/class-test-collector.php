<?php
/**
 * Selection tests: which posts the file lists is the product's central rule.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Editor;
use LlmsTxt\Settings_Page;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Opt-in post selection tests, on the fallback path without Yoast SEO.
 */
class Test_Collector extends WP_UnitTestCase {

	use Helpers;

	/**
	 * Turns off Yoast SEO data, so these tests cover the fallback, and registers the include meta.
	 *
	 * The base test case unregisters every meta key after each test, so the registration
	 * `init` made is gone for every test but the first.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		Editor\register_include_meta();
	}

	/**
	 * Removes post types registered by a test; the base test case leaves them registered.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( [ 'llms_with_fields', 'llms_no_fields', 'llms_private_type' ] as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				unregister_post_type( $post_type );
			}
		}

		foreach ( [ 'llms_user_tax', 'llms_private_type_tax', 'llms_hidden_tax', 'llms_public_tax', 'llms_media_tax' ] as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}

		parent::tear_down();
	}

	/**
	 * Only public taxonomies of a public post type get a section, whether they come from the default list or the filter.
	 *
	 * @return void
	 */
	public function test_taxonomies_are_public_and_of_public_post_types(): void {
		register_post_type( 'llms_private_type', [ 'public' => false ] );
		register_taxonomy( 'llms_public_tax', 'post', [ 'public' => true ] );
		register_taxonomy( 'llms_user_tax', 'user', [ 'public' => true ] );
		register_taxonomy( 'llms_private_type_tax', 'llms_private_type', [ 'public' => true ] );
		register_taxonomy( 'llms_hidden_tax', 'post', [ 'public' => false ] );

		$this->assertContains( 'llms_public_tax', Collector\taxonomies() );
		$this->assertContains( 'category', Collector\taxonomies() );
		$this->assertNotContains( 'llms_user_tax', Collector\taxonomies() );
		$this->assertNotContains( 'llms_private_type_tax', Collector\taxonomies() );

		add_filter( 'llms_txt_taxonomies', fn (): array => [ 'llms_user_tax', 'llms_private_type_tax', 'llms_hidden_tax', 'llms_public_tax' ] );

		$this->assertSame( [ 'llms_public_tax' ], Collector\taxonomies() );
	}

	/**
	 * The per-type limit and terms-per-taxonomy filters are held to 1 to 50, so 0 cannot list none, or every term.
	 *
	 * @return void
	 */
	public function test_limit_filters_are_held_to_one_to_fifty(): void {
		add_filter( 'llms_txt_posts_per_type', fn (): int => 0 );
		add_filter( 'llms_txt_terms_per_taxonomy', fn (): int => 0 );

		$this->assertSame( 1, Collector\limit( 'post' ) );
		$this->assertSame( 1, Collector\terms_per_taxonomy( 'category' ) );

		add_filter( 'llms_txt_posts_per_type', fn (): int => 500, 11 );
		add_filter( 'llms_txt_terms_per_taxonomy', fn (): int => 500, 11 );

		$this->assertSame( 50, Collector\limit( 'post' ) );
		$this->assertSame( 50, Collector\terms_per_taxonomy( 'category' ) );
	}

	/**
	 * The terms-per-taxonomy filter sets how many categories are listed, and receives the taxonomy.
	 *
	 * @return void
	 */
	public function test_terms_per_taxonomy_filter_sets_how_many_categories_are_listed(): void {
		$post_id = self::factory()->post->create();
		wp_set_post_categories( $post_id, self::factory()->category->create_many( 8 ) );
		$seen = [];
		add_filter( 'llms_txt_terms_per_taxonomy', function ( int $number, string $taxonomy ) use ( &$seen ): int {
			$seen[] = $taxonomy;
			return 7;
		}, 10, 2 );

		$this->assertCount( 7, Collector\terms( 'category' ) );
		$this->assertSame( [ 'category' ], $seen );
		$this->assertStringContainsString( 'which lists the 7 with the most posts', $this->settings_form() );
		remove_all_filters( 'llms_txt_terms_per_taxonomy' );
		$this->assertCount( 5, Collector\terms( 'category' ) );
	}

	/**
	 * Returns the settings form's HTML.
	 *
	 * @return string
	 */
	private function settings_form(): string {
		ob_start();
		Settings_Page\render_fields( [] );

		return (string) ob_get_clean();
	}

	/**
	 * A public taxonomy of attachments only gets no section, unless `llms_txt_taxonomy_post_types` adds attachments; the filter can add other types too.
	 *
	 * @return void
	 */
	public function test_media_taxonomies_are_left_out_unless_a_filter_adds_attachments(): void {
		register_taxonomy( 'llms_media_tax', 'attachment', [ 'public' => true ] );
		register_post_type( 'llms_private_type', [ 'public' => false ] );
		register_taxonomy( 'llms_private_type_tax', 'llms_private_type', [ 'public' => true ] );

		$this->assertNotContains( 'llms_media_tax', Collector\taxonomies() );

		add_filter( 'llms_txt_taxonomy_post_types', fn ( array $types ): array => [ ...$types, 'attachment', 'llms_private_type' ] );

		$this->assertContains( 'llms_media_tax', Collector\taxonomies() );
		$this->assertContains( 'llms_private_type_tax', Collector\taxonomies() );
	}

	/**
	 * Only posts ticked through the block editor's REST save are selected, and unticking removes them.
	 *
	 * Unticking through REST leaves a meta row behind, so this also fails if the query
	 * only checks that the key exists.
	 *
	 * @return void
	 */
	public function test_only_posts_ticked_in_the_editor_are_selected(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$ticked   = self::factory()->post->create();
		$unticked = self::factory()->post->create();
		self::factory()->post->create();

		$this->assertSame( 200, $this->save_include( $ticked, true ) );
		$this->assertSame( 200, $this->save_include( $unticked, true ) );
		$this->assertSame( 200, $this->save_include( $unticked, false ) );

		$this->assertSame( [ $ticked ], $this->selected_ids( 'post' ) );
	}

	/**
	 * Ticked posts that are not public are never selected.
	 *
	 * @return void
	 */
	public function test_unpublished_and_password_protected_posts_are_never_selected(): void {
		$published = $this->ticked_post();
		$this->ticked_post( [ 'post_status' => 'draft' ] );
		$this->ticked_post( [ 'post_status' => 'pending' ] );
		$this->ticked_post( [ 'post_status' => 'private' ] );
		$this->ticked_post( [ 'post_password' => 'secret' ] );
		wp_trash_post( $this->ticked_post() );

		$this->assertSame( [ $published ], $this->selected_ids( 'post' ) );
	}

	/**
	 * A `llms_txt_query_args` callback cannot list drafts, private or password-protected posts.
	 *
	 * @return void
	 */
	public function test_query_args_filter_cannot_select_posts_that_are_not_public(): void {
		$published = $this->ticked_post();
		$this->ticked_post( [ 'post_status' => 'draft' ] );
		$this->ticked_post( [ 'post_status' => 'private' ] );
		$this->ticked_post( [ 'post_password' => 'secret' ] );
		// Core adds sticky posts in a second query that checks only their status.
		stick_post( self::factory()->post->create( [ 'post_password' => 'other' ] ) );
		add_filter( 'llms_txt_query_args', function ( array $args ): array {
			$args['post_status']         = 'any';
			$args['post_password']       = 'secret';
			$args['ignore_sticky_posts'] = false;
			unset( $args['has_password'] );

			return $args;
		} );

		$this->assertSame( [ $published ], $this->selected_ids( 'post' ) );
	}

	/**
	 * The most recently modified ticked posts are selected, up to the per-type limit.
	 *
	 * @return void
	 */
	public function test_selects_the_most_recently_modified_up_to_the_limit(): void {
		$by_age = [];

		// New posts take post_modified from post_date, so each is a day older than the last.
		for ( $days = 1; $days <= 7; $days++ ) {
			$by_age[] = $this->ticked_post( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( "-$days days" ) ) ] );
		}

		// Editing the oldest post makes it the most recently modified, though it was published last.
		$edited = array_pop( $by_age );
		wp_update_post( [
			'ID'           => $edited,
			'post_content' => 'Edited.',
		] );
		array_unshift( $by_age, $edited );

		$this->assertSame( array_slice( $by_age, 0, 5 ), $this->selected_ids( 'post' ) );

		add_filter( 'llms_txt_posts_per_type', fn (): int => 2 );

		$this->assertSame( array_slice( $by_age, 0, 2 ), $this->selected_ids( 'post' ) );
	}

	/**
	 * Posts published over a year ago drop out, even when edited since; pages of the same age do not.
	 *
	 * @return void
	 */
	public function test_only_posts_expire_after_a_year(): void {
		$old  = [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) ) ];
		$post = $this->ticked_post( $old );
		$page = $this->ticked_post( $old + [ 'post_type' => 'page' ] );
		wp_update_post( [
			'ID'           => $post,
			'post_content' => 'Edited.',
		] );

		$this->assertSame( [], $this->selected_ids( 'post' ) );
		$this->assertSame( [ $page ], $this->selected_ids( 'page' ) );

		add_filter( 'llms_txt_max_age', fn (): int => 0 );

		$this->assertSame( [ $post ], $this->selected_ids( 'post' ) );
	}

	/**
	 * A post type added through the filter is listed only if it supports custom fields,
	 * because REST would silently discard the checkbox meta on any other type.
	 *
	 * @return void
	 */
	public function test_post_types_without_custom_fields_support_are_dropped(): void {
		register_post_type( 'llms_with_fields', [ 'supports' => [ 'title', 'custom-fields' ] ] );
		register_post_type( 'llms_no_fields', [ 'supports' => [ 'title' ] ] );
		add_filter( 'llms_txt_post_types', fn (): array => [ 'page', 'llms_no_fields', 'llms_with_fields', 'not_registered' ] );

		$this->assertSame( [ 'page', 'llms_with_fields' ], Collector\post_types() );
	}

	/**
	 * Creates a published post with the include meta ticked.
	 *
	 * @param array $args Post fields overriding the factory defaults.
	 * @return int Post ID.
	 */
	private function ticked_post( array $args = [] ): int {
		$post_id = self::factory()->post->create( $args );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		return $post_id;
	}

	/**
	 * Saves the include meta through the REST route the block editor uses.
	 *
	 * @param int  $post_id   Post ID.
	 * @param bool $is_ticked Whether the box is ticked.
	 * @return int HTTP status.
	 */
	private function save_include( int $post_id, bool $is_ticked ): int {
		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/$post_id" );
		$request->set_body_params( [ 'meta' => [ LlmsTxt\META_INCLUDE => $is_ticked ] ] );

		return rest_do_request( $request )->get_status();
	}
}
