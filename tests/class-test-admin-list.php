<?php
/**
 * Post list tests: the column and filter tell the truth, and Bulk Edit writes only what it should.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Admin_List;
use LlmsTxt\Bulk_Edit;
use LlmsTxt\Editor;
use LlmsTxt\Listing_Status;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Storage;
use LlmsTxt\Yoast;
use WP_Query;
use WP_UnitTestCase;

/**
 * Post list tests.
 */
class Test_Admin_List extends WP_UnitTestCase {

	/**
	 * Loads the admin screen and bulk-edit functions, which a front-end test run does not.
	 *
	 * @return void
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
	}

	/**
	 * Registers the checkbox meta the base class unregisters, and starts with no rebuild pending.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Editor\register_include_meta();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Leaves the list screen and its filter.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET[ Admin_List\FILTER_FIELD ] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * After a rebuild, the listed IDs are exactly the posts in the file, so a ticked post over the cap is absent.
	 *
	 * @return void
	 */
	public function test_listed_ids_are_the_posts_in_the_file(): void {
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		add_filter( 'llms_txt_posts_per_type', fn (): int => 2 );
		[ $over_cap, $second, $first ] = $this->ticked_pages( 3 );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertEqualsCanonicalizing( [ $first, $second ], Storage\listed_ids() );
		$this->assertStringContainsString( get_permalink( $first ), Storage\get() );
		$this->assertStringNotContainsString( get_permalink( $over_cap ), Storage\get() );
		$this->assertArrayNotHasKey( Storage\LISTED_OPTION, wp_load_alloptions() );

		add_filter( 'llms_txt_sections', fn ( array $sections ): array => $this->without_post( $sections, $first ) );
		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( [ $second ], Storage\listed_ids(), 'A post a filter removed from the file is still listed.' );
	}

