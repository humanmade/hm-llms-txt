<?php
/**
 * Scheduling tests: content changes must reach the file, without rebuilding during the request.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Storage;
use LlmsTxt\Yoast;
use WP_UnitTestCase;

/**
 * Rebuild scheduling tests.
 */
class Test_Scheduler extends WP_UnitTestCase {

	use Helpers;

	/**
	 * Starts each test with no rebuild pending.
	 *
	 * The SEO plugin writes its options the first time it loads into the fresh test site,
	 * which schedules a rebuild before any test's transaction begins, so rollback keeps it.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Removes the post type a test registers; the base test case leaves it registered.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( post_type_exists( 'llms_product' ) ) {
			unregister_post_type( 'llms_product' );
		}

		parent::tear_down();
	}

	/**
	 * Ticking a published post schedules a rebuild, as Bulk Edit does without a status change.
	 *
	 * @return void
	 */
	public function test_ticking_schedules_a_rebuild(): void {
		$post_id = self::factory()->post->create();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * A listed taxonomy's post counts changed by an unlisted post type schedule a rebuild.
	 *
	 * The top terms are ranked by count, and the unlisted type's own saves trigger nothing.
	 *
	 * @return void
	 */
	public function test_term_count_change_from_an_unlisted_type_schedules_a_rebuild(): void {
		register_post_type( 'llms_product', [
			'public'     => true,
			'taxonomies' => [ 'category' ],
		] );
		$category = self::factory()->category->create();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		self::factory()->post->create( [
			'post_type'     => 'llms_product',
			'post_category' => [ $category ],
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Changing the site name schedules a rebuild while no header is saved, since the default header shows it.
	 *
	 * @return void
	 */
	public function test_site_name_change_schedules_a_rebuild_while_the_header_is_unsaved(): void {
		update_option( 'blogname', 'Renamed' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Changing the site name schedules nothing once a header is saved, since the file no longer shows it.
	 *
	 * @return void
	 */
	public function test_site_name_change_schedules_nothing_once_a_header_is_saved(): void {
		update_option( Settings\OPTION, [ 'template' => "# Our own header\n" ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'blogname', 'Renamed' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Changing the tagline schedules nothing, since the file does not show it.
	 *
	 * @return void
	 */
	public function test_tagline_change_schedules_nothing(): void {
		update_option( 'blogdescription', 'A new tagline' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Updating a ticked post schedules one rebuild, and a second update leaves it at one.
	 *
	 * Nothing is built during the request, and the event's arguments stay the same so the
	 * scheduler's duplicate check can drop the second event.
	 *
	 * @return void
	 */
	public function test_updates_schedule_one_rebuild_and_build_nothing_now(): void {
		$post_id = $this->ticked_post();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $post_id,
			'post_title' => 'Edited',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
		$this->assertSame( '', Storage\get() );

		wp_update_post( [
			'ID'         => $post_id,
			'post_title' => 'Edited again',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * A change behind a rebuild that is due or running schedules a follow-up past the duplicate window.
	 *
	 * Cavalcade's duplicate check matches a running job by its past timestamp, as core matches an overdue one.
	 *
	 * @return void
	 */
	public function test_change_behind_a_due_rebuild_schedules_a_follow_up(): void {
		wp_schedule_single_event( time() - 60, Scheduler\HOOK_REBUILD );

		Scheduler\schedule();

		$timestamps = array_keys( array_filter( _get_cron_array(), fn ( array $hooks ): bool => isset( $hooks[ Scheduler\HOOK_REBUILD ] ) ) );

		$this->assertSame( 2, $this->pending_rebuilds() );
		$this->assertGreaterThan( time() + Scheduler\DUPLICATE_WINDOW, max( $timestamps ) );
	}

	/**
	 * A long rebuild delay keeps one rebuild per burst: its window already starts after any running rebuild.
	 *
	 * @return void
	 */
	public function test_long_delay_schedules_no_follow_up(): void {
		add_filter( 'llms_txt_rebuild_delay', fn (): int => HOUR_IN_SECONDS );

		Scheduler\schedule();
		Scheduler\schedule();

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Trashing a published post schedules a rebuild, so it leaves the file.
	 *
	 * @return void
	 */
	public function test_unpublishing_schedules_a_rebuild(): void {
		$post_id = $this->ticked_post();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_trash_post( $post_id );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Saving a draft does not schedule a rebuild through its status.
	 *
	 * A page, because a categorised post's save also recounts its terms, which schedules on its own.
	 *
	 * @return void
	 */
	public function test_draft_saves_do_not_schedule(): void {
		$post_id = self::factory()->post->create( [
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );

		wp_update_post( [
			'ID'         => $post_id,
			'post_title' => 'Edited draft',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Updating a published post nobody ticked schedules nothing, because the post is not in the file.
	 *
	 * @return void
	 */
	public function test_updating_an_unticked_post_does_not_schedule(): void {
		$post_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $post_id,
			'post_title' => 'Edited',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Making a ticked page the static front page schedules a rebuild, since its URL becomes the home URL.
	 *
	 * @return void
	 */
	public function test_ticked_page_becoming_the_front_page_schedules_a_rebuild(): void {
		$post_id = $this->ticked_post();
		update_option( 'show_on_front', 'page' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'page_on_front', $post_id );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Replacing a ticked front page with an unticked one schedules a rebuild, since the ticked page gets its own URL back.
	 *
	 * @return void
	 */
	public function test_ticked_page_ceasing_to_be_the_front_page_schedules_a_rebuild(): void {
		$ticked_id = $this->ticked_post();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $ticked_id );
		$unticked_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'page_on_front', $unticked_id );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Making an unticked page the static front page schedules nothing.
	 *
	 * @return void
	 */
	public function test_unticked_page_becoming_the_front_page_schedules_nothing(): void {
		$post_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( 'show_on_front', 'page' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'page_on_front', $post_id );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Choosing a page in `page_on_front` while the site shows its latest posts schedules nothing: no URL changes.
	 *
	 * @return void
	 */
	public function test_front_page_choice_while_showing_posts_schedules_nothing(): void {
		$post_id = $this->ticked_post();
		update_option( 'show_on_front', 'posts' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'page_on_front', $post_id );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Switching the home page between latest posts and a ticked static page schedules a rebuild.
	 *
	 * @return void
	 */
	public function test_switching_to_a_ticked_static_front_page_schedules_a_rebuild(): void {
		$post_id = $this->ticked_post();
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', $post_id );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'show_on_front', 'page' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Switching the home page from a ticked static page back to latest posts schedules a rebuild, since the page gets its own URL back.
	 *
	 * @return void
	 */
	public function test_switching_away_from_a_ticked_static_front_page_schedules_a_rebuild(): void {
		$post_id = $this->ticked_post();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $post_id );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'show_on_front', 'posts' );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * A ticked page of a type that is not listed schedules nothing when it becomes the front page.
	 *
	 * @return void
	 */
	public function test_ticked_front_page_of_an_unlisted_type_schedules_nothing(): void {
		add_filter( 'llms_txt_post_types', fn (): array => [ 'post' ] );
		$post_id = $this->ticked_post();
		update_option( 'show_on_front', 'page' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'page_on_front', $post_id );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Switching the home page to an unticked static page schedules nothing.
	 *
	 * @return void
	 */
	public function test_switching_to_an_unticked_static_front_page_schedules_nothing(): void {
		$post_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', $post_id );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'show_on_front', 'page' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Renaming an unticked parent page schedules a rebuild: its ticked child's URL is built from the parent's slug.
	 *
	 * @return void
	 */
	public function test_renaming_the_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page( [ 'post_name' => 'about' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'        => $parent_id,
			'post_name' => 'company',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Permanently deleting the parent of a ticked page schedules a rebuild: core moves the child up a level, changing its URL.
	 *
	 * @return void
	 */
	public function test_deleting_the_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page();
		wp_trash_post( $parent_id );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_delete_post( $parent_id, true );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Restoring a parent from the trash schedules a rebuild: its slug loses `__trashed`, changing its ticked child's URL.
	 *
	 * @return void
	 */
	public function test_restoring_the_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page();
		wp_trash_post( $parent_id );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_untrash_post( $parent_id );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a draft parent schedules a rebuild: a child's URL uses its parent's slug whatever the parent's status.
	 *
	 * @return void
	 */
	public function test_renaming_a_draft_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page( [
			'post_status' => 'draft',
			'post_name'   => 'about',
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'        => $parent_id,
			'post_name' => 'company',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Editing a draft parent's content schedules nothing: no published URL changes.
	 *
	 * @return void
	 */
	public function test_editing_a_draft_parents_content_does_not_schedule(): void {
		$parent_id = $this->parent_of_a_ticked_page( [ 'post_status' => 'draft' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'           => $parent_id,
			'post_content' => 'Edited.',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Editing an unticked published parent's title schedules nothing: its children's URLs use its slug, not its title.
	 *
	 * @return void
	 */
	public function test_editing_a_published_parents_title_does_not_schedule(): void {
		$parent_id = $this->parent_of_a_ticked_page();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'         => $parent_id,
			'post_title' => 'Edited',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Moving a parent under another page schedules a rebuild: its ticked child's URL gains a segment.
	 *
	 * @return void
	 */
	public function test_moving_a_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page();
		$new_top   = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'          => $parent_id,
			'post_parent' => $new_top,
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Trashing an unticked parent schedules a rebuild: its slug gains `__trashed`, changing its ticked child's URL.
	 *
	 * @return void
	 */
	public function test_trashing_an_unticked_parent_of_a_ticked_page_schedules_a_rebuild(): void {
		$parent_id = $this->parent_of_a_ticked_page();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_trash_post( $parent_id );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Renaming a page above an unpublished middle page schedules a rebuild: the published page below uses both slugs.
	 *
	 * @return void
	 */
	public function test_renaming_a_page_above_an_unpublished_middle_page_schedules_a_rebuild(): void {
		$middle_id = $this->parent_of_a_ticked_page( [ 'post_status' => 'draft' ] );
		$top_id    = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_update_post( [
			'ID'          => $middle_id,
			'post_parent' => $top_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'        => $top_id,
			'post_name' => 'renamed',
		] );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Deleting a page above an unpublished middle page schedules a rebuild: core moves the middle page up a level.
	 *
	 * @return void
	 */
	public function test_deleting_a_page_above_an_unpublished_middle_page_schedules_a_rebuild(): void {
		$middle_id = $this->parent_of_a_ticked_page( [ 'post_status' => 'draft' ] );
		$top_id    = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_update_post( [
			'ID'          => $middle_id,
			'post_parent' => $top_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_delete_post( $top_id, true );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Saving a draft parent whose only child is a draft schedules nothing: no published URL contains its slug.
	 *
	 * @return void
	 */
	public function test_saving_a_draft_parent_of_draft_pages_does_not_schedule(): void {
		$parent_id = self::factory()->post->create( [
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );
		self::factory()->post->create( [
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_parent' => $parent_id,
		] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		wp_update_post( [
			'ID'        => $parent_id,
			'post_name' => 'renamed',
		] );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Unticking a published post schedules a rebuild, though its status does not change.
	 *
	 * @return void
	 */
	public function test_unticking_schedules_a_rebuild(): void {
		$post_id = $this->ticked_post();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		delete_post_meta( $post_id, LlmsTxt\META_INCLUDE );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * SEO meta written to a ticked post without a save schedules a rebuild, as the SEO plugin's bulk editor writes it.
	 *
	 * @dataProvider seo_meta_provider
	 *
	 * @param string $meta_key SEO meta key.
	 * @param string $value    Value to write.
	 * @return void
	 */
	public function test_seo_meta_on_a_ticked_post_schedules_a_rebuild( string $meta_key, string $value ): void {
		$post_id = $this->ticked_post();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, $meta_key, $value );

		$this->assertSame( 1, $this->pending_rebuilds() );
	}

	/**
	 * Returns each SEO meta key the file reads, with a non-default value.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function seo_meta_provider(): array {
		return [
			'description' => [ Yoast\META_DESCRIPTION, 'A new description.' ],
			'noindex'     => [ Yoast\META_NOINDEX, '1' ],
			'cornerstone' => [ Yoast\META_CORNERSTONE, '1' ],
		];
	}

	/**
	 * SEO meta on an unticked post schedules nothing, because the post is not in the file.
	 *
	 * @return void
	 */
	public function test_seo_meta_on_an_unticked_post_does_not_schedule(): void {
		$post_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_post_meta( $post_id, Yoast\META_DESCRIPTION, 'A new description.' );

		$this->assertSame( 0, $this->pending_rebuilds() );
	}

	/**
	 * Creates a published page with the include meta ticked.
	 *
	 * A page, because a categorised post's save also recounts its terms, which would schedule
	 * a rebuild whatever the status rules say.
	 *
	 * @return int Post ID.
	 */
	private function ticked_post(): int {
		$post_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		return $post_id;
	}

	/**
	 * Creates a page with a published, ticked child page.
	 *
	 * @param array $args Parent page fields overriding the factory defaults.
	 * @return int Parent page ID.
	 */
	private function parent_of_a_ticked_page( array $args = [] ): int {
		$parent_id = self::factory()->post->create( $args + [ 'post_type' => 'page' ] );
		$child_id  = self::factory()->post->create( [
			'post_type'   => 'page',
			'post_parent' => $parent_id,
		] );
		update_post_meta( $child_id, LlmsTxt\META_INCLUDE, '1' );

		return $parent_id;
	}
}
