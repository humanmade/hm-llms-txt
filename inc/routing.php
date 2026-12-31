<?php
/**
 * Answers /llms.txt at each site's home path from the stored text, with no filesystem access.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Routing;

use LlmsTxt;
use LlmsTxt\Builder;
use LlmsTxt\Scheduler;
use LlmsTxt\Storage;
use WP_Query;

defined( 'ABSPATH' ) || exit;

const QUERY_VAR   = 'llms_txt';
const DEFAULT_TTL = 3600;

/**
 * Seconds the CDN keeps the file; a rebuild expires only Batcache's copy, so this bounds how long a change takes to show.
 */
const DEFAULT_CDN_TTL = 300;

/**
 * The rewrite rule's regex, which core also stores as `WP::$matched_rule` when it matches.
 */
const RULE_REGEX = '^llms\.txt$';

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\\register_rewrite_rule' );
	add_filter( 'query_vars', __NAMESPACE__ . '\\add_query_var' );
	// Before drop_fallback_404() at 10, so a request that does not match the rule keeps core's 404.
	add_filter( 'request', __NAMESPACE__ . '\\require_rule_match', 9 );
	add_filter( 'request', __NAMESPACE__ . '\\drop_fallback_404' );
	add_filter( 'redirect_canonical', __NAMESPACE__ . '\\prevent_trailing_slash_redirect' );
	add_filter( 'posts_pre_query', __NAMESPACE__ . '\\skip_main_query', 10, 2 );
	add_action( 'template_redirect', __NAMESPACE__ . '\\serve', 1 );
}

/**
 * Returns no posts for the main query of /llms.txt, which WordPress would otherwise run as a home query.
 *
 * @param \WP_Post[]|int[]|null $posts Posts another filter supplied, or null to run the query.
 * @param WP_Query              $query Query.
 * @return \WP_Post[]|int[]|null
 */
function skip_main_query( $posts, WP_Query $query ) {
	return $query->is_main_query() && $query->get( QUERY_VAR ) ? [] : $posts;
}

/**
 * Maps llms.txt below the site's home path to the query var, with a 404 that applies only once the plugin is gone.
 *
 * Stored rules outlive the plugin when a deploy removes it or a request rewrites them during
 * deactivation. Without the plugin, `error=404` makes core answer 404 instead of the home page.
 *
 * @return void
 */
function register_rewrite_rule(): void {
	add_rewrite_rule( RULE_REGEX, 'index.php?' . QUERY_VAR . '=1&error=404', 'top' );
}

/**
 * Ignores the query var on any request but /llms.txt while pretty permalinks are on.
 *
 * Otherwise every path with `?llms_txt=1` would serve the file, each a separate URL for
 * the CDN to cache. Plain permalinks have no rewrite rules, so `/?llms_txt=1` is the
 * file's only URL there and is left alone.
 *
 * @param array<string, mixed> $query_vars Parsed query vars.
 * @return array<string, mixed>
 */
function require_rule_match( array $query_vars ): array {
	global $wp, $wp_rewrite;

	if ( ! empty( $query_vars[ QUERY_VAR ] ) && $wp_rewrite->using_permalinks() && $wp->matched_rule !== RULE_REGEX ) {
		unset( $query_vars[ QUERY_VAR ] );
	}

	return $query_vars;
}

/**
 * Removes the rule's fallback `error=404` from an llms.txt request, so `serve()` decides the status.
 *
 * @param array<string, mixed> $query_vars Parsed query vars.
 * @return array<string, mixed>
 */
function drop_fallback_404( array $query_vars ): array {
	if ( ! empty( $query_vars[ QUERY_VAR ] ) ) {
		unset( $query_vars['error'] );
	}

	return $query_vars;
}

/**
 * Registers the query var, so WordPress keeps it when parsing the request.
 *
 * @param string[] $vars Public query vars.
 * @return string[]
 */
function add_query_var( array $vars ): array {
	$vars[] = QUERY_VAR;

	return $vars;
}

/**
 * Stops WordPress redirecting /llms.txt to /llms.txt/ under a trailing-slash permalink structure.
 *
 * @param string|false $redirect_url URL WordPress would redirect to.
 * @return string|false
 */
function prevent_trailing_slash_redirect( $redirect_url ) {
	return get_query_var( QUERY_VAR ) ? false : $redirect_url;
}

/**
 * Sends the llms.txt response and ends the request, or marks a disabled site's request as a 404 for the theme.
 *
 * @return void
 */
function serve(): void {
	if ( ! get_query_var( QUERY_VAR ) ) {
		return;
	}

	$response = response();

	if ( $response['status'] === 404 ) {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		send_headers( $response['headers'] );
		return;
	}

	status_header( $response['status'] );
	send_headers( $response['headers'] );

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text, escaped as Markdown when it was built.
	echo $response['body'];
	exit;
}

/**
 * Sends response headers.
 *
 * @param array<string, string> $headers Header values keyed by name.
 * @return void
 */
function send_headers( array $headers ): void {
	foreach ( $headers as $name => $value ) {
		header( "$name: $value" );
	}
}

/**
 * Returns the status, headers and body for /llms.txt on the current site.
 *
 * Never builds the file during the request: before the first build it schedules one and
 * answers 503 with `no-store`, so neither the CDN nor the page cache keeps the error.
 * A disabled site's 404 is cached for at most the rebuild delay, so turning the file on shows
 * within about that long. A logged-in user's 404 is never cached: the theme renders it with
 * their admin bar.
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function response(): array {
	if ( ! LlmsTxt\is_enabled( get_current_blog_id() ) ) {
		return [
			'status'  => 404,
			// Core's no-cache set marks Last-Modified false, for removal; it is not sent here.
			'headers' => is_user_logged_in()
				? array_filter( wp_get_nocache_headers() )
				: [ 'Cache-Control' => 'public, max-age=' . max( 0, Scheduler\delay() ) ],
			'body'    => '',
		];
	}

	if ( ! Storage\is_built() ) {
		Scheduler\schedule();

		return [
			'status'  => 503,
			'headers' => [
				'Content-Type'  => 'text/plain; charset=utf-8',
				'Retry-After'   => (string) Scheduler\delay(),
				'Cache-Control' => 'no-store',
			],
			'body'    => '',
		];
	}

	$inputs = Builder\inputs();

	// The stored text is still served until the rebuild replaces it.
	if ( Storage\inputs() !== $inputs ) {
		Storage\save_requested_inputs( $inputs );
		Scheduler\schedule();
	}

	$ttl     = (int) apply_filters( 'llms_txt_cache_ttl', DEFAULT_TTL );
	$cdn_ttl = (int) apply_filters( 'llms_txt_cdn_ttl', DEFAULT_CDN_TTL );

	return [
		'status'  => 200,
		'headers' => [
			'Content-Type'           => 'text/plain; charset=utf-8',
			// max-age last: Batcache takes its lifetime from the last max-age it finds, and would read s-maxage's.
			'Cache-Control'          => "public, s-maxage=$cdn_ttl, max-age=$ttl",
			'X-Content-Type-Options' => 'nosniff',
		],
		'body'    => Storage\get(),
	];
}
