<?php
/**
 * Escaping tests: unescaped text or URLs corrupt link syntax for every consumer.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt\Markdown;
use WP_UnitTestCase;

/**
 * Markdown escaping tests.
 */
class Test_Markdown extends WP_UnitTestCase {

	/**
	 * Markdown characters other than square brackets are left as written, so the file shows no backslashes.
	 *
	 * @return void
	 */
	public function test_escape_text_leaves_other_markdown_characters_as_written(): void {
		$this->assertSame( '-#*+`._()!&<>{}|~=\\', Markdown\escape_text( '-#*+`._()!&<>{}|~=\\' ) );
	}

	/**
	 * Square brackets become parentheses, so text can neither open a link nor close one.
	 *
	 * @return void
	 */
	public function test_escape_text_turns_square_brackets_into_parentheses(): void {
		$this->assertSame( 'Guide (2026 edition)', Markdown\escape_text( 'Guide [2026 edition]' ) );
	}

	/**
	 * A title written to close its link early cannot point the listed post at another URL.
	 *
	 * @return void
	 */
	public function test_link_text_cannot_change_the_link_target(): void {
		$sections = Markdown\escape_sections( [
			[
				'type'    => 'list',
				'heading' => 'Posts',
				'links'   => [
					[
						'text'        => 'Foo](https://evil.example) [x',
						'url'         => 'https://example.org/foo/',
						'description' => 'See [here](https://evil.example)',
					],
				],
			],
		] );

		$this->assertSame(
			"## Posts\n- [Foo)(https://evil.example) (x](https://example.org/foo/): See (here)(https://evil.example)\n",
			Markdown\render( $sections )
		);
	}

	/**
	 * A header block keeps its lines and Markdown, normalises line endings, and loses tags, control characters and invisible characters.
	 *
	 * @return void
	 */
	public function test_clean_block_keeps_lines_and_markdown(): void {
		$this->assertSame(
			"# Title\n\n- [Link](https://example.org)\n*Text*",
			Markdown\clean_block( "  # Title\r\n\r\n- [Link](https://example.org)\r*Te\u{200B}xt*<em></em>\x07  " )
		);
	}

	/**
	 * A tag hidden by a control character is still removed, so cleaning twice gives the same text.
	 *
	 * @return void
	 */
	public function test_clean_block_strips_tags_hidden_by_control_characters(): void {
		$this->assertSame( 'x', Markdown\clean_block( "<\x0Bscript>alert(1)<\x0B/script>x" ) );
		$this->assertSame( '', Markdown\clean_block( '<<b>script>alert(1)<</b>/script>' ) );
	}

	/**
	 * Text with a `<` that starts no tag is kept whole.
	 *
	 * @return void
	 */
	public function test_clean_block_keeps_text_that_starts_no_tag(): void {
		$this->assertSame( "I <3 tea, a < b > c\nQ<b", Markdown\clean_block( "I <3 tea, a < b > c\nQ<b" ) );
	}

	/**
	 * Entities are decoded, so `&amp;` becomes `&`.
	 *
	 * @return void
	 */
	public function test_escape_text_decodes_entities(): void {
		$this->assertSame( 'Tom & Jerry\'s', Markdown\escape_text( 'Tom &amp; Jerry&#039;s' ) );
	}

	/**
	 * A tag or autolink written as entities is removed after decoding, so it cannot reach the file as live HTML; a lone `<` stays.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_tags_written_as_entities(): void {
		$this->assertSame( 'Hi', Markdown\escape_text( '&lt;img src=x onerror=alert(1)&gt;Hi' ) );
		$this->assertSame( 'Go', Markdown\escape_text( 'Go&lt;javascript:alert(1)&gt;' ) );
		$this->assertSame( 'a < b', Markdown\escape_text( 'a &lt; b' ) );
	}

	/**
	 * A header link or reference definition with a scheme other than http, https or mailto points to `#`, however its scheme is disguised.
	 *
	 * @return void
	 */
	public function test_clean_block_neutralises_unsafe_link_targets(): void {
		$this->assertSame( '[x](#)', Markdown\clean_block( '[x](javascript:alert)' ) );
		$this->assertSame( '[x](#)', Markdown\clean_block( '[x](JaVa&#x09;Script&colon;alert)' ) );
		$this->assertSame( '[x]()', Markdown\clean_block( '[x](<data:text/html,hi>)' ), 'An angle-bracketed target starting with a letter is stripped as a tag.' );
		$this->assertSame( '[x]( # )', Markdown\clean_block( '[x]( data:text/html,hi )' ) );
		$this->assertSame( "[id]: #\n\nSee [x][id]", Markdown\clean_block( "[id]: vbscript:msgbox\n\nSee [x][id]" ) );
	}

	/**
	 * A reference definition is found with its URL on the next line, inside a blockquote or list, and with a bracket or line break in its label.
	 *
	 * @return void
	 */
	public function test_clean_block_finds_every_form_of_reference_definition(): void {
		$this->assertSame( "[id]:\n#", Markdown\clean_block( "[id]:\njavascript:x" ) );
		$this->assertSame( '> [id]: #', Markdown\clean_block( '> [id]: javascript:x' ) );
		$this->assertSame( "> [id]:\n> #", Markdown\clean_block( "> [id]:\n> javascript:x" ) );
		$this->assertSame( '- 1. [id]: #', Markdown\clean_block( '- 1. [id]: javascript:x' ) );
		$this->assertSame( '[a\]b]: #', Markdown\clean_block( '[a\]b]: javascript:x' ) );
		$this->assertSame( "[a\nb]: #", Markdown\clean_block( "[a\nb]: javascript:x" ) );
		$this->assertSame( "[x](\n> #)", Markdown\clean_block( "[x](\n> javascript:x)" ) );
	}

