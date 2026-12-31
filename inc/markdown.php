<?php
/**
 * Escapes and renders llms.txt sections as Markdown.
 *
 * Runs no queries and registers no hooks; `escape_url()` applies core's `clean_url` filter
 * through `esc_url_raw()`. Callers pass in plain arrays. A section is one of:
 *
 * - `[ 'type' => 'header', 'text' => string ]`: Markdown written as given, after `clean_block()`
 * - `[ 'type' => 'list', 'heading' => string, 'links' => array<array{text: string, url: string, description: string, post_id?: int}> ]`
 *
 * A post's link carries its `post_id`, which the post list reads to show what was listed.
 * Escaping keeps it, and any other extra key; rendering ignores them.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Markdown;

defined( 'ABSPATH' ) || exit;

const PREFIXES = [
	'header' => '',
	'list'   => '## ',
];

/**
 * Returns the text as one line of plain text that cannot start a Markdown line or form a link.
 *
 * Entities are decoded first, so an invisible character or a tag written as entities is
 * removed with the others. Line breaks collapse to spaces, so text cannot start a new heading or
 * list line. Square brackets become parentheses, so text cannot open a link or close the
 * link it sits in. Every other character is left as written: backslash escapes would show
 * in the file, and mid-line the others can at most add emphasis or code formatting.
 *
 * @param string $text Plain text. Strip tags from HTML sources before passing them in.
 * @return string
 */
function escape_text( string $text ): string {
	$text = remove_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	// Control characters other than whitespace, such as terminal escape codes, have no place in the file.
	$text = remove_invisible( (string) preg_replace( '/[\x00-\x08\x0E-\x1F\x7F]/', '', $text ) );
	// Byte-wise, not /u: invalid UTF-8 would make a /u pattern return null. \v is avoided
	// because without /u it matches the byte 0x85 inside characters such as "Å".
	$text = trim( (string) preg_replace( '/(?:[\t\n\x0B\x0C\r ]|\xC2\x85|\xE2\x80[\xA8\xA9])+/', ' ', $text ) );

	return str_replace( [ '[', ']' ], [ '(', ')' ], $text );
}

/**
 * Returns Markdown an admin wrote, such as the header, with its lines and syntax kept.
 *
 * Line endings become `\n`, control and invisible characters are removed as in
 * `escape_text()`, then tags are stripped, so none can hide behind a removed character.
 * A link or reference definition whose URL has a scheme other than http, https or mailto
 * points to `#` instead. The admin's Markdown is otherwise left as written.
 *
 * @param string $text Markdown.
 * @return string
 */
function clean_block( string $text ): string {
	$text = str_replace( [ "\r\n", "\r" ], "\n", $text );
	$text = remove_tags( remove_invisible( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text ) ) );

	/*
	 * An inline link's target, `[text](url`, or a reference definition's, `[id]: url`. A
	 * definition can sit in a blockquote or list, and either URL can start on the next line.
	 */
	$text = (string) preg_replace_callback(
		'/(\]\([\s>]*<?|^(?:[ \t]*(?:>|[-+*]|\d{1,9}[.)]))*+[ \t]*\[(?:\\\\.|[^\]\\\\])++\]:[ \t]*(?:\n[ \t>]*)?<?)([^\s)>]+)/m',
		fn ( array $m ): string => $m[1] . ( is_safe_link_target( $m[2] ) ? $m[2] : '#' ),
		$text
	);

	return trim( $text );
}

/**
 * Returns the text without HTML tags, comments, or the contents of script and style elements.
 *
 * Only a `<` followed by a letter, `/`, `!` or `?` starts a tag: `strip_tags()` would also
 * delete "<3 tea" or "a < b > c". An autolink such as `<javascript:…>` starts with a letter,
 * so it goes too. Stripping repeats until nothing changes, so a tag split by another tag
 * cannot re-form.
 *
 * @param string $text Text.
 * @return string
 */
function remove_tags( string $text ): string {
	do {
		$before = $text;
		$text   = (string) preg_replace( [ '@<(script|style)\b[^>]*>.*?</\1\s*>@is', '@</?[a-z!?][^<>]*>@i' ], '', $text );
	} while ( $text !== $before );

	return $text;
}

/**
 * Whether a Markdown link target is relative or uses http, https or mailto.
 *
 * Markdown readers decode entities in link targets and browsers ignore whitespace and control
 * characters in a scheme, so both are removed before the scheme is read: `java&#x09;script:`
 * is still caught.
 *
 * @param string $target Link target as written.
 * @return bool
 */
