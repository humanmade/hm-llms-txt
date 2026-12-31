<?php
/**
 * Assembles the current site's llms.txt sections and renders them as Markdown.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Builder;

use LlmsTxt;
use LlmsTxt\Collector;
use LlmsTxt\List_Sections;
use LlmsTxt\Markdown;
use LlmsTxt\Settings;
use LlmsTxt\Template;
use LlmsTxt\Yoast;

defined( 'ABSPATH' ) || exit;

/**
 * The sentence under the site title in the default header.
 *
 * Not translated: the header is written unescaped, so a translation could add Markdown.
 */
const DEFAULT_HEADER_TEXT = 'This file lists the main content of this site for large language models (LLMs), with a link to each page and a short description of it.';

/**
 * Returns the current site's llms.txt sections, filtered, validated and escaped.
 *
 * @return array[]
 */
function sections(): array {
	$entries  = Template\entries( Collector\post_types(), Collector\taxonomies() );
	$lists    = array_map( list_section( ... ), $entries );
	$sections = [
		...Template\sections( template( $entries ), $lists ),
		[
			'type'    => 'list',
			// The llms.txt format gives an "Optional" section a fixed meaning, so it is not translated.
			'heading' => 'Optional',
			'links'   => List_Sections\sitemap_links(),
		],
	];
	$texts    = array_column( array_filter( $sections, fn ( array $section ): bool => $section['type'] === 'header' ), 'text' );

	/**
	 * Filters the llms.txt sections before they are escaped and rendered.
	 *
	 * Keep each post link's `post_id`: the post list shows a post as listed only through it.
	 *
	 * @param array[] $sections Sections, in the shape described in inc/markdown.php.
	 */
	$sections = (array) apply_filters( 'llms_txt_sections', $sections );
	// Header text is not escaped, so of the headers a filter returns only the template's own are kept.
	$sections = array_values( array_filter(
		$sections,
		fn ( $section ): bool => Markdown\is_valid_section( $section ) && ( $section['type'] !== 'header' || in_array( $section['text'], $texts, true ) )
	) );

	return Markdown\escape_sections( $sections );
}

/**
 * Returns the list section of a listed post type or taxonomy.
 *
 * @param array{kind: string, name: string, label: string} $entry Entry from `Template\entries()`.
 * @return array
 */
function list_section( array $entry ): array {
	return $entry['kind'] === 'post_type'
		? List_Sections\post_type_section( $entry['name'] )
		: List_Sections\taxonomy_section( $entry['name'] );
}

/**
 * Renders escaped sections as the llms.txt text.
 *
 * @param array[] $sections Sections from `sections()`.
 * @return string
 */
function render( array $sections ): string {
	$markdown = Markdown\render( $sections );

	/**
	 * Filters the rendered llms.txt text. It is already escaped, so a callback escapes what it adds.
	 *
	 * A post removed here still shows as listed in the post list; remove posts in `llms_txt_sections`.
	 *
	 * @param string $markdown llms.txt text.
	 * @param int    $blog_id  Site ID.
	 */
	return (string) apply_filters( 'llms_txt_content', $markdown, get_current_blog_id() );
}

/**
 * Returns the IDs of the posts linked from the sections, so the post list can show what the file lists.
 *
 * @param array[] $sections Sections from `sections()`.
 * @return int[]
 */
function post_ids( array $sections ): array {
	$ids = [];

	foreach ( $sections as $section ) {
		foreach ( $section['links'] ?? [] as $link ) {
			if ( is_int( $link['post_id'] ?? null ) ) {
				$ids[] = $link['post_id'];
			}
		}
	}

	return array_values( array_unique( $ids ) );
}

/**
 * Returns the template on Settings → llms.txt, or the default, with one token line per listed type.
 *
 * @param array<string, array{kind: string, name: string, label: string}> $entries Entries from `Template\entries()`.
 * @return string Markdown with token lines.
 */
function template( array $entries ): string {
	$saved = (string) Settings\get( 'template' );

	return Template\reconcile( $saved !== '' ? $saved : default_header(), labels( $entries ) );
}

/**
 * Returns each entry's label keyed by its token.
 *
 * @param array<string, array{kind: string, name: string, label: string}> $entries Entries from `Template\entries()`.
 * @return array<string, string>
 */
function labels( array $entries ): array {
	return array_map( fn ( array $entry ): string => $entry['label'], $entries );
}

/**
 * Returns the header used until the site saves one: the site title as a heading, then a sentence explaining the file.
 *
 * A site with no title is headed by its home URL's host, since llms.txt files start with a
 * heading. Returned cleaned, so the settings form can tell an unchanged default by comparing.
 *
 * @return string Markdown.
 */
function default_header(): string {
	$title = Markdown\escape_text( wp_strip_all_tags( get_bloginfo( 'name' ) ) );

	if ( $title === '' ) {
		$title = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	return Markdown\clean_block( "# {$title}\n\n" . DEFAULT_HEADER_TEXT );
}

/**
 * Returns a hash of what shapes the file but fires no change hook on this site.
 *
 * A plugin upgrade, the SEO plugin's deactivation, or a theme or plugin that changes the
 * listed post types or taxonomies, their tokens, a listed type's limit or age cutoff, or a
 * taxonomy's number of terms through their filters. Network-wide plugin changes and deploys fire nothing here.
 * Labels are left out: they are translated, so requests in different languages would keep rebuilding the file.
 *
 * @return string
 */
function inputs(): string {
	$post_types = Collector\post_types();
	$taxonomies = Collector\taxonomies();

	return md5( (string) wp_json_encode( [
		LlmsTxt\VERSION,
		Yoast\is_active(),
		array_map( fn ( array $entry ): array => [ $entry['kind'], $entry['name'] ], Template\entries( $post_types, $taxonomies ) ),
		array_map( fn ( string $post_type ): array => [ Collector\limit( $post_type ), Collector\max_age( $post_type ) ], $post_types ),
		array_map( Collector\terms_per_taxonomy( ... ), $taxonomies ),
	] ) );
}
