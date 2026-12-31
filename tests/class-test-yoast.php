<?php
/**
 * Selection tests with Yoast SEO active: cornerstone ordering and noindex exclusion.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Settings;
use LlmsTxt\Yoast;
use WPSEO_Options;
use WP_UnitTestCase;

/**
 * Yoast SEO selection tests.
 */
class Test_Yoast extends WP_UnitTestCase {

	use Helpers;

	/**
	 * Clears Yoast SEO's static option cache; the database changes roll back on their own.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		WPSEO_Options::clear_cache();
		parent::tear_down();
	}

	/**
	 * Cornerstone content comes first and skips the age cutoff, and recent posts fill the cap.
	 *
	 * The newest post is also cornerstone, so filling with the five newest posts and then
	 * dropping cornerstone duplicates would leave only four recent ones.
	 *
	 * @return void
	 */
	public function test_cornerstone_first_then_recent_up_to_the_cap(): void {
		update_option( Settings\OPTION, [ 'use_cornerstone' => true ] );
		$old_cornerstone = $this->ticked_post( '-13 months', true );
		$new_cornerstone = $this->ticked_post( '-1 day', true );
		$recent          = [];

		for ( $days = 2; $days <= 7; $days++ ) {
			$recent[] = $this->ticked_post( "-$days days" );
		}

		$this->assertSame(
			array_merge( [ $new_cornerstone, $old_cornerstone ], array_slice( $recent, 0, 3 ) ),
			$this->selected_ids( 'post' )
		);
	}

	/**
	 * Cornerstone content is capped on a hierarchical type as on any other.
	 *
	 * @return void
	 */
	public function test_cornerstone_is_capped_on_pages_too(): void {
		update_option( Settings\OPTION, [ 'use_cornerstone' => true ] );

		for ( $days = 1; $days <= 7; $days++ ) {
			$this->ticked_post( "-$days days", true, 'page' );
			$this->ticked_post( "-$days days", true );
		}

		$this->assertCount( 5, $this->selected_ids( 'page' ) );
		$this->assertCount( 5, $this->selected_ids( 'post' ) );
	}

	/**
	 * With the site's cornerstone setting at its default, off, cornerstone content is ordered and aged like any other post.
	 *
	 * @return void
	 */
	public function test_cornerstone_is_ignored_until_the_site_turns_it_on(): void {
		$old_cornerstone = $this->ticked_post( '-13 months', true );
		$new_cornerstone = $this->ticked_post( '-3 days', true );
		$recent          = $this->ticked_post( '-1 day' );

		$this->assertSame( [ $recent, $new_cornerstone ], $this->selected_ids( 'post' ) );
		$this->assertNotContains( $old_cornerstone, $this->selected_ids( 'post' ) );
	}

	/**
	 * A ticked post set to noindex is left out; post-type default and explicit index are kept.
	 *
	 * @return void
	 */
	public function test_noindex_posts_are_left_out(): void {
		$noindex = $this->ticked_post( '-1 day' );
		$default = $this->ticked_post( '-2 days' );
		$index   = $this->ticked_post( '-3 days' );
		update_post_meta( $noindex, Yoast\META_NOINDEX, '1' );
		update_post_meta( $default, Yoast\META_NOINDEX, '0' );
		update_post_meta( $index, Yoast\META_NOINDEX, '2' );

		$this->assertSame( [ $default, $index ], $this->selected_ids( 'post' ) );
	}

	/**
	 * A post type Yoast SEO keeps out of search gets no checkbox and no section.
	 *
	 * @return void
	 */
	public function test_noindex_post_type_is_dropped(): void {
		$this->assertContains( 'post', Collector\post_types() );

		WPSEO_Options::set( 'noindex-post', true );

		$this->assertNotContains( 'post', Collector\post_types() );
	}

	/**
	 * Creates a published, ticked post dated relative to now.
	 *
	 * @param string $age         strtotime() offset for the post date, such as `-2 days`.
	 * @param bool   $cornerstone Whether Yoast SEO marks it as cornerstone content.
	 * @param string $post_type   Post type name.
	 * @return int Post ID.
	 */
	private function ticked_post( string $age, bool $cornerstone = false, string $post_type = 'post' ): int {
		$post_id = self::factory()->post->create( [
			'post_type' => $post_type,
			'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( $age ) ),
		] );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		if ( $cornerstone ) {
			update_post_meta( $post_id, Yoast\META_CORNERSTONE, '1' );
		}

		return $post_id;
	}
}
