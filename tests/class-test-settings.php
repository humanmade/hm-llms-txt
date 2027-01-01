<?php
/**
 * Settings tests: what the settings change, the private-site gate, and validation of admin input.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Tests;

use LlmsTxt;
use LlmsTxt\Builder;
use LlmsTxt\Collector;
use LlmsTxt\Routing;
use LlmsTxt\Scheduler;
use LlmsTxt\Settings;
use LlmsTxt\Settings_Page;
use LlmsTxt\Storage;
use WPSEO_Options;
use WP_UnitTestCase;

/**
 * Settings tests.
 */
class Test_Settings extends WP_UnitTestCase {

	/**
	 * The token lines a saved template gains when only posts are ticked.
	 */
	private const POST_LINES = "\n\n## Posts\n{{posts}}\n\n## Categories\n{{categories}}\n\n## Tags\n{{tags}}";

	/**
	 * The token lines a saved template gains while pages and posts are ticked, as they are by default.
	 */
	private const DEFAULT_LINES = "\n\n## Pages\n{{pages}}\n\n## Posts\n{{posts}}\n\n## Categories\n{{categories}}\n\n## Tags\n{{tags}}";

	/**
	 * Starts each test with no rebuild pending; the SEO plugin's first load schedules one before any test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
	}

	/**
	 * Removes support the test library does not reset between tests.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_post_type_support( 'attachment', 'custom-fields' );
		unregister_setting( Settings\GROUP, Settings\OPTION );
		WPSEO_Options::clear_cache();
		parent::tear_down();
	}

	/**
	 * The submitted template is cut to its maximum length before missing token lines are added, and the form sets the same limit on the field.
	 *
	 * @return void
	 */
	public function test_header_is_capped_in_length(): void {
		$saved = Settings\sanitize( [ 'template' => '# ' . str_repeat( 'é', Settings\MAX_TEMPLATE_LENGTH ) ] );

		$this->assertSame( '# ' . str_repeat( 'é', Settings\MAX_TEMPLATE_LENGTH - 2 ) . self::DEFAULT_LINES, $saved['template'] );
		$this->assertStringContainsString( 'maxlength="' . Settings\MAX_TEMPLATE_LENGTH . '"', $this->form() );
	}

	/**
	 * Cutting a long template drops only text: tokens past the cut keep their own headings, and saving the result again changes nothing.
	 *
	 * @return void
	 */
	public function test_long_template_keeps_its_tokens_and_headings(): void {
		$long  = str_repeat( 'x', Settings\MAX_TEMPLATE_LENGTH );
		$once  = Settings\sanitize( [ 'template' => "# Mine\n\n{$long}\n\n## Articles\n{{posts}}\n\nLost\n\n## Topics\n{{categories}}" ] );
		$twice = Settings\sanitize( $once );

		$this->assertSame(
			"# Mine\n\n" . str_repeat( 'x', Settings\MAX_TEMPLATE_LENGTH - 8 ) . "\n\n## Articles\n{{posts}}\n\n## Topics\n{{categories}}\n\n## Pages\n{{pages}}\n\n## Tags\n{{tags}}",
			$once['template']
		);
		$this->assertSame( $once, $twice );
	}

	/**
	 * A template the browser's limit allows is not cut, although the browser submits each line break as two characters.
	 *
	 * @return void
	 */
	public function test_line_breaks_count_once_towards_the_limit(): void {
		$template = "# Mine\n" . str_repeat( "abcd\n", 900 ) . 'The end';

		$saved = Settings\sanitize( [ 'template' => str_replace( "\n", "\r\n", $template ) ] );

		$this->assertSame( $template . self::DEFAULT_LINES, $saved['template'] );
	}

	/**
	 * The default template as the form shows it stays the default when saved with different post types ticked, so the file keeps following the site title.
	 *
	 * @dataProvider ticked_types
	 *
	 * @param string[] $ticked Post types ticked in the save.
	 * @return void
	 */
	public function test_unedited_form_stays_the_default_whatever_is_ticked( array $ticked ): void {
		register_post_type( 'recipe', [
			'public'       => true,
			'show_in_rest' => true,
			'label'        => 'Recipes',
			'supports'     => [ 'title', 'custom-fields' ],
		] );
		preg_match( '#<textarea[^>]*>(.*?)</textarea>#s', $this->form(), $matches );

		$saved = Settings\sanitize( [
			'template'   => htmlspecialchars_decode( $matches[1], ENT_QUOTES ),
			'post_types' => [ '', ...$ticked ],
		] );

		unregister_post_type( 'recipe' );

		$this->assertSame( '', $saved['template'] );
	}

