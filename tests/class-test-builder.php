<?php
/**
 * Builder tests: the rendered file is the plugin's output contract.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Builder;
use LlmsTxt\List_Sections;
use LlmsTxt\Settings;
use LlmsTxt\Template;
use LlmsTxt\Yoast;
use WPSEO_Options;
use WP_UnitTestCase;

/**
 * Builder tests.
 */
class Test_Builder extends WP_UnitTestCase {

	/**
	 * The expected llms.txt for the fixture site.
	 *
	 * `{home}` is the site's home URL.
	 */
	private const GOLDEN = <<<'MARKDOWN'
	# Acme News

	This file lists the main content of this site for large language models (LLMs), with a link to each page and a short description of it.

	## Pages
	- [About]({home}/about/)
	- [Contact]({home}/contact/): Get in touch.

	## Posts
	- [First *post*]({home}/first-post/): Use *stars* & (links).
	- [Second]({home}/second/)
	- [Third]({home}/third/)

	## Categories
	- [Tips & (Tricks)]({home}/category/tips/)

	## Optional
	- [Sitemap index]({home}/sitemap_index.xml)

	MARKDOWN;

	/**
	 * Clears the SEO plugin's static option cache; the database changes roll back on their own.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		WPSEO_Options::clear_cache();

		// The base test case resets neither for a plugin suite, so later tests would inherit pretty permalinks.
		$this->set_permalink_structure( '' );
		create_initial_taxonomies();

		parent::tear_down();
	}

	/**
	 * A fixture site renders byte for byte as GOLDEN.
	 *
	 * Covers section order, prefixes, blank lines, empty sections left out, escaping of
	 * titles, excerpts and term names, stripped HTML, and the sitemap link.
	 *
	 * @return void
	 */
	public function test_build_matches_the_golden_file(): void {
		// Pretty permalinks keep post and term IDs, which change between runs, out of the URLs.
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		update_option( 'blogname', 'Acme News' );
		update_option( 'blogdescription', 'News & views' );
		$category    = self::factory()->category->create( [
			'name' => 'Tips & [Tricks]',
			'slug' => 'tips',
		] );
		$in_category = [ 'post_category' => [ $category ] ];

		$this->ticked_post( '-1 day', [
			'post_type'  => 'page',
			'post_title' => 'About',
			'post_name'  => 'about',
		] );
		$this->ticked_post( '-2 days', [
			'post_type'    => 'page',
			'post_title'   => 'Contact',
			'post_name'    => 'contact',
			'post_excerpt' => 'Get <strong>in</strong> touch.',
		] );
		$this->ticked_post( '-1 day', $in_category + [
			'post_title'   => 'First <em>*post*</em>',
			'post_name'    => 'first-post',
			'post_excerpt' => 'Use *stars* &amp; [links].',
		] );
		$this->ticked_post( '-2 days', $in_category + [
			'post_title' => 'Second',
			'post_name'  => 'second',
		] );
		$this->ticked_post( '-3 days', $in_category + [
			'post_title' => 'Third',
			'post_name'  => 'third',
		] );
		self::factory()->post->create( $in_category + [ 'post_title' => 'Unticked' ] );

		$expected = str_replace( '{home}', untrailingslashit( home_url() ), self::GOLDEN );

		$this->assertSame( $expected, Builder\render( Builder\sections() ) );
	}

	/**
	 * Until a header is saved, it is the site title, with brackets turned into parentheses, and the sentence explaining the file.
	 *
	 * @return void
	 */
	public function test_default_header_shows_the_site_title(): void {
		update_option( 'blogname', 'Acme [Co]' );

		$this->assertStringStartsWith( "# Acme (Co)\n\n" . Builder\DEFAULT_HEADER_TEXT . "\n\n", Builder\render( Builder\sections() ) );
	}

