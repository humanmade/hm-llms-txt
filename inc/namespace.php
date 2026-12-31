<?php
/**
 * Plugin bootstrap and values shared across modules.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt;

defined( 'ABSPATH' ) || exit;

/**
 * Post meta key holding an editor's "Include in llms.txt" tick.
 *
 * The leading underscore keeps it out of the classic Custom Fields box; it is written through REST.
 */
const META_INCLUDE = '_llms_txt_include';

/**
 * Registers every module's hooks.
 *
 * @return void
 */
function bootstrap(): void {
	Admin_List\bootstrap();
	Bulk_Edit\bootstrap();
	Editor\bootstrap();
	Lifecycle\bootstrap();
	Page_Cache\bootstrap();
	Rebuild\bootstrap();
	Routing\bootstrap();
	Settings\bootstrap();
	Settings_Page\bootstrap();
	Triggers\bootstrap();
	Variable_Triggers\bootstrap();
	Yoast\bootstrap();
}

/**
 * Whether the current site serves and rebuilds its llms.txt.
 *
 * Off when the setting is off, or when the site is not public and the `serve_when_private`
 * setting does not override that. A `blog_public` of 0 discourages search engines; privacy
 * plugins use negative values for members-only sites.
 *
 * @param int $blog_id Site ID, passed to the filter.
 * @return bool
 */
function is_enabled( int $blog_id ): bool {
	$enabled = (bool) Settings\get( 'enabled' );

	if ( $enabled && (int) get_option( 'blog_public' ) < 1 && ! Settings\get( 'serve_when_private' ) ) {
		$enabled = false;
	}

	return (bool) apply_filters( 'llms_txt_enabled', $enabled, $blog_id );
}
