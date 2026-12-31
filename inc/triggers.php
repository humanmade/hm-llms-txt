<?php
/**
 * Schedules a rebuild of a site's llms.txt text when content the file lists changes.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Triggers;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Yoast;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Most parent IDs passed to one query, so a wide level of pages cannot exceed the database's packet size.
 */
const PARENT_ID_BATCH = 1000;

/**
 * Options whose every change alters the file: search visibility, URLs, and the SEO plugin's settings.
 *
 * The site title and the front page alter it only sometimes, so their own handlers check first.
 */
const WATCHED_OPTIONS = [
	'blog_public',
	'home',
	'siteurl',
	'permalink_structure',
	'category_base',
	'tag_base',
	'wpseo',
	'wpseo_titles',
];

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'transition_post_status', __NAMESPACE__ . '\\on_post_status', 10, 3 );
	add_action( 'post_updated', __NAMESPACE__ . '\\on_post_updated', 10, 3 );
	// Before core moves the post's children up a level, while they still point at it.
	add_action( 'before_delete_post', __NAMESPACE__ . '\\on_post_deleted', 10, 2 );

	foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\\on_post_meta', 10, 3 );
	}

	// Fires on term edits and on post count changes, which reorder the top terms even when an unlisted type changes them.
	add_action( 'edited_term_taxonomy', __NAMESPACE__ . '\\on_term_taxonomy', 10, 2 );
	add_action( 'delete_term', __NAMESPACE__ . '\\on_term_deleted', 10, 3 );

	foreach ( WATCHED_OPTIONS as $option ) {
		add_action( "update_option_$option", 'LlmsTxt\\Scheduler\\schedule', 10, 0 );
	}

	add_action( 'update_option_blogname', __NAMESPACE__ . '\\on_site_title', 10, 0 );
	add_action( 'update_option_page_on_front', __NAMESPACE__ . '\\on_front_page_choice', 10, 2 );
	add_action( 'update_option_show_on_front', __NAMESPACE__ . '\\on_home_page_type', 10, 2 );
}

/**
 * Schedules a rebuild when the site title changes while no template is saved, since the default template shows it.
 *
 * @return void
 */
