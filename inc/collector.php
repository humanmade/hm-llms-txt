<?php
/**
 * Decides which post types, taxonomies, posts and terms the llms.txt file lists.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Collector;

use LlmsTxt;
use LlmsTxt\Settings;
use LlmsTxt\Yoast;
use WP_Query;
use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

const TERMS_PER_TAXONOMY = 5;

/**
 * Returns the post types that get the checkbox and a section, in section order.
 *
 * Types without `custom-fields` support are dropped: REST leaves the checkbox meta out of
 * their schema, so a tick would be discarded on save. When the SEO integration is
 * active, types the SEO plugin keeps out of search are dropped too.
 *
 * @return string[] Registered post type names.
 */
function post_types(): array {
	return listable_post_types( Settings\chosen_post_types() );
}

/**
 * Returns the given post types that can get a section, by the rules of `post_types()`.
 *
 * A theme can add `custom-fields` support for a type whose plugin is gone, so registration is
 * checked too.
 *
 * @param string[] $post_types Ticked post type names.
 * @return string[]
 */
function listable_post_types( array $post_types ): array {
	$use_yoast = Yoast\is_active();

	return array_values( array_filter(
		$post_types,
		fn ( $type ): bool => post_type_exists( $type )
			&& post_type_supports( $type, 'custom-fields' )
			&& ( ! $use_yoast || Yoast\is_post_type_indexable( $type ) )
	) );
}

/**
 * Returns the taxonomies that get a section: every public taxonomy of a public post type other than attachments, except post formats.
 *
 * The rule applies after the `llms_txt_taxonomies` filter too, so neither can list a taxonomy
 * of users, media or private post types; `llms_txt_taxonomy_post_types` changes which types count. When the SEO integration is active, taxonomies the SEO
 * plugin keeps out of search are dropped.
 *
 * @return string[] Registered taxonomy names.
 */
function taxonomies(): array {
	$default    = array_values( array_diff( get_taxonomies( [ 'public' => true ] ), [ 'post_format' ] ) );
	$taxonomies = (array) apply_filters( 'llms_txt_taxonomies', $default );
	$use_yoast  = Yoast\is_active();

	return array_values( array_filter(
		$taxonomies,
		fn ( $taxonomy ): bool => is_string( $taxonomy )
			&& is_public_post_taxonomy( $taxonomy )
			&& ( ! $use_yoast || Yoast\is_taxonomy_indexable( $taxonomy ) )
	) );
}

/**
 * Whether a taxonomy is registered, public, and attached to at least one of `taxonomy_post_types()`.
 *
 * @param string $taxonomy Taxonomy name.
 * @return bool
 */
function is_public_post_taxonomy( string $taxonomy ): bool {
	$object = get_taxonomy( $taxonomy );

	return $object instanceof WP_Taxonomy
		&& $object->public
		&& array_intersect( (array) $object->object_type, taxonomy_post_types() ) !== [];
}

/**
 * Returns the post types whose public taxonomies can get a section: public types except attachments, through `llms_txt_taxonomy_post_types`.
 *
 * Attachments are left out because media terms describe files, not pages a reader would visit.
 *
 * @return string[] Post type names.
 */
function taxonomy_post_types(): array {
	$default = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );

	/**
	 * Filters the post types whose public taxonomies can get a section in llms.txt.
	 *
	 * @param string[] $post_types Post type names. Default every public post type except attachments.
	 */
	return array_values( array_filter( (array) apply_filters( 'llms_txt_taxonomy_post_types', $default ), 'is_string' ) );
}

/**
 * Returns the ticked, published posts of a type: cornerstone content first, then the most recently modified.
 *
 * Capped by the type's limit on Settings → llms.txt (default 5) through `llms_txt_posts_per_type`, cornerstone content included. Non-cornerstone
 * posts published more than `max_age()` ago are left out: one year for `post` by default, no
 * limit for other types.
 *
 * `Listing_Status\status()` checks these rules again per post to explain an
 * absence, so a rule added here needs a reason there.
 *
 * @param string $post_type Post type name.
 * @return \WP_Post[]
 */
function posts( string $post_type ): array {
	$limit       = limit( $post_type );
	$cornerstone = [];

	if ( Yoast\is_active() && Yoast\cornerstone_enabled() ) {
		$cornerstone = query(
			$post_type,
			'cornerstone',
			[ 'posts_per_page' => $limit ],
			[ Yoast\cornerstone_meta_clause() ]
		);
	}

	$remaining = $limit - count( $cornerstone );

	if ( $remaining <= 0 ) {
		return $cornerstone;
	}

	$recent = [
		'posts_per_page' => $remaining,
		'post__not_in'   => wp_list_pluck( $cornerstone, 'ID' ),
	];

	$max_age = max_age( $post_type );

	if ( $max_age > 0 ) {
		$recent['date_query'] = [
			[
				'column' => 'post_date_gmt',
				'after'  => gmdate( 'Y-m-d H:i:s', time() - $max_age ),
			],
		];
	}

	return array_merge( $cornerstone, query( $post_type, 'recent', $recent ) );
}

