<?php
/**
 * Reads Yoast SEO's indexing settings and post data, and warns when Yoast SEO's own llms.txt is on.
 *
 * Functions that read Yoast SEO data assume the caller checked `is_active()`. The warning
 * checks only that Yoast SEO is loaded: see `warn_about_own_llms_txt()`.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Yoast;

use LlmsTxt\Settings;
use WPSEO_Options;
use WPSEO_Sitemaps_Router;
use WP_Post;

defined( 'ABSPATH' ) || exit;

const META_NOINDEX     = '_yoast_wpseo_meta-robots-noindex';
const META_CORNERSTONE = '_yoast_wpseo_is_cornerstone';
const META_DESCRIPTION = '_yoast_wpseo_metadesc';

/**
 * Yoast SEO post meta that changes a ticked post's entry or whether it is listed. Yoast SEO's bulk editor writes it without saving the post.
 */
const POST_META_KEYS = [ META_DESCRIPTION, META_NOINDEX, META_CORNERSTONE ];

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'admin_notices', __NAMESPACE__ . '\\warn_about_own_llms_txt' );
}

/**
 * Whether Yoast SEO is loaded and the `llms_txt_use_yoast` filter allows its data to be used.
 *
 * @return bool
 */
function is_active(): bool {
	return defined( 'WPSEO_VERSION' ) && (bool) apply_filters( 'llms_txt_use_yoast', true );
}

/**
 * Whether Yoast SEO lets search engines index a post type.
 *
 * @param string $post_type Post type name.
 * @return bool
 */
function is_post_type_indexable( string $post_type ): bool {
	return ! WPSEO_Options::get( 'disable-' . $post_type, false )
		&& WPSEO_Options::get( 'noindex-' . $post_type, false ) === false;
}

/**
 * Whether Yoast SEO lets search engines index a taxonomy's archives.
 *
 * @param string $taxonomy Taxonomy name.
 * @return bool
 */
function is_taxonomy_indexable( string $taxonomy ): bool {
	return ! WPSEO_Options::get( 'noindex-tax-' . $taxonomy, false );
}

/**
 * Whether cornerstone content is listed first and kept past the age cutoff: the site's setting and Yoast SEO's feature are both on.
 *
 * @return bool
 */
function cornerstone_enabled(): bool {
	return (bool) Settings\get( 'use_cornerstone' ) && cornerstone_feature_on();
}

/**
 * Whether Yoast SEO's own cornerstone content feature is on, whatever the site's setting.
 *
 * @return bool
 */
function cornerstone_feature_on(): bool {
	return (bool) WPSEO_Options::get( 'enable_cornerstone_content', false );
}

/**
 * Returns a meta_query clause matching posts Yoast SEO has not set to noindex.
 *
 * `'0'` means the post type's default, which is indexable for any type `is_post_type_indexable()` allowed.
 *
 * @return array
 */
function indexable_meta_clause(): array {
	return [
		'relation' => 'OR',
		[
			'key'     => META_NOINDEX,
			'compare' => 'NOT EXISTS',
		],
		[
			'key'     => META_NOINDEX,
			'value'   => '1',
			'compare' => '!=',
		],
	];
}

/**
 * Returns a meta_query clause matching Yoast SEO cornerstone content.
 *
 * @return array
 */
function cornerstone_meta_clause(): array {
	return [
		'key'   => META_CORNERSTONE,
		'value' => '1',
	];
}

/**
 * Whether Yoast SEO has set this post to noindex.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function is_noindex( int $post_id ): bool {
	return get_post_meta( $post_id, META_NOINDEX, true ) === '1';
}

/**
 * Whether Yoast SEO marks this post as cornerstone content.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function is_cornerstone( int $post_id ): bool {
	return get_post_meta( $post_id, META_CORNERSTONE, true ) === '1';
}

/**
 * Returns a post's Yoast SEO meta description with its variables replaced, or an empty string when it has none.
 *
 * @param WP_Post $post Post.
 * @return string
 */
function post_description( WP_Post $post ): string {
	$description = (string) get_post_meta( $post->ID, META_DESCRIPTION, true );

	return $description === '' ? '' : (string) wpseo_replace_vars( $description, $post );
}

/**
 * Returns Yoast SEO's sitemap index URL, or null when its XML sitemaps are off.
 *
 * @return string|null
 */
function sitemap_url(): ?string {
	return WPSEO_Options::get( 'enable_xml_sitemap', false ) ? WPSEO_Sitemaps_Router::get_base_url( 'sitemap_index.xml' ) : null;
}

/**
 * Warns site admins that Yoast SEO's own llms.txt file is served in place of this plugin's.
 *
 * Yoast SEO writes a physical file, which the web server answers before WordPress runs.
 * That happens whether or not `llms_txt_use_yoast` lets this plugin read Yoast SEO data,
 * so the check is for Yoast SEO being loaded, not `is_active()`. Yoast SEO switches the
 * feature off on multisite, so the warning is single-site only.
 *
 * @return void
 */
function warn_about_own_llms_txt(): void {
	if ( is_multisite() || ! defined( 'WPSEO_VERSION' ) || ! current_user_can( 'manage_options' ) || ! WPSEO_Options::get( 'enable_llms_txt', false ) ) {
		return;
	}

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( "Yoast SEO's llms.txt feature is on, so visitors get Yoast SEO's file instead of this plugin's. Turn off the llms.txt feature in Yoast SEO's settings.", 'llms-txt' )
	);
}
