<?php
/**
 * Stores each site's llms.txt settings; a setting the site has not saved takes the plugin's default.
 *
 * The posts-per-type limit is the default value of its filter, so code using that filter wins.
 * Post types are the exception: the `llms_txt_post_types` filter decides only until the site
 * saves its own choice.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Settings;

use LlmsTxt\Builder;
use LlmsTxt\Collector;
use LlmsTxt\Markdown;
use LlmsTxt\Template;
use WP_Post_Type;

defined( 'ABSPATH' ) || exit;

const GROUP                  = 'llms_txt';
const OPTION                 = 'llms_txt_settings';
const MIN_POSTS_PER_TYPE     = 1;
const MAX_POSTS_PER_TYPE     = 50;
const DEFAULT_POSTS_PER_TYPE = 5;

/**
 * Most characters kept of a template's text, not counting token lines and the headings that name them. The setting is autoloaded, so it is read on every request to the site.
 */
const MAX_TEMPLATE_LENGTH = 5000;

/**
 * Each setting's value when the site has not saved it.
 *
 * An empty `template` means the default. `posts_per_type` maps post type names to
 * limits; a type missing from it gets DEFAULT_POSTS_PER_TYPE.
 */
const DEFAULTS = [
	'enabled'             => true,
	'template'            => '',
	'post_types'          => [ 'page', 'post' ],
	'posts_per_type'      => [],
	'excluded_categories' => [],
	'use_cornerstone'     => false,
	'show_sitemap'        => true,
	'serve_when_private'  => false,
];

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'admin_init', __NAMESPACE__ . '\\register' );
	add_action( 'add_option_' . OPTION, 'LlmsTxt\\Scheduler\\schedule', 10, 0 );
	add_action( 'update_option_' . OPTION, 'LlmsTxt\\Scheduler\\schedule', 10, 0 );
}

/**
 * Registers the site setting, so options.php saves it through `sanitize()`.
 *
 * @return void
 */
function register(): void {
	register_setting( GROUP, OPTION, [
		'type'              => 'array',
		'default'           => [],
		'sanitize_callback' => __NAMESPACE__ . '\\sanitize',
	] );
}

/**
 * Returns a setting for the current site: its own value if set, otherwise the plugin's default.
 *
 * @param string $key One of the keys of DEFAULTS.
 * @return mixed
 */
function get( string $key ) {
	return is_saved( $key ) ? get_option( OPTION )[ $key ] : DEFAULTS[ $key ];
}

/**
 * Whether the current site has saved a setting.
 *
 * @param string $key One of the keys of DEFAULTS.
 * @return bool
 */
function is_saved( string $key ): bool {
	$site = get_option( OPTION, [] );

	return is_array( $site ) && array_key_exists( $key, $site );
}

/**
 * Returns the post types ticked for the current site: its saved choice, or the `llms_txt_post_types` filter's until it saves one.
 *
 * @return string[] Post type names, not yet checked for support or indexing.
 */
function chosen_post_types(): array {
	if ( is_saved( 'post_types' ) ) {
		return (array) get( 'post_types' );
	}

	/**
	 * Filters the post types ticked until the site saves its own choice on Settings → llms.txt.
	 *
	 * @param string[] $post_types Post type names. Default page and post.
	 */
	return (array) apply_filters( 'llms_txt_post_types', DEFAULTS['post_types'] );
}

/**
 * Returns the most ticked posts listed for a post type, from 1 to 50, before the `llms_txt_posts_per_type` filter.
 *
 * A stored 0 reads as 1: unticking the type is how to list none.
 *
 * @param string $post_type Post type name.
 * @return int
 */
function posts_per_type( string $post_type ): int {
	return clamp_limit( (int) ( get( 'posts_per_type' )[ $post_type ] ?? DEFAULT_POSTS_PER_TYPE ) );
}

/**
 * Returns a limit moved into the allowed range, MIN_POSTS_PER_TYPE to MAX_POSTS_PER_TYPE.
 *
 * @param int $limit Limit.
 * @return int
 */
function clamp_limit( int $limit ): int {
	return max( MIN_POSTS_PER_TYPE, min( $limit, MAX_POSTS_PER_TYPE ) );
}

/**
 * Returns the post types an editor can tick posts of: public, in the block editor, and with custom fields.
 *
 * Pages and posts come first, as their sections do by default.
 *
 * @return WP_Post_Type[] Keyed by name.
 */
function eligible_post_types(): array {
	$types = array_filter(
		get_post_types( [
			'public'       => true,
			'show_in_rest' => true,
		], 'objects' ),
		fn ( WP_Post_Type $type ): bool => $type->name !== 'attachment' && post_type_supports( $type->name, 'custom-fields' )
	);

	return array_merge( array_intersect_key( array_flip( [ 'page', 'post' ] ), $types ), $types );
}

/**
 * Returns the valid settings from the settings form, or from its own output, leaving out any missing or invalid so their default applies.
 *
 * Booleans must be '1', '0' or a bool, limits whole numbers (moved into 1 to 50) for eligible
 * post types, and post types must be eligible. Post types are kept only when submitted,
 * so saving other settings leaves them to the filter. The template goes through
 * `sanitize_template()`, stored empty while it matches the default so the default keeps
 * following the site title. The
 * form sends the categories it showed and those ticked; the unticked ones are stored. A form
 * post cut short keeps the stored value of each setting it lost.
 * Its own output passes through unchanged: core sanitises an option's first save twice.
 *
 * @param mixed $input Submitted values.
 * @return array
 */