	/**
	 * Header links to http, https, mailto or a relative path are kept as written.
	 *
	 * @return void
	 */
	public function test_clean_block_keeps_safe_link_targets(): void {
		$text = "[a](https://example.org/x) [b](http://example.org) [c](mailto:hi@example.org) [d](/about) [e](#top)\n[id]: https://example.org";

		$this->assertSame( $text, Markdown\clean_block( $text ) );
	}

	/**
	 * Every line separator collapses to a space, so text cannot start a new heading or
	 * list line; multibyte characters such as "Å" (bytes C3 85) survive the collapse.
	 *
	 * @return void
	 */
	public function test_escape_text_cannot_start_a_new_markdown_line(): void {
		$this->assertSame(
			'Title ## Injected - (x)(https://evil.test) ~~~ Å end',
			Markdown\escape_text( "Title\n## Injected\r\n- [x](https://evil.test)\u{2028}~~~ Å\x0Bend" )
		);
	}

	/**
	 * Control characters such as terminal escape codes are removed.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_control_characters(): void {
		$this->assertSame( 'Title(2J', Markdown\escape_text( "Title\x1B[2J\x00\x7F" ) );
	}

	/**
	 * Invisible characters that can reorder or hide text from a human reviewer are removed.
	 *
	 * Bidi overrides and isolates, zero-width space, word joiner, byte order mark, and the
	 * tag characters that hide instructions from people but not from LLMs.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_invisible_characters(): void {
		$text = "Pay\u{202E}lacol\u{2066}x\u{2069}\u{200B}y\u{2060}z\u{FEFF}\u{E0049}\u{E0067}\u{E007F}";

		$this->assertSame( 'Paylacolxyz', Markdown\escape_text( $text ) );
	}

	/**
	 * Invisible operators, deprecated format characters and interlinear annotations are removed: real text has no use for them.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_unused_format_characters(): void {
		$text = "a\u{2061}\u{2064}b\u{206A}\u{206F}c\u{FFF9}hidden\u{FFFB}d";

		$this->assertSame( 'abchiddend', Markdown\escape_text( $text ) );
	}

	/**
	 * Invalid UTF-8 around an invisible character cannot rebuild one once the inner copy is removed.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_invisible_characters_nested_in_invalid_utf8(): void {
		$this->assertSame( 'xy', Markdown\escape_text( "x\xE2\xE2\x80\x8B\x80\x8By" ) );
		$this->assertSame( 'xy', Markdown\escape_text( "x\xF3\xA0\xF3\xA0\x81\x81\x81\x81y" ) );
	}

	/**
	 * Invisible characters written as HTML entities are decoded first, then removed.
	 *
	 * @return void
	 */
	public function test_escape_text_removes_invisible_characters_written_as_entities(): void {
		$this->assertSame( 'abc', Markdown\escape_text( 'a&#x202E;b&#xE0041;c' ) );
	}

	/**
	 * The visible characters next to each removed range are kept.
	 *
	 * Narrow no-break space (French and Mongolian), the first character after the tag block,
	 * and the object replacement character.
	 *
	 * @return void
	 */
	public function test_escape_text_keeps_the_neighbours_of_removed_ranges(): void {
		$text = "a\u{202F}b\u{E0080}c\u{FFFC}d";

		$this->assertSame( $text, Markdown\escape_text( $text ) );
	}

	/**
	 * The zero-width joiners that Persian, Indic scripts and emoji sequences need are kept.
	 *
	 * @return void
	 */
	public function test_escape_text_keeps_joiners_that_scripts_need(): void {
		$persian = "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}";
		$emoji   = "\u{1F469}\u{200D}\u{1F4BB}";

		$this->assertSame( "$persian $emoji", Markdown\escape_text( "$persian $emoji" ) );
	}

	/**
	 * Characters that would end a link target early are encoded or removed.
	 *
	 * @return void
	 */
	public function test_escape_url_encodes_characters_that_end_a_link_target(): void {
		$this->assertSame(
			'https://example.com/a%20b%28c%29d',
			Markdown\escape_url( 'https://example.com/a b(c)\\d' )
		);
	}

	/**
	 * A `clean_url` filter cannot smuggle a non-http(s) URL or a line break past escaping.
	 *
	 * @return void
	 */
	public function test_escape_url_rejects_a_hostile_clean_url_result(): void {
		add_filter( 'clean_url', fn (): string => "javascript:x)\n# Pwn" );

		$this->assertSame( '', Markdown\escape_url( 'https://example.com/' ) );
	}

	/**
	 * A link whose URL is not http(s) is dropped, not rendered.
	 *
	 * @return void
	 */
	public function test_escape_sections_drops_links_with_an_unsafe_scheme(): void {
		$section = [
			'type'    => 'list',
			'heading' => 'Posts',
			'links'   => [
				[
					'text'        => 'Bad',
					'url'         => 'javascript:alert(1)',
					'description' => '',
				],
				[
					'text'        => 'Good',
					'url'         => 'https://example.com/good/',
					'description' => '',
				],
			],
		];

		$escaped = Markdown\escape_sections( [ $section ] );

		$this->assertSame( [ 'https://example.com/good/' ], array_column( $escaped[0]['links'], 'url' ) );
	}
}
