<?php
/**
 * Schedules a rebuild when data that an SEO description's variables show changes.
 *
 * A ticked post's description can show its parent's title, its terms, its custom fields,
 * its author or the date, none of which changes by saving the post. Each check asks only
 * for ticked, published posts whose description contains the variable concerned.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Variable_Triggers;

use DateTimeImmutable;
use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use LlmsTxt\Yoast;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Variable prefixes that show a post's term names or descriptions.
 *
 * The `%%term_…%%` variables are left out: they read a term archive's own term, so they are empty in a post's description.
 */
const TERM_VARIABLES = [ '%%category', '%%tag', '%%primary_category%%', '%%ct_' ];

/**
 * The variable that shows each author field stored as user meta.
 */
const USER_META_VARIABLES = [
	'first_name'  => '%%author_first_name%%',
	'last_name'   => '%%author_last_name%%',
	'description' => '%%user_description%%',
];

/**
 * The variable that shows the author's display name, a column of the users table rather than meta.
 */
const DISPLAY_NAME_VARIABLE = '%%name%%';

/**
 * Non-persistent cache group holding each checked post's description while it is ticked, for the rest of the request.
 */
const CACHE_GROUP = 'llms_txt_ticked_description';

/**
 * Seconds over which the midnight rebuilds of a network's sites are spread, by site ID, so they do not all queue at once.
 */
const MIDNIGHT_SPREAD = 900;

/**
 * Prefix of the variables that show the current date or time.
 */
const CLOCK_VARIABLE = '%%current';

/**
 * Most post IDs passed to one query, so a term on many posts cannot exceed the database's packet size.
 */
const POST_ID_BATCH = 1000;

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	wp_cache_add_non_persistent_groups( [ CACHE_GROUP ] );
	add_action( 'post_updated', __NAMESPACE__ . '\\on_post_updated', 10, 3 );
	add_action( 'edit_terms', __NAMESPACE__ . '\\remember_term', 10, 2 );
	add_action( 'edited_term', __NAMESPACE__ . '\\on_term_edited', 10, 3 );
	add_action( 'delete_term', __NAMESPACE__ . '\\on_term_deleted', 10, 5 );
	add_action( 'set_object_terms', __NAMESPACE__ . '\\on_object_terms', 10, 6 );
	add_action( 'profile_update', __NAMESPACE__ . '\\on_profile_update', 10, 2 );
	add_action( 'llms_txt_rebuilt', __NAMESPACE__ . '\\on_rebuilt', 10, 0 );

	foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\\on_post_meta', 10, 3 );
	}

	// These fire only when the stored value changes.
	foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\\on_user_meta', 10, 4 );
	}
}

/**
 * Schedules a rebuild when a post's title changes and a ticked child shows it with `%%parent_title%%`.
 *
 * @param int     $post_id     Post ID.
 * @param WP_Post $post_after  Post as saved.
 * @param WP_Post $post_before Post before the save.
 * @return void
 */
function on_post_updated( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
	// Only a hierarchical type's posts have children of a listed type.
	if ( $post_after->post_title === $post_before->post_title || ! is_post_type_hierarchical( $post_after->post_type ) ) {
		return;
	}

	if ( ticked_post_shows( [ '%%parent_title%%' ], [ 'post_parent' => $post_id ] ) ) {
		Scheduler\schedule();
	}
}

/**
 * Records a term's name and description before an update, for `on_term_edited()` to compare.
 *
 * @param int    $term_id  Term ID.
 * @param string $taxonomy Taxonomy name.
 * @return void
 */
function remember_term( int $term_id, string $taxonomy ): void {
	$term = get_term( $term_id, $taxonomy );

	if ( $term instanceof WP_Term ) {
		term_before_update( $term->term_taxonomy_id, [ $term->name, $term->description ] );
	}
}

/**
 * Stores or returns a term's name and description from before its update.
 *
 * @param int        $tt_id  Term taxonomy ID.
 * @param array|null $fields Name and description to store, or null to read and forget them.
 * @return array|null The stored fields, or null when none were stored.
 */
function term_before_update( int $tt_id, ?array $fields = null ): ?array {
	static $terms = [];

	if ( $fields !== null ) {
		$terms[ $tt_id ] = $fields;
		return $fields;
	}

	$stored = $terms[ $tt_id ] ?? null;
	unset( $terms[ $tt_id ] );

	return $stored;
}

/**
 * Schedules a rebuild when a term's name or description changes and a ticked post in it shows its terms.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy name.
 * @return void
 */
