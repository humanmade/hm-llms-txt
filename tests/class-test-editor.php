<?php
/**
 * Editor tests: who can read the include tick over REST.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Editor;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Include meta REST exposure tests.
 */
class Test_Editor extends WP_UnitTestCase {

	/**
	 * Registers the include meta.
	 *
	 * The base test case unregisters every meta key after each test, so the registration
	 * `init` made is gone for every test but the first.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Editor\register_include_meta();
	}

	/**
	 * A visitor reading a ticked post over REST does not see the tick.
	 *
	 * @return void
	 */
	public function test_tick_is_hidden_from_public_reads(): void {
		$post_id = $this->ticked_post();
		wp_set_current_user( 0 );

		$meta = $this->read_meta( $post_id, 'view' );

		$this->assertArrayNotHasKey( LlmsTxt\META_INCLUDE, $meta );
	}

	/**
	 * An editor loading a ticked post as the block editor does still reads the tick.
	 *
	 * @return void
	 */
	public function test_tick_is_readable_in_edit_context(): void {
		$post_id = $this->ticked_post();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$meta = $this->read_meta( $post_id, 'edit' );

		$this->assertTrue( $meta[ LlmsTxt\META_INCLUDE ] ?? null );
	}

	/**
	 * Creates a published, ticked post.
	 *
	 * @return int Post ID.
	 */
	private function ticked_post(): int {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		return $post_id;
	}

	/**
	 * Returns the `meta` object of a post's REST response.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $context `view` or `edit`.
	 * @return array
	 */
	private function read_meta( int $post_id, string $context ): array {
		$request = new WP_REST_Request( 'GET', "/wp/v2/posts/$post_id" );
		$request->set_param( 'context', $context );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		return $response->get_data()['meta'];
	}
}