function sanitize( $input ): array {
	$input = is_array( $input ) ? $input : [];
	$clean = [];

	if ( isset( $input['post_types'] ) ) {
		$chosen              = array_filter( (array) $input['post_types'], 'is_string' );
		$clean['post_types'] = array_values( array_intersect( array_keys( eligible_post_types() ), $chosen ) );
	}

	if ( is_string( $input['template'] ?? null ) ) {
		$clean['template'] = sanitize_template( $input['template'], $clean['post_types'] ?? chosen_post_types() );
	}

	if ( is_array( $input['posts_per_type'] ?? null ) ) {
		$clean['posts_per_type'] = sanitize_limits( $input['posts_per_type'] );
	}

	$excluded = excluded_categories( $input );

	if ( $excluded !== null ) {
		$clean['excluded_categories'] = $excluded;
	}

	foreach ( [ 'enabled', 'use_cornerstone', 'show_sitemap', 'serve_when_private' ] as $key ) {
		if ( in_array( $input[ $key ] ?? null, [ '1', '0', true, false ], true ) ) {
			$clean[ $key ] = in_array( $input[ $key ], [ '1', true ], true );
		}
	}

	return is_truncated( $input ) ? $clean + (array) get_option( OPTION, [] ) : $clean;
}

/**
 * Whether a settings form post was cut short: PHP drops the fields past `max_input_vars`, and the form's last field is `complete`.
 *
 * Only the form sends `shown_categories`, so other saves are never treated as cut short.
 *
 * @param array $input Submitted values.
 * @return bool
 */
function is_truncated( array $input ): bool {
	return isset( $input['shown_categories'] ) && ! isset( $input['complete'] );
}

/**
 * Returns the submitted template cleaned, reconciled with the post types being saved and cut to MAX_TEMPLATE_LENGTH, or empty while it matches the default.
 *
 * Reconciling on save adds a newly ticked type at the bottom and removes an unticked one. An
 * empty template stays empty, so clearing the field restores the default. The default the form
 * showed, for the types ticked before this save, counts as unedited too.
 *
 * @param string   $template   Submitted template.
 * @param string[] $post_types Ticked post type names being saved.
 * @return string
 */
function sanitize_template( string $template, array $post_types ): string {
	$template = Markdown\clean_block( $template );

	if ( $template === '' || $template === default_template( chosen_post_types() ) ) {
		return '';
	}

	$labels   = template_labels( $post_types );
	$template = Template\cut_text( Template\reconcile( $template, $labels ), MAX_TEMPLATE_LENGTH );

	if ( $template === default_template( $post_types ) ) {
		return '';
	}

	// Labels here are in the admin's language. Without them the build uses the site's.
	return determine_locale() === get_locale() ? $template : Template\drop_label_headings( $template, $labels );
}

/**
 * Returns the default template for the given ticked post types.
 *
 * @param string[] $post_types Ticked post type names.
 * @return string
 */
function default_template( array $post_types ): string {
	return Template\reconcile( Builder\default_header(), template_labels( $post_types ) );
}

/**
 * Returns the labels, keyed by token, of the sections a template has while the given post types are ticked.
 *
 * @param string[] $post_types Ticked post type names.
 * @return array<string, string>
 */
function template_labels( array $post_types ): array {
	return Builder\labels( Template\entries( Collector\listable_post_types( $post_types ), Collector\taxonomies() ) );
}

/**
 * Returns the whole-number limits submitted for eligible post types, moved into 1 to 50, in the order the types are offered.
 *
 * @param array $submitted Limits keyed by post type name.
 * @return array<string, int>
 */
function sanitize_limits( array $submitted ): array {
	$limits = [];

	foreach ( array_keys( eligible_post_types() ) as $post_type ) {
		$limit = $submitted[ $post_type ] ?? null;

		if ( ( is_int( $limit ) || is_string( $limit ) ) && ctype_digit( (string) $limit ) ) {
			$limits[ $post_type ] = clamp_limit( (int) $limit );
		}
	}

	return $limits;
}

/**
 * Returns the category IDs to leave out, or the stored list passed back in.
 *
 * From the form: the stored exclusions of categories it did not show, plus those it showed
 * unticked. A post cut short by PHP's input limit, or a list another plugin filtered, then
 * keeps the exclusions of the categories it lost.
 *
 * @param array $input Submitted values.
 * @return int[]|null Null when neither was submitted.
 */
function excluded_categories( array $input ): ?array {
	$ids = fn ( $values ): array => array_values( array_unique( array_filter( array_map( 'absint', (array) $values ) ) ) );

	if ( isset( $input['shown_categories'] ) ) {
		$shown = $ids( $input['shown_categories'] );

		return array_values( array_unique( array_merge(
			array_diff( $ids( get( 'excluded_categories' ) ), $shown ),
			array_diff( $shown, $ids( $input['listed_categories'] ?? [] ) )
		) ) );
	}

	return isset( $input['excluded_categories'] ) ? $ids( $input['excluded_categories'] ) : null;
}