	/**
	 * A site title with `<` or `&` keeps its whole default header.
	 *
	 * @return void
	 */
	public function test_default_header_keeps_a_title_with_angle_brackets(): void {
		update_option( 'blogname', 'I <3 tea & Q<b' );

		$this->assertStringStartsWith( "# I <3 tea & Q<b\n\n" . Builder\DEFAULT_HEADER_TEXT . "\n\n", Builder\render( Builder\sections() ) );
	}

	/**
	 * A site with no title is headed by its home URL's host.
	 *
	 * @return void
	 */
	public function test_default_header_falls_back_to_the_host(): void {
		update_option( 'blogname', '' );

		$this->assertStringStartsWith( '# ' . wp_parse_url( home_url(), PHP_URL_HOST ) . "\n\n", Builder\render( Builder\sections() ) );
	}

	/**
	 * A saved header opens the file as written, Markdown included, and the tagline is never shown.
	 *
	 * @return void
	 */
	public function test_saved_header_is_written_as_saved(): void {
		update_option( 'blogdescription', 'Daily news' );
		$header = "# Acme\n\nWelcome to [Acme](https://acme.test), with *daily* news.\n\n- One\n- Two";
		update_option( Settings\OPTION, [ 'template' => $header ] );

		$markdown = Builder\render( Builder\sections() );

		$this->assertStringStartsWith( $header . "\n", $markdown );
		$this->assertStringNotContainsString( 'Daily news', $markdown );
	}

	/**
	 * A stored header loses tags, control characters and invisible characters when the file is built, even if it was written without the settings form's cleaning.
	 *
	 * @return void
	 */
	public function test_saved_header_is_cleaned(): void {
		add_filter( 'pre_option_' . Settings\OPTION, fn (): array => [ 'template' => "# Acme\x1B[2J\u{202E}<script>alert(1)</script>\r\nText" ] );

		$this->assertStringStartsWith( "# Acme[2J\nText\n", Builder\render( Builder\sections() ) );
	}

	/**
	 * A title directly above a token stays the title: it does not name the section, and removing the token leaves it.
	 *
	 * @return void
	 */
	public function test_title_above_a_token_stays_the_title(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\n{{posts}}" ] );

		$this->assertStringStartsWith( "# Acme\n\n## Posts\n- [Soup](", Builder\render( Builder\sections() ) );
		$this->assertSame( '# Acme', Template\reconcile( "# Acme\n\n{{posts}}", [] ) );
	}

	/**
	 * Removing a token at the top leaves no blank line, which cleaning would trim on the next save.
	 *
	 * @return void
	 */
	public function test_removing_the_first_token_leaves_no_blank_line(): void {
		$this->assertSame( 'Text', Template\reconcile( "{{gone}}\n \nText", [] ) );
	}

	/**
	 * A heading names the token below it across blank lines.
	 *
	 * @return void
	 */
	public function test_heading_names_a_token_across_a_blank_line(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\n## Recipes\n\n{{posts}}" ] );

		$this->assertStringStartsWith( "# Acme\n\n## Recipes\n- [Soup](", Builder\render( Builder\sections() ) );
	}

	/**
	 * A type whose REST base or name holds unusual characters gets a token the template recognises, so its line is not added twice.
	 *
	 * @return void
	 */
	public function test_unusual_names_get_a_usable_token(): void {
		register_post_type( 'item', [
			'public'    => true,
			'rest_base' => 'shop.items',
		] );
		register_post_type( 'part', [
			'public'    => true,
			'rest_base' => 'parts/(?P<id>x)',
		] );
		register_taxonomy( 'pa_größe', 'post' );
		register_taxonomy( 'two words', 'post' );

		$tokens = array_keys( Template\entries( [ 'item', 'part' ], [ 'pa_größe', 'two words' ] ) );

		unregister_post_type( 'item' );
		unregister_post_type( 'part' );
		unregister_taxonomy( 'pa_größe' );
		unregister_taxonomy( 'two words' );

		$this->assertSame( [ 'shop.items', 'part', 'pa_größe', 'taxonomy-two%20words' ], $tokens );

		$labels = array_fill_keys( $tokens, 'Label' );
		$once   = Template\reconcile( '# Acme', $labels );

		$this->assertSame( $once, Template\reconcile( $once, $labels ) );
	}

