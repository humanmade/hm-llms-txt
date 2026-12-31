<?php
/**
 * Reads the template on Settings → llms.txt: Markdown with a `{{token}}` line where each listed post type's or taxonomy's links go.
 *
 * The heading line directly above a token names that section, unless it is a level 1 heading: that is the file's title.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Template;

use LlmsTxt\Markdown;
use WP_Post_Type;
use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * A line holding only a token, such as `{{posts}}`, with optional spaces inside and around the braces.
 */
const TOKEN_LINE = '/^[ \t]*\{\{[ \t]*([^{} \t]+)[ \t]*\}\}[ \t]*$/';

/**
 * A Markdown heading line of level 2 to 6, capturing its text without any closing `#`s.
 */
const HEADING_LINE = '/^[ ]{0,3}#{2,6}[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/';

/**
 * Returns the listed post types and taxonomies keyed by token, in section order.
 *
 * @param string[] $post_types Listed post type names.
 * @param string[] $taxonomies Listed taxonomy names.
 * @return array<string, array{kind: string, name: string, label: string}>
 */
function entries( array $post_types, array $taxonomies ): array {
	$entries = [];
	$objects = [
		'post_type' => array_map( get_post_type_object( ... ), $post_types ),
		'taxonomy'  => array_map( get_taxonomy( ... ), $taxonomies ),
	];
	$uses    = array_count_values( array_map( short_token( ... ), [
		...array_values( get_post_types( [], 'objects' ) ),
		...array_values( get_taxonomies( [], 'objects' ) ),
	] ) );

	foreach ( $objects as $kind => $list ) {
		foreach ( $list as $object ) {
			$short = short_token( $object );
			$token = $short !== '' && $uses[ $short ] === 1
				? $short
				: str_replace( '_', '-', $kind ) . '-' . rawurlencode( $object->name );

			$entries[ $token ] = [
				'kind'  => $kind,
				'name'  => $object->name,
				'label' => Markdown\escape_text( wp_strip_all_tags( $object->label ) ),
			];
		}
	}

	return $entries;
}

/**
 * Returns a type's `rest_base` (`posts`, `pages`, `categories`, `tags`), or its name when it has none, or an empty string when neither can be a token.
 *
 * `entries()` uses it only when no other registered type shares it, listed or not. Ticking a
 * type then never changes which type a saved token stands for.
 *
 * @param WP_Post_Type|WP_Taxonomy $type Post type or taxonomy.
 * @return string
 */
function short_token( WP_Post_Type|WP_Taxonomy $type ): string {
	foreach ( [ $type->rest_base, $type->name ] as $candidate ) {
		// Cleaned as a saved template is, so a name that cleaning would change is not used.
		if ( is_string( $candidate ) && token( Markdown\clean_block( "{{{$candidate}}}" ) ) === $candidate ) {
			return $candidate;
		}
	}

	return '';
}

/**
 * Returns the template with one line per listed token: stale and repeated tokens removed with their headings, missing ones added at the bottom.
 *
 * Running it on its own output changes nothing, which core's double sanitising of a first save relies on.
 *
 * @param string                $template Template, with `\n` line endings.
 * @param array<string, string> $labels   Labels of the listed types, keyed by token, in section order.
 * @return string
 */
function reconcile( string $template, array $labels ): string {
	$kept = [];
	$seen = [];

	foreach ( explode( "\n", $template ) as $line ) {
		$token = token( $line );

		if ( $token === null ) {
			$kept[] = $line;
		} elseif ( isset( $labels[ $token ] ) && ! isset( $seen[ $token ] ) ) {
			$seen[ $token ] = true;
			$kept[]         = $line;
		} else {
			take_heading( $kept );
		}
	}

	$text = trim( implode( "\n", $kept ) );

	foreach ( array_diff_key( $labels, $seen ) as $token => $label ) {
		$text .= ( $text === '' ? '' : "\n\n" ) . "## {$label}\n{{{$token}}}";
	}

	return $text;
}

/**
 * Returns the template with its text cut to a length, keeping every token line and the heading that names it.
 *
 * Those lines do not count towards the length, so running it on its own output changes nothing.
 *
 * @param string $template Template from `reconcile()`.
 * @param int    $max      Most characters of text kept.
 * @return string
 */
