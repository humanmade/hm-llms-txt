<?php
/**
 * Registers the "Include in llms.txt" post meta and loads the block editor checkbox that writes it.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Editor;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Yoast;

defined( 'ABSPATH' ) || exit;

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	// After init's default priority, so post types added through the filter are registered.
	add_action( 'init', __NAMESPACE__ . '\\register_include_meta', 20 );
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\enqueue_scripts' );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_noindex_field' );
}

/**
 * Exposes the post's saved noindex setting to the editor, so the checkbox can explain why a ticked post is not listed.
 *
 * @return void
 */
function register_noindex_field(): void {
	if ( ! Yoast\is_active() ) {
		return;
	}

	register_rest_field( Collector\post_types(), 'llms_txt_noindex', [
		'get_callback' => __NAMESPACE__ . '\\noindex_field_value',
		'schema'       => [
			'type'     => 'boolean',
			'context'  => [ 'edit' ],
			'readonly' => true,
		],
	] );
}

/**
 * Returns the `llms_txt_noindex` REST field for a post.
 *
 * @param array $post Post as prepared for the REST response.
 * @return bool
 */
function noindex_field_value( array $post ): bool {
	return Yoast\is_noindex( (int) $post['id'] );
}

/**
 * Loads the checkbox script in the post editor, for listed post types only.
 *
 * Skips it with a debug warning when `build/` is missing, as on a `main` checkout before `npm run build`.
 *
 * @return void
 */
function enqueue_scripts(): void {
	$screen = get_current_screen();

	if ( ! $screen || ! in_array( $screen->post_type, Collector\post_types(), true ) ) {
		return;
	}

	$asset_file = dirname( __DIR__ ) . '/build/editor.asset.php';

	if ( ! file_exists( $asset_file ) ) {
		wp_trigger_error( __FUNCTION__, __( 'build/editor.asset.php is missing. Run npm run build to compile the editor script.', 'llms-txt' ), E_USER_WARNING );
		return;
	}

	$asset = require $asset_file;

	wp_enqueue_script(
		'llms-txt-editor',
		plugins_url( 'build/editor.js', LlmsTxt\PLUGIN_FILE ),
		$asset['dependencies'],
		$asset['version'],
		true
	);
	wp_set_script_translations( 'llms-txt-editor', 'llms-txt' );
}

/**
 * Registers the include meta on every listed post type, writable through REST by anyone who can edit the post.
 *
 * @return void
 */
function register_include_meta(): void {
	foreach ( Collector\post_types() as $post_type ) {
		register_post_meta( $post_type, LlmsTxt\META_INCLUDE, [
			'type'          => 'boolean',
			'single'        => true,
			'default'       => false,
			// The block editor loads posts in edit context; nothing outside it needs the tick.
			'show_in_rest'  => [
				'schema' => [
					'context' => [ 'edit' ],
				],
			],
			// Core maps edit_post_meta to edit_post for the user and post before asking this;
			// returning true only waives the extra raw edit_post_meta cap a protected key needs.
			'auth_callback' => '__return_true',
		] );
	}
}
