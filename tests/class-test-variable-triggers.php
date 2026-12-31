<?php
/**
 * Variable trigger tests: a description built from other data is rebuilt when that data changes.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Rebuild;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Variable_Triggers;
use LlmsTxt\Yoast;
use WPSEO_Options;
use WP_UnitTestCase;

/**
 * Rebuilds for SEO description variables.
 */
class Test_Variable_Triggers extends WP_UnitTestCase {

	use Helpers;

	/**
	 * Starts each test with no rebuild pending and a public type the settings do not list.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		register_post_type( 'book', [
			'public'   => true,
			'supports' => [ 'title', 'custom-fields' ],
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Clears the SEO plugin's static option cache; the database changes roll back on their own.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unregister_post_type( 'book' );
		WPSEO_Options::clear_cache();
		parent::tear_down();
	}

	/**
	 * Renaming an unticked parent rebuilds when a ticked child's description shows the parent's title.
	 *
	 * @return void
	 */
	public function test_parent_title_change_rebuilds_a_child_that_shows_it(): void {
		$parent_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ticked_post( '%%parent_title%% team', [
			'post_type'   => 'page',
			'post_parent' => $parent_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $parent_id,
			'post_title' => 'Renamed',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a parent whose children do not show its title schedules nothing.
	 *
	 * @return void
	 */
	public function test_parent_title_change_ignores_children_that_do_not_show_it(): void {
		$parent_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ticked_post( 'Our team', [
			'post_type'   => 'page',
			'post_parent' => $parent_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $parent_id,
			'post_title' => 'Renamed',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Saving a parent without changing its title schedules nothing, even when a ticked child shows the title.
	 *
	 * @return void
	 */
	public function test_parent_save_without_title_change_schedules_nothing(): void {
		$parent_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ticked_post( '%%parent_title%% team', [
			'post_type'   => 'page',
			'post_parent' => $parent_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'           => $parent_id,
			'post_content' => 'Edited',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a term in an unlisted taxonomy rebuilds when a ticked post's description shows it.
	 *
	 * @return void
	 */
	public function test_term_rename_rebuilds_a_post_that_shows_it(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->category->create();
		$this->ticked_post( 'Filed under %%category%%', [ 'post_category' => [ $term_id ] ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_term( $term_id, 'category', [ 'name' => 'Renamed' ] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Changing a term's description rebuilds when a ticked post's description shows it.
	 *
	 * @return void
	 */
	public function test_term_description_change_rebuilds_a_post_that_shows_it(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->category->create();
		$this->ticked_post( '%%ct_desc_category%%', [ 'post_category' => [ $term_id ] ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_term( $term_id, 'category', [ 'description' => 'New description' ] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Saving a term without changing its name or description schedules nothing.
	 *
	 * @return void
	 */
	public function test_term_save_without_a_shown_change_schedules_nothing(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->category->create();
		$this->ticked_post( 'Filed under %%category%%', [ 'post_category' => [ $term_id ] ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_term( $term_id, 'category', [ 'slug' => 'new-slug' ] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a term that no ticked post has schedules nothing.
	 *
	 * @return void
	 */
	public function test_unrelated_term_rename_schedules_nothing(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$this->ticked_post( 'Filed under %%category%%', [ 'post_category' => [ self::factory()->category->create() ] ] );
		$unrelated_id = self::factory()->category->create();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_term( $unrelated_id, 'category', [ 'name' => 'Renamed' ] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Deleting a term rebuilds when a ticked post's description showed it.
	 *
	 * @return void
	 */
	public function test_term_deletion_rebuilds_a_post_that_showed_it(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->tag->create();
		$post_id = $this->ticked_post( 'Tagged %%ct_post_tag%%' );
		wp_set_post_terms( $post_id, [ $term_id ], 'post_tag' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_delete_term( $term_id, 'post_tag' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Deleting a term on no posts schedules nothing, although a ticked post elsewhere shows its terms.
	 *
	 * @return void
	 */
	public function test_unused_term_deletion_schedules_nothing(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$this->ticked_post( 'Tagged %%ct_post_tag%%' );
		$term_id = self::factory()->tag->create();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_delete_term( $term_id, 'post_tag' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Assigning terms without saving the post rebuilds when its description shows them, for each term variable.
	 *
	 * @dataProvider term_variables
	 *
	 * @param string $variable Variable in the description.
	 * @param string $taxonomy Taxonomy of the assigned term.
	 * @return void
	 */
	public function test_term_assignment_without_a_save_rebuilds_a_post_that_shows_it( string $variable, string $taxonomy ): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->term->create( [ 'taxonomy' => $taxonomy ] );
		$post_id = $this->ticked_post( "Filed under {$variable}" );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_set_object_terms( $post_id, [ $term_id ], $taxonomy );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Variables that show a post's terms, with a taxonomy whose terms they show.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function term_variables(): array {
		return [
			'category'             => [ '%%category%%', 'category' ],
			'category title'       => [ '%%category_title%%', 'category' ],
			'tag'                  => [ '%%tag%%', 'post_tag' ],
			'primary category'     => [ '%%primary_category%%', 'category' ],
			'custom taxonomy'      => [ '%%ct_post_tag%%', 'post_tag' ],
			'custom taxonomy desc' => [ '%%ct_desc_category%%', 'category' ],
		];
	}

	/**
	 * Setting a post's terms to the ones it already has schedules nothing.
	 *
	 * @return void
	 */
	public function test_unchanged_term_assignment_schedules_nothing(): void {
		add_filter( 'llms_txt_taxonomies', '__return_empty_array' );
		$term_id = self::factory()->category->create();
		$post_id = $this->ticked_post( 'Filed under %%category%%', [ 'post_category' => [ $term_id ] ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_set_object_terms( $post_id, [ $term_id ], 'category' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Writing a custom field without saving the post rebuilds when its description shows that field.
	 *
	 * @return void
	 */
	public function test_custom_field_change_rebuilds_a_post_that_shows_it(): void {
		$post_id = $this->ticked_post( 'From %%cf_price%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, 'price', '10' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Deleting a custom field the description shows rebuilds.
	 *
	 * @return void
	 */
	public function test_custom_field_deletion_rebuilds_a_post_that_shows_it(): void {
		$post_id = $this->ticked_post( 'From %%cf_price%%', [ 'post_type' => 'page' ] );
		update_post_meta( $post_id, 'price', '10' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		delete_post_meta( $post_id, 'price' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Deleting a custom field from every post at once rebuilds when a ticked post's description shows it.
	 *
	 * @return void
	 */
	public function test_custom_field_deletion_from_every_post_rebuilds_a_post_that_shows_it(): void {
		$post_id = $this->ticked_post( 'From %%cf_price%%', [ 'post_type' => 'page' ] );
		update_post_meta( $post_id, 'price', '10' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		delete_post_meta_by_key( 'price' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Writing a field the description does not show schedules nothing.
	 *
	 * @return void
	 */
	public function test_other_meta_change_schedules_nothing(): void {
		$post_id = $this->ticked_post( 'From %%cf_price%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, 'colour', 'red' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * A description changed during the request is read again, so a field it now shows rebuilds when written.
	 *
	 * @return void
	 */
	public function test_field_shown_by_a_description_changed_in_the_same_request_rebuilds(): void {
		$post_id = $this->ticked_post( 'Plain', [ 'post_type' => 'page' ] );
		update_post_meta( $post_id, 'colour', 'red' );
		update_post_meta( $post_id, Yoast\META_DESCRIPTION, 'From %%cf_price%%' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, 'price', '10' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Many field writes to one post during a request read the post's tick and description once.
	 *
	 * @return void
	 */
	public function test_field_writes_read_the_description_once_per_request(): void {
		$post_id = $this->ticked_post( 'Plain', [ 'post_type' => 'page' ] );
		update_post_meta( $post_id, 'first', '1' );
		$reads = 0;
		$count = function ( $value, $object_id, $meta_key ) use ( $post_id, &$reads ) {
			$reads += ( $object_id === $post_id && $meta_key === Yoast\META_DESCRIPTION ) ? 1 : 0;
			return $value;
		};
		add_filter( 'get_post_metadata', $count, 10, 3 );

		foreach ( [ 'a', 'b', 'c' ] as $key ) {
			update_post_meta( $post_id, $key, '1' );
		}

		$this->assertSame( 0, $reads );
	}

	/**
	 * A term in a user taxonomy, on a user whose ID matches a ticked post, schedules nothing.
	 *
	 * @return void
	 */
	public function test_user_taxonomy_term_schedules_nothing(): void {
		// Not public, so the file has no section for it and only the description check could schedule.
		register_taxonomy( 'team', 'user', [ 'public' => false ] );
		wp_insert_term( 'Blue', 'team' );
		$post_id = $this->ticked_post( 'In %%ct_team%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_set_object_terms( $post_id, 'Blue', 'team' );

		$this->assertSame( 0, $this->pending_rebuilds() );
		unregister_taxonomy( 'team' );
	}

	/**
	 * With no post type listed, a renamed parent schedules nothing, rather than querying posts as WP_Query's default.
	 *
	 * @return void
	 */
	public function test_no_listed_types_schedules_nothing(): void {
		$parent_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ticked_post( '%%parent_title%% news', [ 'post_parent' => $parent_id ] );
		update_option( Settings\OPTION, [ 'post_types' => [] ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $parent_id,
			'post_title' => 'Renamed',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a post of a non-hierarchical type runs no query for children that show its title.
	 *
	 * @return void
	 */
	public function test_non_hierarchical_title_change_queries_nothing(): void {
		$post_id = $this->ticked_post( 'Plain' );
		$queries = $this->count_description_queries();

		wp_update_post( [
			'ID'         => $post_id,
			'post_title' => 'Renamed',
		] );

		$this->assertSame( 0, $queries->count );
	}

	/**
	 * Core adds empty name and biography fields for every new user; those run no query for posts that show them.
	 *
	 * @return void
	 */
	public function test_new_user_with_empty_fields_queries_nothing(): void {
		$queries = $this->count_description_queries();

		self::factory()->user->create();

		$this->assertSame( 0, $queries->count );
	}

	/**
	 * Counts the post queries that look for an SEO description, which only this plugin's triggers run.
	 *
	 * @return object Its `count` property rises with each such query.
	 */
	private function count_description_queries(): object {
		$queries = (object) [ 'count' => 0 ];

		add_action( 'pre_get_posts', function ( $query ) use ( $queries ) {
			if ( str_contains( (string) wp_json_encode( $query->query_vars['meta_query'] ?? [] ), Yoast\META_DESCRIPTION ) ) {
				++$queries->count;
			}
		} );

		return $queries;
	}

	/**
	 * Editor lock meta is never treated as a shown field, so the heartbeat on an open post schedules nothing.
	 *
	 * @return void
	 */
	public function test_edit_lock_schedules_nothing(): void {
		$post_id = $this->ticked_post( '%%cf__edit_lock%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, '_edit_lock', time() . ':1' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Changing the primary category without saving the post rebuilds when its description shows it.
	 *
	 * @return void
	 */
	public function test_primary_category_change_rebuilds_a_post_that_shows_it(): void {
		$post_id = $this->ticked_post( 'In %%primary_category%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, '_yoast_wpseo_primary_category', '5' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Changing the focus keyphrase without saving the post rebuilds when its description shows it.
	 *
	 * @return void
	 */
	public function test_focus_keyphrase_change_rebuilds_a_post_that_shows_it(): void {
		$post_id = $this->ticked_post( 'All about %%focuskw%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, '_yoast_wpseo_focuskw', 'gardening' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Changing an author field rebuilds when a ticked post of theirs shows it, for each author variable.
	 *
	 * @dataProvider author_variables
	 *
	 * @param string $field    User field passed to `wp_update_user()`.
	 * @param string $variable Variable in the description.
	 * @return void
	 */
	public function test_author_change_rebuilds_a_post_that_shows_it( string $field, string $variable ): void {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->ticked_post( "By {$variable}", [
			'post_type'   => 'page',
			'post_author' => $user_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_user( [
			'ID'   => $user_id,
			$field => 'Changed',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Author fields with the variable that shows each.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function author_variables(): array {
		return [
			'display name' => [ 'display_name', '%%name%%' ],
			'first name'   => [ 'first_name', '%%author_first_name%%' ],
			'last name'    => [ 'last_name', '%%author_last_name%%' ],
			'biography'    => [ 'description', '%%user_description%%' ],
		];
	}

	/**
	 * A profile save that leaves the shown fields alone, such as a password reset, schedules nothing.
	 *
	 * @return void
	 */
	public function test_profile_save_without_a_shown_change_schedules_nothing(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->ticked_post( 'By %%name%%', [
			'post_type'   => 'page',
			'post_author' => $user_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		get_password_reset_key( get_userdata( $user_id ) );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Changing the name of a user with no ticked posts schedules nothing.
	 *
	 * @return void
	 */
	public function test_unrelated_author_change_schedules_nothing(): void {
		$this->ticked_post( 'By %%name%%', [
			'post_type'   => 'page',
			'post_author' => self::factory()->user->create( [ 'role' => 'author' ] ),
		] );
		$unrelated_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_user( [
			'ID'           => $unrelated_id,
			'display_name' => 'Renamed',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * A field change on a post that cannot be listed schedules nothing, checked post by post.
	 *
	 * @dataProvider posts_never_listed
	 *
	 * @param array $args   Post fields.
	 * @param bool  $ticked Whether the post is ticked.
	 * @param bool  $seo    Whether the SEO plugin's data is used.
	 * @return void
	 */
	public function test_field_change_on_a_post_never_listed_schedules_nothing( array $args, bool $ticked, bool $seo ): void {
		$post_id = $this->post_with_description( 'From %%cf_price%%', $args, $ticked );
		$this->use_seo( $seo );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, 'price', '10' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * An author change on a post that cannot be listed schedules nothing, checked with a query.
	 *
	 * @dataProvider posts_never_listed
	 *
	 * @param array $args   Post fields.
	 * @param bool  $ticked Whether the post is ticked.
	 * @param bool  $seo    Whether the SEO plugin's data is used.
	 * @return void
	 */
	public function test_author_change_on_a_post_never_listed_schedules_nothing( array $args, bool $ticked, bool $seo ): void {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->post_with_description( 'By %%name%%', $args + [ 'post_author' => $user_id ], $ticked );
		$this->use_seo( $seo );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_user( [
			'ID'           => $user_id,
			'display_name' => 'Renamed',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Posts that cannot be listed, and the SEO plugin's data being off.
	 *
	 * @return array<string, array{array, bool, bool}>
	 */
	public static function posts_never_listed(): array {
		return [
			'unticked'          => [ [], false, true ],
			'draft'             => [ [ 'post_status' => 'draft' ], true, true ],
			'password'          => [ [ 'post_password' => 'secret' ], true, true ],
			'unlisted type'     => [ [ 'post_type' => 'book' ], true, true ],
			'SEO data not used' => [ [], true, false ],
		];
	}

	/**
	 * A build whose descriptions show the date schedules the next build for midnight in the site's timezone.
	 *
	 * @return void
	 */
	public function test_build_with_clock_variables_schedules_local_midnight(): void {
		// Far from midnight, and never UTC, so a UTC midnight cannot pass.
		$this->set_local_time( ( time() % DAY_IN_SECONDS ) < 13 * HOUR_IN_SECONDS && ( time() % DAY_IN_SECONDS ) >= 11 * HOUR_IN_SECONDS ? 15 * HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS );
		$this->ticked_post( 'Best of %%currentyear%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Rebuild\rebuild();

		$this->assert_midnight_scheduled();
	}

	/**
	 * Within the duplicate window of midnight, the next build moves to just past the window.
	 *
	 * @return void
	 */
	public function test_build_just_before_midnight_schedules_past_the_duplicate_window(): void {
		$this->set_local_time( DAY_IN_SECONDS - 5 * MINUTE_IN_SECONDS );
		$this->ticked_post( 'Best of %%currentyear%%', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Rebuild\rebuild();

		$this->assertGreaterThanOrEqual( time() + Scheduler\DUPLICATE_WINDOW, wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A build whose descriptions do not show the date schedules nothing more.
	 *
	 * @return void
	 */
	public function test_build_without_clock_variables_schedules_nothing(): void {
		$this->ticked_post( 'Best of the year', [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Rebuild\rebuild();

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A date variable on a post the build did not list schedules nothing more.
	 *
	 * @return void
	 */
	public function test_build_with_clock_variables_on_an_unlisted_post_schedules_nothing(): void {
		$this->post_with_description( 'Best of %%currentyear%%', [ 'post_type' => 'page' ], false );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Rebuild\rebuild();

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * A date variable on a ticked post with the SEO plugin's data off schedules nothing more.
	 *
	 * @return void
	 */
	public function test_build_with_clock_variables_and_seo_data_off_schedules_nothing(): void {
		$this->ticked_post( 'Best of %%currentyear%%', [ 'post_type' => 'page' ] );
		$this->use_seo( false );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		Rebuild\rebuild();

		$this->assertFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * Asserts the next rebuild is at the coming midnight in the site's timezone, plus the site's share of the spread.
	 *
	 * @return void
	 */
	private function assert_midnight_scheduled(): void {
		$next = wp_next_scheduled( Scheduler\HOOK_REBUILD );

		$this->assertIsInt( $next );
		$this->assertSame( gmdate( 'H:i:s', get_current_blog_id() % Variable_Triggers\MIDNIGHT_SPREAD ), wp_date( 'H:i:s', $next ) );
		$this->assertGreaterThan( time(), $next );
		$this->assertLessThanOrEqual( time() + DAY_IN_SECONDS, $next );
	}

	/**
	 * Gives the site a fixed-offset timezone whose local time is now within a minute of the given time of day.
	 *
	 * Filters the timezone string because core truncates a fractional `gmt_offset` to the wrong minute.
	 *
	 * @param int $seconds_after_midnight Local time of day wanted, in seconds.
	 * @return void
	 */
	private function set_local_time( int $seconds_after_midnight ): void {
		$minutes = intdiv( $seconds_after_midnight - time() % DAY_IN_SECONDS, MINUTE_IN_SECONDS );
		$minutes = ( ( $minutes % 1440 ) + 1440 ) % 1440;
		$minutes = $minutes > 720 ? $minutes - 1440 : $minutes;
		$zone    = sprintf( '%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv( abs( $minutes ), 60 ), abs( $minutes ) % 60 );

		add_filter( 'pre_option_timezone_string', fn (): string => $zone );
	}

	/**
	 * Turns the SEO plugin's data on or off for this plugin.
	 *
	 * @param bool $seo Whether the data is used.
	 * @return void
	 */
	private function use_seo( bool $seo ): void {
		if ( ! $seo ) {
			add_filter( 'llms_txt_use_yoast', '__return_false' );
		}
	}

	/**
	 * Creates a published, ticked post with an SEO description.
	 *
	 * @param string $description SEO description.
	 * @param array  $args        Post fields overriding the factory defaults.
	 * @return int Post ID.
	 */
	private function ticked_post( string $description, array $args = [] ): int {
		return $this->post_with_description( $description, $args, true );
	}

	/**
	 * Creates a post with an SEO description.
	 *
	 * @param string $description SEO description.
	 * @param array  $args        Post fields overriding the factory defaults.
	 * @param bool   $ticked      Whether to tick it.
	 * @return int Post ID.
	 */
	private function post_with_description( string $description, array $args, bool $ticked ): int {
		$post_id = self::factory()->post->create( $args );
		update_post_meta( $post_id, Yoast\META_DESCRIPTION, $description );

		if ( $ticked ) {
			update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );
		}

		return $post_id;
	}
}