	/**
	 * Post types ticked on a site that has pages and posts ticked by default.
	 *
	 * @return array<string, array{string[]}>
	 */
	public static function ticked_types(): array {
		return [
			'unchanged'       => [ [ 'page', 'post' ] ],
			'one added'       => [ [ 'page', 'post', 'recipe' ] ],
			'one removed'     => [ [ 'page' ] ],
			'one of each'     => [ [ 'page', 'recipe' ] ],
		];
	}

	/**
	 * An admin working in another language than the site's stores no heading that is only a type's label, so the build writes it in the site's language.
	 *
	 * @return void
	 */
	public function test_admin_in_another_language_does_not_store_labels(): void {
		add_filter( 'pre_determine_locale', fn (): string => 'de_DE' );

		$once = Settings\sanitize( [ 'template' => "# Mine\n\n## Pages\n{{pages}}\n\n## Articles\n{{posts}}\n\n## Categories\n{{categories}}" ] );

		$this->assertSame( "# Mine\n\n{{pages}}\n\n## Articles\n{{posts}}\n\n{{categories}}\n\n{{tags}}", $once['template'] );
		$this->assertSame( $once, Settings\sanitize( $once ) );
	}

	/**
	 * A label heading under another heading is stored in any language: without it, the token would take the heading above.
	 *
	 * @return void
	 */
	public function test_label_under_another_heading_is_stored(): void {
		add_filter( 'pre_determine_locale', fn (): string => 'de_DE' );

		$saved = Settings\sanitize( [ 'template' => "## About us\n\n## Pages\n{{pages}}" ] );

		$this->assertStringStartsWith( "## About us\n\n## Pages\n{{pages}}\n\n", $saved['template'] );
	}

	/**
	 * A ticked type whose plugin is gone is not listed, even while a theme still adds custom fields support for it.
	 *
	 * @return void
	 */
	public function test_unregistered_type_is_not_listed(): void {
		add_post_type_support( 'portfolio', 'custom-fields' );
		update_option( Settings\OPTION, [ 'post_types' => [ 'post', 'portfolio' ] ] );

		$listed = Collector\post_types();
		remove_post_type_support( 'portfolio', 'custom-fields' );

		$this->assertSame( [ 'post' ], $listed );
	}