function on_site_title(): void {
	if ( Settings\get( 'template' ) === '' ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when the static front page changes to or from a ticked page, whose URL becomes or stops being the home URL.
 *
 * @param mixed $old_value Previous front page ID.
 * @param mixed $value     New front page ID.
 * @return void
 */
function on_front_page_choice( $old_value, $value ): void {
	if ( get_option( 'show_on_front' ) === 'page' && ( is_ticked_listed_id( (int) $old_value ) || is_ticked_listed_id( (int) $value ) ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when the home page switches between latest posts and a static page that is ticked.
 *
 * @param mixed $old_value Previous value, `posts` or `page`.
 * @param mixed $value     New value.
 * @return void
 */
function on_home_page_type( $old_value, $value ): void {
	if ( in_array( 'page', [ $old_value, $value ], true ) && is_ticked_listed_id( (int) get_option( 'page_on_front' ) ) ) {
		Scheduler\schedule();
	}
}

/**
 * Whether a post ID belongs to a ticked post of a listed type.
 *
 * @param int $post_id Post ID, or 0 for none.
 * @return bool
 */
function is_ticked_listed_id( int $post_id ): bool {
	$post = $post_id > 0 ? get_post( $post_id ) : null;

	return $post instanceof WP_Post && is_ticked_listed_post( $post );
}

/**
 * Schedules a rebuild when a ticked post is published, updated while published, or unpublished.
 *
 * A post ticked in the same save is caught by `on_post_meta()`, which fires after this.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Previous post status.
 * @param WP_Post $post       Post.
 * @return void
 */
function on_post_status( string $new_status, string $old_status, WP_Post $post ): void {
	if ( $new_status !== 'publish' && $old_status !== 'publish' ) {
		return;
	}

	if ( is_ticked_listed_post( $post ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when a page above a published page changes its slug or its own parent, whatever its status.
 *
 * Both are part of the URLs of the published pages below it. Trashing and restoring change
 * the slug too, through its `__trashed` suffix. Edits that change neither schedule nothing.
 *
 * @param int     $post_id     Post ID.
 * @param WP_Post $post_after  Post as saved.
 * @param WP_Post $post_before Post before the save.
 * @return void
 */
function on_post_updated( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
	if ( $post_after->post_name === $post_before->post_name && $post_after->post_parent === $post_before->post_parent ) {
		return;
	}

	if ( is_listed_parent( $post_after ) ) {
		Scheduler\schedule();
	}
}

/**
 * Whether the post is ticked and of a listed type.
 *
 * @param WP_Post $post Post.
 * @return bool
 */
function is_ticked_listed_post( WP_Post $post ): bool {
	return in_array( $post->post_type, Collector\post_types(), true )
		&& get_post_meta( $post->ID, LlmsTxt\META_INCLUDE, true ) === '1';
}

/**
 * Whether a published page of a listed hierarchical type sits anywhere below the post, so its URL contains this post's slug.
 *
 * Walks down one level at a time, through unpublished pages too: a child's URL uses every
 * ancestor's slug whatever the ancestor's status. Each level first asks for one published
 * child, and only without one loads the unpublished children to walk below, so a page with
 * thousands of published children costs one row. Descendants need not be ticked: checking
 * ticks would cost a meta query per level.
 *
 * @param WP_Post $post Post.
 * @return bool
 */
function is_listed_parent( WP_Post $post ): bool {
	if ( ! is_post_type_hierarchical( $post->post_type ) || ! in_array( $post->post_type, Collector\post_types(), true ) ) {
		return false;
	}

	$parents = [ $post->ID ];
	$seen    = $parents;

	while ( $parents !== [] ) {
		$unpublished = [];

		foreach ( array_chunk( $parents, PARENT_ID_BATCH ) as $batch ) {
			if ( child_ids( $post->post_type, $batch, true ) !== [] ) {
				return true;
			}

			$unpublished = array_merge( $unpublished, child_ids( $post->post_type, $batch, false ) );
		}

		// A hierarchy edited in the database can loop; never visit a page twice.
		$parents = array_values( array_diff( $unpublished, $seen ) );
		$seen    = array_merge( $seen, $parents );
	}

	return false;
}

/**
 * Returns the IDs of the given posts' children: one published child at most, or every unpublished child.
 *
 * @param string $post_type  Post type name.
 * @param int[]  $parent_ids Parent post IDs, at most PARENT_ID_BATCH.
 * @param bool   $published  True for one published child, false for every unpublished child.
 * @return int[]
 */
function child_ids( string $post_type, array $parent_ids, bool $published ): array {
	global $wpdb;

	$in    = implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) );
	$query = $published
		? "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_parent IN ($in) AND post_status = 'publish' LIMIT 1"
		: "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_parent IN ($in) AND post_status <> 'publish'";

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- WP_Query filters by status through its own rules and would load whole posts; $in holds only placeholders. Runs only when a slug or parent changes.
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $query, array_merge( [ $post_type ], array_values( $parent_ids ) ) ) ) );
}

/**
 * Schedules a rebuild when a post with a published descendant is permanently deleted, which changes that descendant's URL.
 *
 * Core moves the deleted post's children up a level with a direct database update that
 * fires no post hook for them.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post being deleted.
 * @return void
 */
function on_post_deleted( int $post_id, WP_Post $post ): void {
	if ( is_listed_parent( $post ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when a post is ticked or unticked, or a ticked post's SEO meta changes.
 *
 * Bulk editors write both without a status change.
 *
 * @param int|int[] $meta_id  Meta ID, or IDs when deleted.
 * @param int       $post_id  Post ID.
 * @param string    $meta_key Meta key.
 * @return void
 */
function on_post_meta( $meta_id, int $post_id, string $meta_key ): void {
	if ( $meta_key === LlmsTxt\META_INCLUDE || is_ticked_post_seo_meta( $post_id, $meta_key ) ) {
		Scheduler\schedule();
	}
}

/**
 * Whether the meta is SEO data the file reads, on a ticked and published post of a listed type.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @return bool
 */
function is_ticked_post_seo_meta( int $post_id, string $meta_key ): bool {
	if ( ! in_array( $meta_key, Yoast\POST_META_KEYS, true ) || ! Yoast\is_active() ) {
		return false;
	}

	$post = get_post( $post_id );

	return $post instanceof WP_Post && $post->post_status === 'publish' && is_ticked_listed_post( $post );
}

/**
 * Schedules a rebuild when a term in a listed taxonomy is edited or its post count changes.
 *
 * A new term has no posts, so it is hidden until a count change fires this.
 *
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy name.
 * @return void
 */
function on_term_taxonomy( int $tt_id, string $taxonomy ): void {
	schedule_for_taxonomy( $taxonomy );
}

/**
 * Schedules a rebuild when a term in a listed taxonomy is deleted.
 *
 * @param int    $term     Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy name.
 * @return void
 */
function on_term_deleted( int $term, int $tt_id, string $taxonomy ): void {
	schedule_for_taxonomy( $taxonomy );
}

/**
 * Schedules a rebuild if the taxonomy has a section in the file.
 *
 * @param string $taxonomy Taxonomy name.
 * @return void
 */
function schedule_for_taxonomy( string $taxonomy ): void {
	if ( in_array( $taxonomy, Collector\taxonomies(), true ) ) {
		Scheduler\schedule();
	}
}