function is_safe_link_target( string $target ): bool {
	$target = (string) preg_replace( '/[\x00-\x20\x7F]+/', '', html_entity_decode( $target, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

	if ( ! preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $target, $scheme ) ) {
		return true;
	}

	return in_array( strtolower( $scheme[1] ), [ 'http', 'https', 'mailto' ], true );
}

/**
 * Removes invisible characters that reorder or hide text from a human reviewer.
 *
 * Zero-width space, bidi embeddings, overrides and isolates, word joiner, invisible
 * operators, deprecated format characters, byte order mark, interlinear annotations, and
 * tag characters U+E0000 to U+E007F. ZWNJ and ZWJ stay: Persian, Indic scripts and emoji
 * need them. Matched as UTF-8 bytes, so invalid UTF-8 cannot null the text, and repeated
 * until nothing matches, so invalid bytes around one cannot rebuild another.
 *
 * @param string $text Text.
 * @return string
 */
function remove_invisible( string $text ): string {
	do {
		$before = $text;
		$text   = (string) preg_replace( '/\xE2\x80[\x8B\xAA-\xAE]|\xE2\x81[\xA0-\xA4\xA6-\xAF]|\xEF\xBB\xBF|\xEF\xBF[\xB9-\xBB]|\xF3\xA0[\x80\x81][\x80-\xBF]/', '', $text );
	} while ( $text !== $before );

	return $text;
}

/**
 * Returns an http(s) URL safe for a Markdown link target, or an empty string for any other scheme.
 *
 * `esc_url_raw()` rejects other schemes, strips line breaks and encodes spaces; it leaves
 * parentheses, which would end the link target early, so those are encoded here. Its
 * `clean_url` filter can return anything, and it passes relative URLs, so the result is
 * checked again: only an absolute http(s) URL with no spaces or control characters is kept.
 *
 * @param string $url URL.
 * @return string
 */
function escape_url( string $url ): string {
	$url = str_replace( [ '(', ')' ], [ '%28', '%29' ], esc_url_raw( $url, [ 'http', 'https' ] ) );

	return preg_match( '#^https?://[^\x00-\x20\x7F]+$#i', $url ) ? $url : '';
}

/**
 * Whether a value has the shape of a section, as described in the file header.
 *
 * Sections can come from a filter; a malformed one would throw a TypeError under
 * strict types in the functions below.
 *
 * @param mixed $section Possible section.
 * @return bool
 */
function is_valid_section( $section ): bool {
	if ( ! is_array( $section ) ) {
		return false;
	}

	return match ( $section['type'] ?? null ) {
		'header' => is_string( $section['text'] ?? null ),
		'list' => is_string( $section['heading'] ?? null )
			&& is_array( $section['links'] ?? null )
			&& array_filter( $section['links'], is_valid_link( ... ) ) === $section['links'],
		default => false,
	};
}

/**
 * Whether a value has the shape of a link: string text, URL and description.
 *
 * @param mixed $link Possible link.
 * @return bool
 */
function is_valid_link( $link ): bool {
	return is_array( $link )
		&& is_string( $link['text'] ?? null )
		&& is_string( $link['url'] ?? null )
		&& is_string( $link['description'] ?? null );
}

/**
 * Escapes the text and URLs of every list section, cleans the header, and drops links with an unsafe URL.
 *
 * @param array[] $sections Sections, in the shape described in the file header.
 * @return array[]
 */
function escape_sections( array $sections ): array {
	return array_map( escape_section( ... ), $sections );
}

/**
 * Escapes one section.
 *
 * @param array $section Section, in the shape described in the file header.
 * @return array
 */
function escape_section( array $section ): array {
	if ( $section['type'] === 'header' ) {
		$section['text'] = clean_block( $section['text'] );
		return $section;
	}

	$links = [];

	foreach ( $section['links'] as $link ) {
		$url = escape_url( $link['url'] );

		// A filter can add any URL; a link whose scheme was rejected is left out rather than rendered empty.
		if ( $url === '' ) {
			continue;
		}

		$link['text']        = escape_text( $link['text'] );
		$link['url']         = $url;
		$link['description'] = escape_text( $link['description'] );
		$links[]             = $link;
	}

	$section['heading'] = escape_text( $section['heading'] );
	$section['links']   = $links;

	return $section;
}

/**
 * Renders escaped sections as the llms.txt body, one blank line between sections.
 *
 * Sections that render empty are skipped, so an empty list leaves no heading behind.
 *
 * @param array[] $sections Escaped sections, in the shape described in the file header.
 * @return string
 */
function render( array $sections ): string {
	$rendered = [];

	foreach ( $sections as $section ) {
		$body = $section['type'] === 'list' ? render_list( $section ) : $section['text'];

		if ( $body !== '' ) {
			$rendered[] = PREFIXES[ $section['type'] ] . $body . "\n";
		}
	}

	return implode( "\n", $rendered );
}

/**
 * Renders a list section's heading and links, or an empty string when it has no links.
 *
 * @param array $section List section.
 * @return string
 */
function render_list( array $section ): string {
	if ( empty( $section['links'] ) ) {
		return '';
	}

	$lines = [ $section['heading'] ];

	foreach ( $section['links'] as $link ) {
		$description = $link['description'] !== '' ? ': ' . $link['description'] : '';
		$lines[]     = '- [' . $link['text'] . '](' . $link['url'] . ')' . $description;
	}

	return implode( "\n", $lines );
}