	/**
	 * The page explains the file under its heading and links to the format's documentation.
	 *
	 * @return void
	 */
	public function test_page_links_to_the_documentation(): void {
		ob_start();
		Settings_Page\render_page();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '#<h1>llms\.txt</h1>\s*<p>\s*llms\.txt is a Markdown file#', $html );
		$this->assertStringContainsString( '<a href="https://llmstxt.org/">Read the llms.txt documentation</a>', $html );
	}

	/**
	 * With the SEO plugin's cornerstone feature off, the cornerstone switch is greyed out and a save keeps its stored value.
	 *
	 * @return void
	 */
	public function test_cornerstone_switch_is_disabled_while_the_seo_feature_is_off(): void {
		update_option( Settings\OPTION, [ 'use_cornerstone' => true ] );
		$html = $this->form();

		$this->assertDoesNotMatchRegularExpression( '/id="llms-txt-use-cornerstone" disabled/', $html );
		$this->assertStringContainsString( 'Shows Cornerstone content selected from Yoast', $html );
		$this->assertStringNotContainsString( 'Requires Cornerstone content', $html );

		WPSEO_Options::set( 'enable_cornerstone_content', false );
		$html = $this->form();

		$this->assertStringContainsString( '<select id="llms-txt-use-cornerstone" disabled', $html );
		$this->assertStringContainsString( '<input type="hidden" name="llms_txt_settings[use_cornerstone]" value="1">', $html );
		$this->assertStringContainsString( 'Requires Cornerstone content to be turned on in Yoast SEO.', $html );
		$this->assertStringNotContainsString( 'Shows Cornerstone content', $html );
	}

	/**
	 * A site's first save stores what the admin chose, although core sanitises that save twice.
	 *
	 * @return void
	 */
	public function test_first_site_save_keeps_the_admins_choices(): void {
		Settings\register();
		$listed   = self::factory()->category->create();
		$unlisted = self::factory()->category->create();

		update_option( Settings\OPTION, [
			'template'             => "# Mine\r\n\r\nText",
			'enabled'            => '0',
			'post_types'         => [ '', 'post' ],
			'posts_per_type'     => [
				'page' => '7',
				'post' => '3',
			],
			'shown_categories'   => [ (string) $listed, (string) $unlisted ],
			'listed_categories'  => [ (string) $listed ],
			'use_cornerstone'    => '1',
			'show_sitemap'       => '0',
			'serve_when_private' => '1',
			'complete'           => '1',
		] );

		$this->assertSame( [
			'post_types'          => [ 'post' ],
			'template'            => "# Mine\n\nText" . self::POST_LINES,
			'posts_per_type'      => [
				'page' => 7,
				'post' => 3,
			],
			'excluded_categories' => [ $unlisted ],
			'enabled'             => false,
			'use_cornerstone'     => true,
			'show_sitemap'        => false,
			'serve_when_private'  => true,
		], get_option( Settings\OPTION ) );

		delete_option( Settings\OPTION );
		update_option( Settings\OPTION, [ 'post_types' => [ '' ] ] );

		$this->assertSame( [], get_option( Settings\OPTION )['post_types'], 'Choosing no types was lost.' );
	}

	/**
	 * A site that has never saved sees the plugin's defaults on the form: the default header, posts and pages ticked with a limit of 5, every category ticked, the sitemap on and the testing switch off.
	 *
	 * @return void
	 */
	public function test_unsaved_site_shows_the_defaults(): void {
		update_option( 'blogname', 'Acme' );
		$html = $this->form();

		$this->assertStringContainsString( "># Acme\n\n" . Builder\DEFAULT_HEADER_TEXT . self::DEFAULT_LINES . '</textarea>', $html );
		$this->assertMatchesRegularExpression( '/value="page"\s+checked=\'checked\'/', $html );
		$this->assertMatchesRegularExpression( '/value="post"\s+checked=\'checked\'/', $html );
		$this->assertMatchesRegularExpression( '/name="llms_txt_settings\[posts_per_type\]\[page\]"\s+value="5"/', $html );
		$this->assertMatchesRegularExpression( '/name="llms_txt_settings\[posts_per_type\]\[post\]"\s+value="5"/', $html );
		$this->assertMatchesRegularExpression( '/name="llms_txt_settings\[listed_categories\]\[\]" value="1"\s+checked=\'checked\'/', $html );
		$this->assertMatchesRegularExpression( '/llms_txt_settings\[show_sitemap\]"[^>]*>\s*<option value="1"\s+selected=\'selected\'>On/', $html );
		$this->assertMatchesRegularExpression( '/id="llms-txt-serve-when-private"[^>]*>\s*<option value="1"\s*>On<\/option>\s*<option value="0"\s+selected=\'selected\'>Off/', $html );
		$this->assertMatchesRegularExpression( '/llms_txt_settings\[use_cornerstone\]"[^>]*>\s*<option value="1"\s*>On<\/option>\s*<option value="0"\s+selected=\'selected\'>Off/', $html );
		$this->assertStringContainsString( 'name="llms_txt_settings[post_types][]" value=""', $html, 'No empty entry, so "none ticked" cannot be saved.' );
	}

	/**
	 * The post type filter decides which types are ticked until the site saves its own choice, which then wins.
	 *
	 * @return void
	 */
	public function test_post_type_filter_decides_until_the_site_saves(): void {
		add_filter( 'llms_txt_post_types', fn (): array => [ 'page' ] );

		$this->assertSame( [ 'page' ], Collector\post_types() );
		$this->assertDoesNotMatchRegularExpression( '/value="post"\s+checked/', $this->form() );

		update_option( Settings\OPTION, [ 'post_types' => [ 'post' ] ] );

		$this->assertSame( [ 'post' ], Collector\post_types() );
		$this->assertMatchesRegularExpression( '/value="post"\s+checked=\'checked\'/', $this->form() );
	}

	/**
	 * Saving other settings leaves the post types to the filter.
	 *
	 * @return void
	 */
	public function test_saving_other_settings_leaves_post_types_to_the_filter(): void {
		add_filter( 'llms_txt_post_types', fn (): array => [ 'page' ] );

		update_option( Settings\OPTION, Settings\sanitize( [ 'show_sitemap' => '0' ] ) );

		$this->assertSame( [ 'page' ], Collector\post_types() );
	}

	/**
	 * A header submitted unchanged from the default, with any line endings or surrounding space, or cleared, is stored empty, so the default keeps following the site title.
	 *
	 * @dataProvider unchanged_headers
	 *
	 * @param string $title Site title.
	 * @param string $shape How the browser returns the default: `crlf`, `cr`, `padded` or `cleared`.
	 * @return void
	 */
	public function test_header_matching_the_default_is_stored_empty( string $title, string $shape ): void {
		update_option( 'blogname', $title );
		$default   = Builder\default_header();
		$submitted = match ( $shape ) {
			'crlf'    => str_replace( "\n", "\r\n", $default ),
			'cr'      => str_replace( "\n", "\r", $default ),
			'padded'  => "  {$default}\n\n",
			'cleared' => '',
		};

		$this->assertSame( [ 'template' => '' ], Settings\sanitize( [ 'template' => $submitted ] ) );
	}

	/**
	 * Site titles, plain and awkward, with the ways a browser returns an unchanged default.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function unchanged_headers(): array {
		return [
			'CRLF'                    => [ 'Acme', 'crlf' ],
			'lone CR'                 => [ 'Acme', 'cr' ],
			'surrounding space'       => [ 'Acme', 'padded' ],
			'cleared'                 => [ 'Acme', 'cleared' ],
			'title with < and &'      => [ 'I <3 tea & Q<b', 'crlf' ],
			'title with brackets'     => [ 'Acme [Co]', 'crlf' ],
		];
	}

	/**
	 * A header one character off the default is kept as the site's own.
	 *
	 * @return void
	 */
	public function test_header_differing_from_the_default_is_kept(): void {
		$header = Builder\default_header() . '!';

		$this->assertSame( [ 'template' => $header . self::DEFAULT_LINES ], Settings\sanitize( [ 'template' => $header ] ) );
	}

	/**
	 * Saving with a post type unticked removes its token line and heading wherever they sit, and ticking one adds it at the bottom.
	 *
	 * @return void
	 */
	public function test_ticking_and_unticking_types_updates_the_template(): void {
		$template = "# Mine\n\n## Articles\n{{posts}}\n\n## Pages\n{{pages}}\n\n## Categories\n{{categories}}\n\n## Tags\n{{tags}}";

		$unticked = Settings\sanitize( [
			'template'     => $template,
			'post_types' => [ '', 'page' ],
		] );
		$ticked   = Settings\sanitize( [
			'template'     => $unticked['template'],
			'post_types' => [ '', 'page', 'post' ],
		] );

		$this->assertSame( "# Mine\n\n## Pages\n{{pages}}\n\n## Categories\n{{categories}}\n\n## Tags\n{{tags}}", $unticked['template'] );
		$this->assertSame( $unticked['template'] . "\n\n## Posts\n{{posts}}", $ticked['template'] );
	}

	/**
	 * Sanitising its own output changes nothing, so core's second pass on a first save stores the same values.
	 *
	 * @return void
	 */
	public function test_sanitize_accepts_its_own_output(): void {
		$category = self::factory()->category->create();
		$once     = Settings\sanitize( [
			'template'             => "# Mine <\x0Bscript>alert(1)<\x0B/script>",
			'enabled'            => '1',
			'post_types'         => [ '', 'page' ],
			'posts_per_type'     => [ 'page' => '9' ],
			'shown_categories'   => [ (string) $category ],
			'listed_categories'  => [ (string) $category ],
			'use_cornerstone'    => '1',
			'show_sitemap'       => '1',
			'serve_when_private' => '0',
			'complete'           => '1',
		] );

		$this->assertSame( $once, Settings\sanitize( $once ) );
		$this->assertStringNotContainsString( '<script>', $once['template'] );
		$this->assertSame( [], $once['excluded_categories'] );
	}

	/**
	 * A post cut short by PHP's input limit, which drops the fields after the category list, keeps the stored values of the settings it lost.
	 *
	 * @return void
	 */
	public function test_truncated_save_keeps_the_settings_it_lost(): void {
		update_option( Settings\OPTION, [
			'enabled'            => false,
			'show_sitemap'       => false,
			'serve_when_private' => true,
		] );

		$saved = Settings\sanitize( [
			'template'           => '# Mine',
			'post_types'       => [ '', 'post' ],
			'shown_categories' => [ '1' ],
		] );

		$this->assertFalse( $saved['enabled'] );
		$this->assertFalse( $saved['show_sitemap'] );
		$this->assertTrue( $saved['serve_when_private'] );
		$this->assertSame( '# Mine' . self::POST_LINES, $saved['template'] );
	}

	/**
	 * A category the form did not show keeps its stored exclusion; ticked IDs that were not shown, duplicates and an empty shown list change nothing else.
	 *
	 * @return void
	 */
	public function test_category_exclusions_merge_with_those_not_shown(): void {
		update_option( Settings\OPTION, [ 'excluded_categories' => [ 7 ] ] );

		$merged = Settings\sanitize( [
			'shown_categories'  => [ '8', '9', '9' ],
			'listed_categories' => [ '9', '10' ],
			'complete'          => '1',
		] );

		$this->assertEqualsCanonicalizing( [ 7, 8 ], $merged['excluded_categories'] );

		foreach ( [ [], [ '' ] ] as $shown ) {
			$this->assertSame(
				[ 7 ],
				Settings\sanitize( [
					'shown_categories' => $shown,
					'complete'         => '1',
				] )['excluded_categories']
			);
		}
	}

	/**
	 * Each post type's limit field names its type for screen readers, and every description is tied to its control.
	 *
	 * @return void
	 */
	public function test_form_fields_name_their_purpose(): void {
		$html = $this->form();

		$this->assertMatchesRegularExpression( '/<label for="llms-txt-limit-page">Most listed<span class="screen-reader-text"> Pages<\/span><\/label>/', $html );

		foreach ( [ 'template', 'post-types', 'categories', 'show-sitemap', 'serve-when-private' ] as $field ) {
			$this->assertStringContainsString( "aria-describedby=\"llms-txt-{$field}-description\"", $html, "$field has no description link." );
			$this->assertStringContainsString( "id=\"llms-txt-{$field}-description\"", $html, "$field has no description." );
		}
	}

	/**
	 * A child category shows its parent, so two with the same name can be told apart.
	 *
	 * @return void
	 */
	public function test_child_categories_show_their_parent(): void {
		$parent = self::factory()->category->create( [ 'name' => 'Region' ] );
		self::factory()->category->create( [
			'name'   => 'News',
			'parent' => $parent,
		] );

		$this->assertStringContainsString( 'Region › News', $this->form() );
	}

	/**
	 * The form ends with a field that tells the save the post arrived whole, and the browser does not block a save on a hidden limit field.
	 *
	 * @return void
	 */
	public function test_form_marks_its_end_and_skips_browser_validation(): void {
		ob_start();
		Settings_Page\render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<form method="post" action="options.php" novalidate>', $html );
		$this->assertGreaterThan( strrpos( $html, '[listed_categories]' ), strpos( $html, 'name="llms_txt_settings[complete]"' ) );
		$this->assertGreaterThan( strrpos( $html, '[serve_when_private]' ), strpos( $html, 'name="llms_txt_settings[complete]"' ) );
	}

	/**
	 * Unticked categories are left out of the file, and a category created later is listed.
	 *
	 * @return void
	 */
	public function test_unticked_categories_are_left_out(): void {
		$listed   = self::factory()->category->create( [ 'name' => 'Listed' ] );
		$unlisted = self::factory()->category->create( [ 'name' => 'Unlisted' ] );
		update_option( Settings\OPTION, [ 'excluded_categories' => [ $unlisted ] ] );
		$later = self::factory()->category->create( [ 'name' => 'Later' ] );

		foreach ( [ $listed, $unlisted, $later ] as $category ) {
			self::factory()->post->create( [ 'post_category' => [ $category ] ] );
		}

		$names = wp_list_pluck( Collector\terms( 'category' ), 'name' );

		$this->assertContains( 'Listed', $names );
		$this->assertContains( 'Later', $names );
		$this->assertNotContains( 'Unlisted', $names );
	}

	/**
	 * A site made public again rebuilds, so it does not serve text from before it went private.
	 *
	 * @return void
	 */
	public function test_going_public_schedules_a_rebuild(): void {
		update_option( 'blog_public', '0' );
		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );

		update_option( 'blog_public', '1' );

		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ) );
	}

	/**
	 * Each post type's own limit decides how many of its ticked posts the collector selects; a type with no saved limit gets 5.
	 *
	 * @return void
	 */
	public function test_each_post_type_has_its_own_limit(): void {
		add_filter( 'llms_txt_use_yoast', '__return_false' );
		update_option( Settings\OPTION, [ 'posts_per_type' => [ 'post' => 1 ] ] );

		foreach ( [ 'post', 'post', 'page', 'page' ] as $index => $type ) {
			$post_id = self::factory()->post->create( [
				'post_type' => $type,
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $index + 1 ) . ' days' ) ),
			] );
			update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );
		}

		$this->assertCount( 1, Collector\posts( 'post' ) );
		$this->assertCount( 2, Collector\posts( 'page' ) );
		$this->assertSame( Settings\DEFAULT_POSTS_PER_TYPE, Settings\posts_per_type( 'page' ) );
	}

	/**
	 * A limit of 0 is never used: a submitted 0 is saved as 1, a stored 0 reads as 1, and the field's minimum is 1.
	 *
	 * @return void
	 */
	public function test_limit_cannot_be_zero(): void {
		$this->assertSame( [ 'post' => 1 ], Settings\sanitize( [ 'posts_per_type' => [ 'post' => '0' ] ] )['posts_per_type'] );

		update_option( Settings\OPTION, [ 'posts_per_type' => [ 'page' => 0 ] ] );

		$this->assertSame( 1, Settings\posts_per_type( 'page' ) );
		$this->assertMatchesRegularExpression( '/min="1" max="50"\s+name="llms_txt_settings\[posts_per_type\]\[page\]"/', $this->form() );
		$this->assertStringContainsString( 'Default is 5, Minimum is 1, Maximum is 50.', $this->form() );
	}

	/**
	 * A site that is not public serves no llms.txt and is not rebuilt, unless the override is on.
	 *
	 * 0 discourages search engines; privacy plugins use -1 for members-only sites.
	 *
	 * @return void
	 */
	public function test_private_site_is_not_served_unless_overridden(): void {
		Storage\save( "# Before\n" );

		foreach ( [ '0', '-1' ] as $blog_public ) {
			update_option( 'blog_public', $blog_public );
			delete_option( Settings\OPTION );

			$this->assertSame( 404, Routing\response()['status'], "Served at blog_public $blog_public." );

			do_action( Scheduler\HOOK_REBUILD );

			$this->assertSame( "# Before\n", Storage\get(), "Rebuilt at blog_public $blog_public." );

			update_option( Settings\OPTION, [ 'serve_when_private' => true ] );

			$this->assertSame( 200, Routing\response()['status'], "Override ignored at blog_public $blog_public." );
		}
	}

	/**
	 * A site with the setting turned off serves no llms.txt, even with a stored file.
	 *
	 * @return void
	 */
	public function test_site_turned_off_is_not_served(): void {
		Storage\save( "# Before\n" );
		update_option( Settings\OPTION, [ 'enabled' => false ] );

		$this->assertSame( 404, Routing\response()['status'] );
	}

	/**
	 * Admin input is validated: invalid values are dropped, so the default applies, limits are capped at 50, only eligible post types are kept, and the header loses tags and control characters.
	 *
	 * Attachments get custom fields here so only their own exclusion keeps them out: they have no block editor.
	 *
	 * @return void
	 */
	public function test_admin_input_is_validated(): void {
		add_post_type_support( 'attachment', 'custom-fields' );
		$category = self::factory()->category->create();

		$site = Settings\sanitize( [
			'enabled'            => '0',
			'template'             => "<b>Hi</b>\x00 there",
			'serve_when_private' => 'yes',
			'use_cornerstone'    => 'on',
			'show_sitemap'       => '1',
			'posts_per_type'     => [
				'post'          => '5000',
				'page'          => 'abc',
				'attachment'    => '3',
				'nav_menu_item' => '2',
			],
			'post_types'         => [ 'post', 'attachment', 'nav_menu_item', '<script>' ],
			'shown_categories'   => [ 'x', (string) $category ],
			'listed_categories'  => [ '' ],
		] );

		$this->assertSame( [
			'post_types'          => [ 'post' ],
			'template'            => 'Hi there' . self::POST_LINES,
			'posts_per_type'      => [ 'post' => Settings\MAX_POSTS_PER_TYPE ],
			'excluded_categories' => [ $category ],
			'enabled'             => false,
			'show_sitemap'        => true,
		], $site );
		$this->assertSame( 50, Settings\MAX_POSTS_PER_TYPE );
		$this->assertSame( [], Settings\sanitize( [ 'posts_per_type' => 'abc' ] ), 'A non-number became a count.' );
	}

	/**
	 * Saving the site settings schedules a rebuild, the first time and on every change after.
	 *
	 * @return void
	 */
	public function test_saving_site_settings_schedules_a_rebuild(): void {
		update_option( Settings\OPTION, [ 'posts_per_type' => [ 'post' => 2 ] ] );

		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ), 'First save scheduled nothing.' );

		wp_clear_scheduled_hook( Scheduler\HOOK_REBUILD );
		update_option( Settings\OPTION, [ 'posts_per_type' => [ 'post' => 3 ] ] );

		$this->assertNotFalse( wp_next_scheduled( Scheduler\HOOK_REBUILD ), 'Changed save scheduled nothing.' );
	}

	/**
	 * The two switches that decide whether the file is served come first, above the template.
	 *
	 * @return void
	 */
	public function test_serve_switches_come_first(): void {
		$form = $this->form();

		$this->assertLessThan( strpos( $form, 'id="llms-txt-serve-when-private"' ), strpos( $form, 'id="llms-txt-enabled"' ) );
		$this->assertLessThan( strpos( $form, 'id="llms-txt-template"' ), strpos( $form, 'id="llms-txt-serve-when-private"' ) );
	}

	/**
	 * On a public site the override switch is greyed out and a save keeps its stored value; on a site that is not public it can be changed.
	 *
	 * @return void
	 */
	public function test_override_switch_is_disabled_on_a_public_site(): void {
		update_option( Settings\OPTION, [ 'serve_when_private' => true ] );
		$public = $this->form();

		$this->assertStringContainsString( '<select id="llms-txt-serve-when-private" disabled', $public );
		$this->assertStringContainsString( '<input type="hidden" name="llms_txt_settings[serve_when_private]" value="1">', $public );

		update_option( 'blog_public', '0' );

		$this->assertStringContainsString( '<select id="llms-txt-serve-when-private" name="llms_txt_settings[serve_when_private]"', $this->form() );
	}

	/**
	 * A public site gets only the notice for the switch being off; a site that is not public also gets one linking to the visibility setting.
	 *
	 * @return void
	 */
	public function test_notices_follow_the_site_visibility(): void {
		$public = $this->form();

		$this->assertStringContainsString( 'llms-txt-notice-off', $public );
		$this->assertStringNotContainsString( 'llms-txt-notice-private', $public );

		update_option( 'blog_public', '0' );
		$private = $this->form();

		$this->assertStringContainsString( 'llms-txt-notice-off', $private );
		$this->assertStringContainsString( 'llms-txt-notice-private', $private );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">search engine visibility</a>', $private );
	}

	/**
	 * A filter that turns the site off replaces the switch notices with its own, and one that turns it on leaves none.
	 *
	 * @return void
	 */
	public function test_notices_follow_the_enabled_filter(): void {
		update_option( 'blog_public', '0' );

		add_filter( 'llms_txt_enabled', '__return_false' );
		$forced_off = $this->form();
		remove_filter( 'llms_txt_enabled', '__return_false' );

		$this->assertStringContainsString( 'The llms_txt_enabled filter turns llms.txt off for this site.', $forced_off );
		$this->assertStringNotContainsString( 'llms-txt-notice-', $forced_off );

		add_filter( 'llms_txt_enabled', '__return_true' );

		$this->assertStringNotContainsString( 'class="notice', $this->form() );
	}

	/**
	 * Renders the settings form for the current site.
	 *
	 * @return string
	 */
	private function form(): string {
		ob_start();
		Settings_Page\render_fields( (array) get_option( Settings\OPTION, [] ) );

		return (string) ob_get_clean();
	}
}