function cut_text( string $template, int $max ): string {
	$blocks = [];
	$text   = [];
	$is_cut = false;

	// The null stands for the template's end, which closes the last block of text.
	foreach ( [ ...explode( "\n", $template ), null ] as $line ) {
		if ( $line !== null && token( $line ) === null ) {
			$text[] = $line;
			continue;
		}

		$heading = $line === null ? null : take_heading( $text );
		$block   = trim( implode( "\n", $text ), "\n" );

		if ( mb_strlen( $block ) > $max ) {
			$block  = rtrim( mb_substr( $block, 0, $max ) );
			$max    = 0;
			$is_cut = true;
		} else {
			$max -= mb_strlen( $block );
		}

		$blocks[] = $block;
		$blocks[] = ( $heading === null ? '' : "## {$heading}\n" ) . $line;
		$text     = [];
	}

	return $is_cut ? implode( "\n\n", array_filter( $blocks, fn ( string $block ): bool => $block !== '' ) ) : $template;
}

/**
 * Returns the template without the headings that only repeat a type's label; `sections()` names those sections by label anyway.
 *
 * A label heading under another heading is kept, or the token would take that heading's name.
 *
 * @param string                $template Template from `reconcile()`.
 * @param array<string, string> $labels   Labels of the listed types, keyed by token.
 * @return string
 */
function drop_label_headings( string $template, array $labels ): string {
	$kept = [];

	foreach ( explode( "\n", $template ) as $line ) {
		$token = token( $line );

		if ( $token !== null ) {
			$rest = $kept;

			if ( take_heading( $rest ) === ( $labels[ $token ] ?? '' ) && ! ends_with_heading( $rest ) ) {
				$kept = $rest === [] ? [] : [ ...$rest, '' ];
			}
		}

		$kept[] = $line;
	}

	return implode( "\n", $kept );
}

/**
 * Splits a template into header sections for its text and the list section of each token, named by the heading above it.
 *
 * A token with no heading directly above keeps the list's own heading. A token missing from
 * `$lists` stays as text, so run `reconcile()` first.
 *
 * @param string $template Template from `reconcile()`.
 * @param array  $lists    List sections keyed by token.
 * @return array[] Sections, in the shape described in inc/markdown.php.
 */
function sections( string $template, array $lists ): array {
	$sections = [];
	$text     = [];

	foreach ( explode( "\n", $template ) as $line ) {
		$token = token( $line );

		if ( $token === null || ! isset( $lists[ $token ] ) ) {
			$text[] = $line;
			continue;
		}

		$heading  = take_heading( $text );
		$sections = [ ...$sections, ...text_section( $text ) ];
		$section  = $lists[ $token ];

		if ( $heading !== null && $heading !== '' ) {
			$section['heading'] = $heading;
		}

		$sections[] = $section;
		$text       = [];
	}

	return [ ...$sections, ...text_section( $text ) ];
}

/**
 * Returns the token a line holds, or null when it is not a token line.
 *
 * @param string $line Line.
 * @return string|null
 */
function token( string $line ): ?string {
	return preg_match( TOKEN_LINE, $line, $matches ) ? $matches[1] : null;
}

/**
 * Whether the last line that is not blank is a heading that would name a token below it.
 *
 * @param string[] $lines Lines.
 * @return bool
 */
function ends_with_heading( array $lines ): bool {
	return take_heading( $lines ) !== null;
}

/**
 * Removes trailing blank lines and, when the last remaining line is a heading of level 2 to 6, that heading and the blank lines above it.
 *
 * @param string[] $lines Lines before a token, changed in place.
 * @return string|null The heading's text, or null when the last line is not such a heading.
 */
function take_heading( array &$lines ): ?string {
	drop_blank_tail( $lines );

	if ( $lines === [] || ! preg_match( HEADING_LINE, end( $lines ), $matches ) ) {
		return null;
	}

	array_pop( $lines );
	drop_blank_tail( $lines );

	return $matches[1];
}

/**
 * Removes blank lines from the end.
 *
 * @param string[] $lines Lines, changed in place.
 * @return void
 */
function drop_blank_tail( array &$lines ): void {
	while ( $lines !== [] && trim( end( $lines ) ) === '' ) {
		array_pop( $lines );
	}
}

/**
 * Returns the lines as a header section, or none when they are blank.
 *
 * @param string[] $lines Lines of the template's text.
 * @return array[]
 */
function text_section( array $lines ): array {
	$text = trim( implode( "\n", $lines ), "\n" );

	if ( trim( $text ) === '' ) {
		return [];
	}

	return [
		[
			'type' => 'header',
			'text' => $text,
		],
	];
}