/**
 * Returns the most ticked posts of a type listed, after the `llms_txt_posts_per_type` filter, from 1 to 50 as on the settings page.
 *
 * Unticking the type on Settings → llms.txt, or removing it with `llms_txt_post_types`, is how to list none.
 *
 * @param string $post_type Post type name.
 * @return int
 */
function limit( string $post_type ): int {
	/**
	 * Filters the most ticked posts of a type listed. Held to 1 to 50.
	 *
	 * @param int    $limit     The type's limit on Settings → llms.txt, 5 unless set.
	 * @param string $post_type Post type name.
	 */
	return Settings\clamp_limit( (int) apply_filters( 'llms_txt_posts_per_type', Settings\posts_per_type( $post_type ), $post_type ) );
}

/**
 * Returns the most terms of a taxonomy listed in its section, after the `llms_txt_terms_per_taxonomy` filter, from 1 to 50.
 *
 * `get_terms()` reads a number of 0 as every term, so the filter is held to at least 1.
 *
 * @param string $taxonomy Taxonomy name.
 * @return int
 */
function terms_per_taxonomy( string $taxonomy ): int {
	/**
	 * Filters the most terms of a taxonomy listed in its section, such as Categories. Held to 1 to 50.
	 *
	 * @param int    $number   Most terms listed. Default 5.
	 * @param string $taxonomy Taxonomy name.
	 */
	return Settings\clamp_limit( (int) apply_filters( 'llms_txt_terms_per_taxonomy', TERMS_PER_TAXONOMY, $taxonomy ) );
}

/**
 * Returns how long ago, in seconds, a post of this type may have been published and still be listed; 0 for no limit.
 *
 * Cornerstone content is exempt. Defaults to one year for `post` and no limit for other types.
 *
 * @param string $post_type Post type name.
 * @return int
 */
function max_age( string $post_type ): int {
	return (int) apply_filters( 'llms_txt_max_age', $post_type === 'post' ? YEAR_IN_SECONDS : 0, $post_type );
}

/**
 * Returns the meta_query clause matching posts an editor ticked.
 *
 * `= '1'`, not EXISTS: unticking through REST can leave a row.
 *
 * @return array
 */
function include_meta_clause(): array {
	return [
		'key'   => LlmsTxt\META_INCLUDE,
		'value' => '1',
	];
}

/**
 * Runs one selection query: ticked, published, unprotected posts, most recently modified first.
 *
 * @param string $post_type    Post type name.
 * @param string $group        `cornerstone` or `recent`, passed to `llms_txt_query_args`.
 * @param array  $args         WP_Query arguments added to the shared ones.
 * @param array  $meta_clauses meta_query clauses added to the include clause.
 * @return \WP_Post[]
 */
function query( string $post_type, string $group, array $args, array $meta_clauses = [] ): array {
	$meta_query = [ include_meta_clause() ];

	if ( Yoast\is_active() ) {
		$meta_query[] = Yoast\indexable_meta_clause();
	}

	$args = $args + [
		'post_type'              => $post_type,
		'post_status'            => 'publish',
		'has_password'           => false,
		// phpcs:ignore HM.Performance.SlowMetaQuery -- EXISTS cannot work: unticking through REST leaves a row. The meta_key index narrows the scan, and this runs only in the background rebuild.
		'meta_query'             => array_merge( $meta_query, $meta_clauses ),
		// ID breaks ties, so posts saved in the same second keep a stable order between rebuilds.
		'orderby'                => [
			'modified' => 'DESC',
			'ID'       => 'DESC',
		],
		'no_found_rows'          => true,
		'ignore_sticky_posts'    => true,
		'update_post_term_cache' => false,
	];

	$args = (array) apply_filters( 'llms_txt_query_args', $args, $post_type, $group );

	/*
	 * Set again after the filter: the file is public, so a callback cannot list drafts or
	 * protected posts. A `post_password` overrides `has_password`, and core's sticky-post
	 * query checks only status, so both are closed too.
	 */
	$args['post_status']         = 'publish';
	$args['has_password']        = false;
	$args['ignore_sticky_posts'] = true;
	unset( $args['post_password'] );

	return ( new WP_Query( $args ) )->posts;
}

/**
 * Returns the non-empty terms of a taxonomy with the most posts, most first, leaving out categories the site unticked.
 *
 * @param string $taxonomy Taxonomy name.
 * @return \WP_Term[]
 */
function terms( string $taxonomy ): array {
	$terms = get_terms( [
		'taxonomy'               => $taxonomy,
		'orderby'                => 'count',
		'order'                  => 'DESC',
		'number'                 => terms_per_taxonomy( $taxonomy ),
		'hide_empty'             => true,
		'exclude'                => $taxonomy === 'category' ? Settings\get( 'excluded_categories' ) : [],
		'update_term_meta_cache' => false,
	] );

	return is_array( $terms ) ? $terms : [];
}