	/**
	 * The column says whether a ticked post is listed, and when it is not, why.
	 *
	 * @return void
	 */
	public function test_column_says_why_a_ticked_post_is_not_listed(): void {
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		add_filter( 'llms_txt_posts_per_type', fn (): int => 1 );
		[ $over_cap, $listed ] = $this->ticked_pages( 2 );
		$draft                 = $this->ticked_pages( 1, [ 'post_status' => 'draft' ] )[0];
		$protected             = $this->ticked_pages( 1, [ 'post_password' => 'secret' ] )[0];
		$old                   = self::factory()->post->create( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 years' ) ) ] );
		update_post_meta( $old, LlmsTxt\META_INCLUDE, '1' );
		$unticked = self::factory()->post->create();

		$this->assertSame( $this->status( Listing_Status\STATE_WAITING, 'Waiting for the first build' ), Listing_Status\status( get_post( $listed ) ) );

		do_action( Scheduler\HOOK_REBUILD );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		$this->assertSame( $this->status( Listing_Status\STATE_LISTED, 'Listed' ), Listing_Status\status( get_post( $listed ) ) );
		$this->assertSame( $this->status( Listing_Status\STATE_TICKED, '' ), Listing_Status\status( get_post( $over_cap ) ) );
		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'Not published' ), Listing_Status\status( get_post( $draft ) ) );
		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'Password protected' ), Listing_Status\status( get_post( $protected ) ) );
		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'Published more than 1 year ago' ), Listing_Status\status( get_post( $old ) ) );
		$this->assertNull( Listing_Status\status( get_post( $unticked ) ) );

		add_filter( 'llms_txt_enabled', '__return_false' );

		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'llms.txt is off for this site' ), Listing_Status\status( get_post( $listed ) ) );
	}

	/**
	 * The column shows the ticked icon, then the state's icon and text when there is one, with the icons hidden from screen readers.
	 *
	 * @return void
	 */
	public function test_column_shows_icons_for_ticked_and_state(): void {
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		add_filter( 'llms_txt_posts_per_type', fn (): int => 1 );
		[ $draft ]             = $this->ticked_pages( 1, [ 'post_status' => 'draft' ] );
		[ $over_cap, $listed ] = $this->ticked_pages( 2 );
		do_action( Scheduler\HOOK_REBUILD );

		ob_start();
		Admin_List\render_column( Admin_List\COLUMN, $draft );

		$this->assertSame(
			'<span aria-hidden="true">☑️ 🚫</span> <span class="screen-reader-text">Ticked:</span>Not published',
			ob_get_clean()
		);

		ob_start();
		Admin_List\render_column( Admin_List\COLUMN, $over_cap );

		$this->assertSame( '<span aria-hidden="true">☑️</span><span class="screen-reader-text">Ticked</span>', ob_get_clean() );

		ob_start();
		Admin_List\render_column( Admin_List\COLUMN, $listed );

		$this->assertSame( '<span aria-hidden="true">✅</span> Listed', ob_get_clean(), 'A listed post shows more than one check.' );
	}

	/**
	 * With the SEO plugin active, the column names noindex as the reason, and cornerstone content is never too old.
	 *
	 * @return void
	 */
	public function test_column_names_noindex_and_exempts_cornerstone_from_the_age_limit(): void {
		update_option( Settings\OPTION, [ 'use_cornerstone' => true ] );
		$noindex        = self::factory()->post->create();
		$old_cornerstone = self::factory()->post->create( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 years' ) ) ] );
		update_post_meta( $noindex, LlmsTxt\META_INCLUDE, '1' );
		update_post_meta( $noindex, Yoast\META_NOINDEX, '1' );
		update_post_meta( $old_cornerstone, LlmsTxt\META_INCLUDE, '1' );
		update_post_meta( $old_cornerstone, Yoast\META_CORNERSTONE, '1' );
		Storage\save_listed_ids( [] );

		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'Set to noindex in Yoast SEO' ), Listing_Status\status( get_post( $noindex ) ) );
		$this->assertSame( Listing_Status\STATE_TICKED, Listing_Status\status( get_post( $old_cornerstone ) )['state'] );
	}

	/**
	 * With the site's cornerstone setting off, the column names old cornerstone content as too old.
	 *
	 * @return void
	 */
	public function test_column_ages_out_cornerstone_while_the_setting_is_off(): void {
		$old_cornerstone = self::factory()->post->create( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 years' ) ) ] );
		update_post_meta( $old_cornerstone, LlmsTxt\META_INCLUDE, '1' );
		update_post_meta( $old_cornerstone, Yoast\META_CORNERSTONE, '1' );
		Storage\save_listed_ids( [] );

		$this->assertSame( $this->status( Listing_Status\STATE_LEFT_OUT, 'Published more than 1 year ago' ), Listing_Status\status( get_post( $old_cornerstone ) ) );
	}

	/**
	 * Returns the status array `Listing_Status\status()` gives for a state and its text.
	 *
	 * @param string $state A `Listing_Status\STATE_*` constant.
	 * @param string $text  Text shown after the icons.
	 * @return array{state: string, text: string}
	 */
	private function status( string $state, string $text ): array {
		return [
			'state' => $state,
			'text'  => $text,
		];
	}

	/**
	 * The list filter shows only listed posts, or only ticked posts the last build left out, and nothing listed before a build.
	 *
	 * @return void
	 */
	public function test_list_filter_matches_the_column(): void {
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		add_filter( 'llms_txt_posts_per_type', fn (): int => 1 );
		[ $over_cap, $listed ] = $this->ticked_pages( 2 );
		self::factory()->post->create( [ 'post_type' => 'page' ] );
		set_current_screen( 'edit-page' );

		$this->assertSame( [], $this->list_pages( 'listed' ), 'Posts were listed before any build.' );

		do_action( Scheduler\HOOK_REBUILD );

		$this->assertSame( [ $listed ], $this->list_pages( 'listed' ) );
		$this->assertSame( [ $over_cap ], $this->list_pages( 'unlisted' ) );

		add_action( 'pre_get_posts', fn ( WP_Query $query ) => $query->set( 'post__in', [ $over_cap ] ), 5 );

		$this->assertSame( [], $this->list_pages( 'listed' ), 'The filter widened a list another plugin had narrowed.' );

		remove_all_actions( 'pre_get_posts', 5 );
		add_action( 'pre_get_posts', fn ( WP_Query $query ) => $query->set( 'post__not_in', [ $over_cap ] ), 5 );

		$this->assertSame( [], $this->list_pages( 'unlisted' ), 'The filter brought back a post another plugin had hidden.' );

		remove_all_actions( 'pre_get_posts', 5 );
		delete_post_meta( $listed, LlmsTxt\META_INCLUDE );

		$this->assertSame( [], $this->list_pages( 'listed' ), 'An unticked post is listed while the column shows a dash.' );

		update_post_meta( $listed, LlmsTxt\META_INCLUDE, '1' );
		add_filter( 'llms_txt_enabled', '__return_false' );

		$this->assertSame( [], $this->list_pages( 'listed' ), 'A site with llms.txt off still lists posts.' );
	}

	/**
	 * Only the list of a post type with the checkbox gets the column, filter and Bulk Edit field, and the column sits before the date.
	 *
	 * @return void
	 */
	public function test_list_screen_gets_the_column_filter_and_bulk_field(): void {
		set_current_screen( 'edit-attachment' );

		$this->assertFalse( has_action( 'pre_get_posts', 'LlmsTxt\\Admin_List\\filter_list' ), 'A list without the checkbox is filtered.' );

		set_current_screen( 'edit-page' );
		$_GET[ Admin_List\FILTER_FIELD ] = 'unlisted';

		ob_start();
		Admin_List\render_filter( 'page', 'bottom' );
		Bulk_Edit\render( 'title' );
		$elsewhere = ob_get_clean();
		ob_start();
		Admin_List\render_filter( 'page', 'top' );
		Bulk_Edit\render( Admin_List\COLUMN );
		$html = (string) ob_get_clean();

		$this->assertNotFalse( has_action( 'pre_get_posts', 'LlmsTxt\\Admin_List\\filter_list' ) );
		$this->assertNotFalse( has_action( 'bulk_edit_custom_box', 'LlmsTxt\\Bulk_Edit\\render' ) );
		$this->assertSame( [ 'cb', 'title', Admin_List\COLUMN, 'date' ], array_keys( Admin_List\add_column( [
			'cb'    => '',
			'title' => '',
			'date'  => '',
		] ) ) );
		$this->assertSame( '', $elsewhere );
		$this->assertMatchesRegularExpression( '/value="unlisted"\s+selected=\'selected\'/', $html );
		$this->assertStringContainsString( 'name="' . Bulk_Edit\FIELD . '"', $html );
	}

	/**
	 * Bulk Edit ticks only posts the user can edit and that are not noindex, "No change" leaves ticks alone, and "Exclude" unticks.
	 *
	 * @return void
	 */
	public function test_bulk_edit_ticks_only_posts_the_user_can_edit(): void {
		$author   = self::factory()->user->create( [ 'role' => 'author' ] );
		$own      = self::factory()->post->create( [ 'post_author' => $author ] );
		$noindex  = self::factory()->post->create( [ 'post_author' => $author ] );
		$others   = self::factory()->post->create( [ 'post_author' => self::factory()->user->create( [ 'role' => 'editor' ] ) ] );
		$post_ids = [ $own, $noindex, $others ];
		update_post_meta( $noindex, Yoast\META_NOINDEX, '1' );
		wp_set_current_user( $author );

		$this->bulk_edit( $post_ids, '' );

		$this->assertSame( [], $this->ticked( $post_ids ), '"No change" ticked a post.' );

		$this->bulk_edit( $post_ids, '1' );

		$this->assertSame( [ $own ], $this->ticked( $post_ids ) );

		$this->bulk_edit( $post_ids, '' );

		$this->assertSame( [ $own ], $this->ticked( $post_ids ), '"No change" unticked a post.' );

		$this->bulk_edit( $post_ids, '0' );

		$this->assertSame( [], $this->ticked( $post_ids ) );
	}

	/**
	 * Creates ticked, published pages, oldest first.
	 *
	 * @param int   $count Number of pages.
	 * @param array $args  Extra post arguments.
	 * @return int[] Page IDs.
	 */
	private function ticked_pages( int $count, array $args = [] ): array {
		$ids = [];

		for ( $i = $count; $i > 0; $i-- ) {
			$id = self::factory()->post->create( $args + [
				'post_type'     => 'page',
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( "-$i hours" ) ),
			] );
			update_post_meta( $id, LlmsTxt\META_INCLUDE, '1' );
			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Removes a post's link from every list section.
	 *
	 * @param array[] $sections Sections.
	 * @param int     $post_id  Post ID.
	 * @return array[]
	 */
	private function without_post( array $sections, int $post_id ): array {
		foreach ( $sections as &$section ) {
			if ( isset( $section['links'] ) ) {
				$section['links'] = array_values( array_filter(
					$section['links'],
					fn ( array $link ): bool => ( $link['post_id'] ?? 0 ) !== $post_id
				) );
			}
		}

		return $sections;
	}

	/**
	 * Runs the page list's main query with the llms.txt filter set.
	 *
	 * @param string $status Filter value.
	 * @return int[] Page IDs.
	 */
	private function list_pages( string $status ): array {
		$_GET[ Admin_List\FILTER_FIELD ] = $status;
		$GLOBALS['wp_the_query']         = new WP_Query();
		$GLOBALS['wp_query']             = $GLOBALS['wp_the_query'];

		return array_map( 'intval', $GLOBALS['wp_the_query']->query( [
			'post_type'   => 'page',
			'post_status' => 'any',
			'fields'      => 'ids',
		] ) );
	}

	/**
	 * Submits the Bulk Edit form through core for the given posts.
	 *
	 * @param int[]  $post_ids Post IDs.
	 * @param string $choice   The llms.txt choice: '', '1' or '0'.
	 * @return void
	 */
	private function bulk_edit( array $post_ids, string $choice ): void {
		bulk_edit_posts( [
			'post_type'       => 'post',
			'post'            => $post_ids,
			'_status'         => '-1',
			Bulk_Edit\FIELD   => $choice,
		] );
	}

	/**
	 * Returns the ticked posts among the given IDs.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return int[]
	 */
	private function ticked( array $post_ids ): array {
		return array_values( array_filter(
			$post_ids,
			fn ( int $id ): bool => get_post_meta( $id, LlmsTxt\META_INCLUDE, true ) === '1'
		) );
	}
}
