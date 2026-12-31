<?php
/**
 * Decides what the post list says about a ticked post: listed, or why the last build left it out.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Listing_Status;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\Storage;
use LlmsTxt\Yoast;
use WP_Post;

defined( 'ABSPATH' ) || exit;

const STATE_LISTED   = 'listed';
const STATE_WAITING  = 'waiting';
const STATE_LEFT_OUT = 'left_out';

/**
 * Within every rule but missing from the last build: over the type's limit, or ticked since that build.
 */
const STATE_TICKED = 'ticked';

/**
 * Returns the IDs the post list counts as listed: none while llms.txt is off for the site, null before the first build.
 *
 * The column and the list filter both read this, so they agree.
 *
 * @return int[]|null
 */
function listed_ids(): ?array {
	return LlmsTxt\is_enabled( get_current_blog_id() ) ? Storage\listed_ids() : [];
}

/**
 * Returns a ticked post's llms.txt state as a STATE_* constant and its text, or null when it is not ticked.
 *
 * Reasons come from the post and its primed meta. The rules mirror the selection in
 * `Collector\posts()` and `Collector\query()`: change them together.
 *
 * @param WP_Post $post Post.
 * @return array{state: string, text: string}|null
 */
function status( WP_Post $post ): ?array {
	if ( get_post_meta( $post->ID, LlmsTxt\META_INCLUDE, true ) !== '1' ) {
		return null;
	}

	$left_out = fn ( string $text ): array => [
		'state' => STATE_LEFT_OUT,
		'text'  => $text,
	];
	$waiting  = fn ( string $text ): array => [
		'state' => STATE_WAITING,
		'text'  => $text,
	];

	if ( ! LlmsTxt\is_enabled( get_current_blog_id() ) ) {
		return $left_out( __( 'llms.txt is off for this site', 'llms-txt' ) );
	}

	$listed = listed_ids();

	if ( $listed !== null && in_array( $post->ID, $listed, true ) ) {
		return [
			'state' => STATE_LISTED,
			'text'  => __( 'Listed', 'llms-txt' ),
		];
	}

	if ( $post->post_status !== 'publish' ) {
		return $left_out( __( 'Not published', 'llms-txt' ) );
	}

	if ( $post->post_password !== '' ) {
		return $left_out( __( 'Password protected', 'llms-txt' ) );
	}

	$use_yoast = Yoast\is_active();

	if ( $use_yoast && Yoast\is_noindex( $post->ID ) ) {
		return $left_out( __( 'Set to noindex in Yoast SEO', 'llms-txt' ) );
	}

	$max_age     = Collector\max_age( $post->post_type );
	$cornerstone = $use_yoast && Yoast\cornerstone_enabled() && Yoast\is_cornerstone( $post->ID );

	if ( $max_age > 0 && ! $cornerstone && (int) get_post_time( 'U', true, $post ) < time() - $max_age ) {
		/* translators: %s: a length of time, such as "1 year". */
		return $left_out( sprintf( __( 'Published more than %s ago', 'llms-txt' ), human_time_diff( 0, $max_age ) ) );
	}

	if ( $listed === null ) {
		return $waiting( __( 'Waiting for the first build', 'llms-txt' ) );
	}

	return [
		'state' => STATE_TICKED,
		'text'  => '',
	];
}
