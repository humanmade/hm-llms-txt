<?php
/**
 * Builds the list sections: the selected posts of each post type, the top terms of each taxonomy, and the sitemap.
 *
 * Titles, descriptions and term names have their tags stripped here, so the filters that
 * run before escaping receive plain text.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\List_Sections;

use LlmsTxt\Collector;
use LlmsTxt\Settings;
use LlmsTxt\Yoast;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the list section for a post type's selected posts.
 *
 * @param string $post_type Post type name.
 * @return array
 */
function post_type_section( string $post_type ): array {
	return [
		'type'    => 'list',
		'heading' => get_post_type_object( $post_type )->label,
		'links'   => array_map( post_link( ... ), Collector\posts( $post_type ) ),
	];
}

/**
 * Returns a post's link: title, permalink, description and post ID.
 *
 * @param WP_Post $post Post.
 * @return array{text: string, url: string, description: string, post_id: int}
 */
function post_link( WP_Post $post ): array {
	return [
		'text'        => wp_strip_all_tags( $post->post_title ),
		'url'         => (string) get_permalink( $post ),
		'description' => link_description( $post ),
		'post_id'     => $post->ID,
	];
}

/**
 * Returns a post's SEO meta description, falling back to its excerpt.
 *
 * @param WP_Post $post Post.
 * @return string
 */
function link_description( WP_Post $post ): string {
	$description = Yoast\is_active() ? Yoast\post_description( $post ) : '';

	if ( $description === '' ) {
		$description = $post->post_excerpt;
	}

	/**
	 * Filters a link's description before it is escaped.
	 *
	 * @param string $description Plain-text description; empty for none.
	 * @param int    $post_id     Post ID.
	 * @param string $post_type   Post type name.
	 */
	return (string) apply_filters( 'llms_txt_link_description', wp_strip_all_tags( $description ), $post->ID, $post->post_type );
}

/**
 * Returns the list section for a taxonomy's terms with the most posts.
 *
 * @param string $taxonomy Taxonomy name.
 * @return array
 */
function taxonomy_section( string $taxonomy ): array {
	$links = [];

	foreach ( Collector\terms( $taxonomy ) as $term ) {
		$url = get_term_link( $term );

		if ( is_string( $url ) ) {
			$links[] = term_link( $term, $url );
		}
	}

	return [
		'type'    => 'list',
		'heading' => get_taxonomy( $taxonomy )->label,
		'links'   => $links,
	];
}

/**
 * Returns a term's link.
 *
 * @param WP_Term $term Term.
 * @param string  $url  Term archive URL.
 * @return array{text: string, url: string, description: string}
 */
function term_link( WP_Term $term, string $url ): array {
	return [
		'text'        => wp_strip_all_tags( $term->name ),
		'url'         => $url,
		'description' => '',
	];
}

/**
 * Returns the sitemap index link: the SEO plugin's sitemap when it has one on, otherwise core's.
 *
 * @return array[] One link, or none when sitemaps are off or the site turned the Optional section off.
 */
function sitemap_links(): array {
	if ( ! Settings\get( 'show_sitemap' ) ) {
		return [];
	}

	$url = Yoast\is_active() ? Yoast\sitemap_url() : null;
	$url = $url ?? get_sitemap_url( 'index' );

	if ( ! is_string( $url ) ) {
		return [];
	}

	return [
		[
			'text'        => __( 'Sitemap index', 'llms-txt' ),
			'url'         => $url,
			'description' => '',
		],
	];
}