	/**
	 * Types sharing a REST base or name each keep the same token whichever of them are listed, so ticking one cannot take over another's line.
	 *
	 * @return void
	 */
	public function test_shared_token_does_not_depend_on_what_is_listed(): void {
		register_post_type( 'event', [
			'public'    => true,
			'rest_base' => 'events',
		] );
		register_taxonomy( 'events', 'post' );

		$alone = array_keys( Template\entries( [], [ 'events' ] ) );
		$both  = array_keys( Template\entries( [ 'event' ], [ 'events' ] ) );

		unregister_post_type( 'event' );
		unregister_taxonomy( 'events' );

		$this->assertSame( [ 'taxonomy-events' ], $alone );
		$this->assertSame( [ 'post-type-event', 'taxonomy-events' ], $both );
	}

	/**
	 * The heading above a token renames that section, at any level below the title's, and sections follow the template's order.
	 *
	 * @return void
	 */
	public function test_template_heading_renames_and_orders_sections(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		$this->ticked_post( '-1 day', [
			'post_type'  => 'page',
			'post_title' => 'About',
		] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\n### Recipes\n{{posts}}\n\n## Pages\n{{pages}}" ] );

		$markdown = Builder\render( Builder\sections() );

		$this->assertStringContainsString( "## Recipes\n- [Soup](", $markdown );
		$this->assertStringNotContainsString( '## Posts', $markdown );
		$this->assertLessThan( strpos( $markdown, '## Pages' ), strpos( $markdown, '## Recipes' ) );
	}

	/**
	 * A token with no heading directly above keeps the type's label, and text between tokens stays where it was written.
	 *
	 * @return void
	 */
	public function test_token_without_heading_keeps_the_label(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\nIntro\n\n{{posts}}\n\nBetween\n\n## Pages\n{{pages}}" ] );

		$this->assertStringStartsWith( "# Acme\n\nIntro\n\n## Posts\n- [Soup](", Builder\render( Builder\sections() ) );
		$this->assertStringContainsString( ")\n\nBetween\n\n## Categories\n", Builder\render( Builder\sections() ) );
	}

	/**
	 * A listed type missing from the template is added at the bottom, under its label and before Optional.
	 *
	 * @return void
	 */
	public function test_missing_token_is_added_at_the_bottom(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\nIntro" ] );

		$markdown = Builder\render( Builder\sections() );

		$this->assertStringStartsWith( "# Acme\n\nIntro\n\n## Posts\n- [Soup](", $markdown );
		$this->assertLessThan( strpos( $markdown, '## Optional' ), strpos( $markdown, '## Posts' ) );
	}

	/**
	 * A token of a type that is not listed is removed with its heading, and a repeated token is written once.
	 *
	 * @return void
	 */
	public function test_unlisted_and_repeated_tokens_are_removed(): void {
		$this->ticked_post( '-1 day', [ 'post_title' => 'Soup' ] );
		update_option( Settings\OPTION, [ 'template' => "# Acme\n\n## Gone\n{{nothing}}\n\n## Posts\n{{posts}}\n\n## Again\n{{posts}}\n\nAfter" ] );

		$markdown = Builder\render( Builder\sections() );

		$this->assertStringNotContainsString( 'Gone', $markdown );
		$this->assertStringNotContainsString( 'Again', $markdown );
		$this->assertStringNotContainsString( '{{', $markdown );
		$this->assertStringContainsString( "\n\nAfter\n", $markdown );
		$this->assertSame( 1, substr_count( $markdown, '[Soup]' ) );
	}

	/**
	 * The Optional section links the sitemap until the site turns it off.
	 *
	 * @return void
	 */
	public function test_optional_section_follows_its_setting(): void {
		$this->assertStringContainsString( "## Optional\n- [Sitemap index](", Builder\render( Builder\sections() ) );

		update_option( Settings\OPTION, [ 'show_sitemap' => false ] );

		$this->assertStringNotContainsString( '## Optional', Builder\render( Builder\sections() ) );
	}

	/**
	 * Sections a filter adds are kept only if well formed, and a filter cannot replace the header with unescaped text.
	 *
	 * @return void
	 */
	public function test_malformed_or_injected_sections_from_the_filter_are_dropped(): void {
		add_filter( 'llms_txt_sections', fn ( array $sections ): array => array_merge( $sections, [
			'not a section',
			[
				'type'    => 'list',
				'heading' => 'Malformed',
				'links'   => [ [ 'text' => 'No URL' ] ],
			],
			[
				'type' => 'header',
				'text' => "## Injected\n- [x](javascript:alert(1))",
			],
			[
				'type'    => 'list',
				'heading' => 'Extra',
				'links'   => [
					[
						'text'        => 'Kept',
						'url'         => 'https://example.org/kept/',
						'description' => '',
					],
				],
			],
		] ) );

		$markdown = Builder\render( Builder\sections() );

		$this->assertStringNotContainsString( 'Injected', $markdown );
		$this->assertStringNotContainsString( 'Malformed', $markdown );
		$this->assertStringContainsString( "## Extra\n- [Kept](https://example.org/kept/)", $markdown );
	}

	/**
	 * A link's description is the SEO meta description, then the excerpt, then nothing.
	 *
	 * @return void
	 */
	public function test_link_description_prefers_the_seo_description_then_the_excerpt(): void {
		$both = $this->ticked_post( '-1 day', [ 'post_excerpt' => 'From the excerpt' ] );
		update_post_meta( $both, Yoast\META_DESCRIPTION, 'From the SEO plugin' );
		$excerpt_only = $this->ticked_post( '-2 days', [ 'post_excerpt' => 'Only an excerpt' ] );
		$neither      = $this->ticked_post( '-3 days' );

		$this->assertSame( 'From the SEO plugin', List_Sections\link_description( get_post( $both ) ) );
		$this->assertSame( 'Only an excerpt', List_Sections\link_description( get_post( $excerpt_only ) ) );
		$this->assertSame( '', List_Sections\link_description( get_post( $neither ) ) );

		add_filter( 'llms_txt_use_yoast', '__return_false' );

		$this->assertSame( 'From the excerpt', List_Sections\link_description( get_post( $both ) ) );
	}

	/**
	 * A description returned by `llms_txt_link_description` is escaped like any other.
	 *
	 * @return void
	 */
	public function test_filtered_link_description_is_escaped(): void {
		$this->ticked_post( '-1 day' );
		add_filter( 'llms_txt_link_description', fn (): string => 'See [this](https://evil.test)' );

		$this->assertStringContainsString( ': See (this)(https://evil.test)', Builder\render( Builder\sections() ) );
	}

	/**
	 * The version constant matches the plugin header, so the inputs hash changes on upgrade without reading the file.
	 *
	 * @return void
	 */
	public function test_version_constant_matches_the_header(): void {
		$this->assertSame( get_file_data( LlmsTxt\PLUGIN_FILE, [ 'version' => 'Version' ] )['version'], LlmsTxt\VERSION );
	}

	/**
	 * Creates a published, ticked post dated relative to now, with no excerpt unless given one.
	 *
	 * @param string $age  strtotime() offset for the post date, such as `-2 days`.
	 * @param array  $args Post fields overriding the factory defaults.
	 * @return int Post ID.
	 */
	private function ticked_post( string $age, array $args = [] ): int {
		$post_id = self::factory()->post->create( $args + [
			'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( $age ) ),
			'post_excerpt' => '',
		] );
		update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );

		return $post_id;
	}
}