function on_term_edited( int $term_id, int $tt_id, string $taxonomy ): void {
	$term = get_term( $term_id, $taxonomy );

	if ( ! $term instanceof WP_Term || term_before_update( $tt_id ) === [ $term->name, $term->description ] ) {
		return;
	}

	$in_term = [
		'tax_query' => [
			[
				'taxonomy' => $taxonomy,
				'field'    => 'term_taxonomy_id',
				'terms'    => $tt_id,
			],
		],
	];

	if ( ticked_post_shows( TERM_VARIABLES, $in_term ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when a deleted term was on a ticked post that shows its terms.
 *
 * @param int    $term         Term ID.
 * @param int    $tt_id        Term taxonomy ID.
 * @param string $taxonomy     Taxonomy name.
 * @param mixed  $deleted_term Deleted term.
 * @param int[]  $object_ids   IDs of the posts the term was on.
 * @return void
 */
function on_term_deleted( int $term, int $tt_id, string $taxonomy, $deleted_term, array $object_ids ): void {
	foreach ( array_chunk( array_map( 'intval', $object_ids ), POST_ID_BATCH ) as $post_ids ) {
		if ( ticked_post_shows( TERM_VARIABLES, [ 'post__in' => $post_ids ] ) ) {
			Scheduler\schedule();
			return;
		}
	}
}

/**
 * Schedules a rebuild when a ticked post that shows its terms gets different terms, with or without a save.
 *
 * @param int    $object_id  Object ID.
 * @param array  $terms      Terms as passed.
 * @param array  $tt_ids     Term taxonomy IDs now set.
 * @param string $taxonomy   Taxonomy name.
 * @param mixed  $append     Whether the terms were added to the existing ones. Callers can pass null.
 * @param array  $old_tt_ids Term taxonomy IDs set before.
 * @return void
 */
function on_object_terms( int $object_id, array $terms, array $tt_ids, string $taxonomy, $append, array $old_tt_ids ): void {
	$now    = array_map( 'intval', $tt_ids );
	$before = array_map( 'intval', $old_tt_ids );
	sort( $now );
	sort( $before );

	if ( $now === $before ) {
		return;
	}

	$post = get_post( $object_id );

	// User and link taxonomies pass their own object IDs, which can match an unrelated post's.
	if ( $post instanceof WP_Post && is_object_in_taxonomy( $post->post_type, $taxonomy ) && post_shows( $post, TERM_VARIABLES ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules a rebuild when meta that a ticked post's description shows is written without a save.
 *
 * Bulk editors, imports and code write meta directly. The post's own description, noindex and
 * tick are handled in `inc/triggers.php`. Deleting a key from every post passes post ID 0.
 *
 * @param int|int[] $meta_id  Meta ID, or IDs when deleted.
 * @param int       $post_id  Post ID, or 0 when the key was deleted from every post.
 * @param string    $meta_key Meta key.
 * @return void
 */
function on_post_meta( $meta_id, int $post_id, string $meta_key ): void {
	if ( in_array( $meta_key, [ LlmsTxt\META_INCLUDE, Yoast\META_DESCRIPTION ], true ) ) {
		wp_cache_delete( $post_id, CACHE_GROUP );
	}

	$variables = variables_for_meta( $meta_key );

	if ( $variables === [] ) {
		return;
	}

	if ( $post_id === 0 ) {
		$shows = ticked_post_shows( $variables, [] );
	} else {
		$post  = get_post( $post_id );
		$shows = $post instanceof WP_Post && post_shows( $post, $variables );
	}

	if ( $shows ) {
		Scheduler\schedule();
	}
}

/**
 * Returns the variables that show a meta key's value, or none for keys handled elsewhere or never shown.
 *
 * @param string $meta_key Meta key.
 * @return string[]
 */
function variables_for_meta( string $meta_key ): array {
	if ( in_array( $meta_key, [ LlmsTxt\META_INCLUDE, ...Yoast\POST_META_KEYS ], true ) || str_starts_with( $meta_key, '_edit_' ) || str_starts_with( $meta_key, '_wp_' ) ) {
		return [];
	}

	return match ( $meta_key ) {
		'_yoast_wpseo_focuskw'          => [ '%%focuskw%%' ],
		'_yoast_wpseo_primary_category' => [ '%%primary_category%%' ],
		default                         => [ '%%cf_' . $meta_key . '%%' ],
	};
}

/**
 * Schedules a rebuild when a user's display name changes.
 *
 * Core saves the other author fields as user meta before this hook, so `on_user_meta()` handles them.
 *
 * @param int     $user_id       User ID.
 * @param WP_User $old_user_data User before the update.
 * @return void
 */
function on_profile_update( int $user_id, WP_User $old_user_data ): void {
	$user = get_userdata( $user_id );

	if ( $user instanceof WP_User && $user->display_name !== $old_user_data->display_name ) {
		on_author_changed( $user_id, DISPLAY_NAME_VARIABLE );
	}
}

/**
 * Schedules a rebuild when an author's first name, last name or biography changes.
 *
 * Adding an empty value changes nothing shown, which skips the fields core adds empty for every new user.
 *
 * @param int|int[] $meta_id    Meta ID, or IDs when deleted.
 * @param int       $user_id    User ID.
 * @param string    $meta_key   Meta key.
 * @param mixed     $meta_value Value written, or the value matched when deleted.
 * @return void
 */
function on_user_meta( $meta_id, int $user_id, string $meta_key, $meta_value = null ): void {
	if ( ! isset( USER_META_VARIABLES[ $meta_key ] ) || ( current_filter() === 'added_user_meta' && $meta_value === '' ) ) {
		return;
	}

	on_author_changed( $user_id, USER_META_VARIABLES[ $meta_key ] );
}

/**
 * Schedules a rebuild when a ticked post by the author on the current site shows the changed field.
 *
 * Other sites on a network pick up the change at their next rebuild: each site refreshes only its own file.
 *
 * @param int    $user_id  User ID.
 * @param string $variable Variable that shows the changed field.
 * @return void
 */
function on_author_changed( int $user_id, string $variable ): void {
	if ( ticked_post_shows( [ $variable ], [ 'author' => $user_id ] ) ) {
		Scheduler\schedule();
	}
}

/**
 * Schedules the next build for just after the site's next midnight while a listed description shows the date.
 *
 * No edit happens when the date changes, so without this a description such as "Best of
 * %%currentyear%%" would keep last year's text until the next content change. Each site
 * builds up to MIDNIGHT_SPREAD seconds after midnight, by site ID. Within the duplicate
 * window, the event moves to just past it: Cavalcade counts the running rebuild as a
 * duplicate and would drop it, ending the chain.
 *
 * @return void
 */
function on_rebuilt(): void {
	if ( ! Yoast\is_active() || ! shows_clock() ) {
		return;
	}

	$midnight = ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->getTimestamp() + get_current_blog_id() % MIDNIGHT_SPREAD;

	wp_schedule_single_event( max( $midnight, time() + Scheduler\DUPLICATE_WINDOW + Scheduler\FOLLOW_UP_MARGIN ), Scheduler\HOOK_REBUILD );
}

/**
 * Whether a listed post's description shows the current date or time.
 *
 * @return bool
 */
function shows_clock(): bool {
	$listed = Storage\listed_ids() ?? [];

	update_meta_cache( 'post', $listed );

	$templates = array_map(
		fn ( int $post_id ): string => (string) get_post_meta( $post_id, Yoast\META_DESCRIPTION, true ),
		$listed
	);

	foreach ( $templates as $template ) {
		if ( str_contains( $template, CLOCK_VARIABLE ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether one post is ticked, published, unprotected, of a listed type, and has a description containing one of the variables.
 *
 * Checked in PHP rather than with `ticked_post_shows()`, because meta and term writes reach it many times per save.
 *
 * @param WP_Post  $post      Post.
 * @param string[] $variables Variables or variable prefixes.
 * @return bool
 */
function post_shows( WP_Post $post, array $variables ): bool {
	if ( ! Yoast\is_active() || $post->post_status !== 'publish' || $post->post_password !== '' || ! in_array( $post->post_type, Collector\post_types(), true ) ) {
		return false;
	}

	$description = ticked_description( $post->ID );

	foreach ( $variables as $variable ) {
		if ( str_contains( $description, $variable ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Returns a post's SEO description while it is ticked, or an empty string, cached for the rest of the request.
 *
 * Core clears a post's meta cache before each meta hook, so an import writing many keys would
 * otherwise reload all of the post's meta per key. `on_post_meta()` drops the entry when the
 * tick or the description changes.
 *
 * @param int $post_id Post ID.
 * @return string
 */
function ticked_description( int $post_id ): string {
	$description = wp_cache_get( $post_id, CACHE_GROUP );

	if ( is_string( $description ) ) {
		return $description;
	}

	$description = get_post_meta( $post_id, LlmsTxt\META_INCLUDE, true ) === '1' ? (string) get_post_meta( $post_id, Yoast\META_DESCRIPTION, true ) : '';
	wp_cache_set( $post_id, $description, CACHE_GROUP );

	return $description;
}

/**
 * Whether a ticked, published post of a listed type, narrowed by the query arguments, has a description containing one of the variables.
 *
 * @param string[] $variables  Variables or variable prefixes, such as `%%parent_title%%` or `%%ct_`.
 * @param array    $query_args WP_Query arguments that narrow the posts.
 * @return bool
 */
function ticked_post_shows( array $variables, array $query_args ): bool {
	$post_types = Collector\post_types();

	// WP_Query reads an empty post type list as `post`.
	if ( ! Yoast\is_active() || $post_types === [] ) {
		return false;
	}

	$shows = [ 'relation' => 'OR' ];

	foreach ( $variables as $variable ) {
		$shows[] = [
			'key'     => Yoast\META_DESCRIPTION,
			'value'   => $variable,
			'compare' => 'LIKE',
		];
	}

	$query = new WP_Query( $query_args + [
		'post_type'              => $post_types,
		'post_status'            => 'publish',
		'has_password'           => false,
		// phpcs:ignore HM.Performance.SlowMetaQuery -- Runs only when a parent title, term, field or author changes; unordered, so it stops at the first match.
		'meta_query'             => [ Collector\include_meta_clause(), $shows ],
		'orderby'                => 'none',
		'fields'                 => 'ids',
		'posts_per_page'         => 1,
		'no_found_rows'          => true,
		'ignore_sticky_posts'    => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	] );

	return $query->posts !== [];
}
