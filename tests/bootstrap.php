<?php
/**
 * PHPUnit bootstrap: boots the WordPress test library with the plugin loaded.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

$tests_dir = getenv( 'WP_TESTS_DIR' );

// wp-env sets WP_TESTS_DIR in its cli container; anywhere else it is unset.
if ( ! $tests_dir || ! is_file( "$tests_dir/includes/functions.php" ) ) {
	throw new RuntimeException( 'WP_TESTS_DIR does not point at the WordPress test library. Run the suite with: npm test' );
}

// The test library refuses to boot without the PHPUnit Polyfills, which Composer autoloads.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once "$tests_dir/includes/functions.php";

tests_add_filter( 'muplugins_loaded', 'llms_txt_tests_load_plugin' );

require "$tests_dir/includes/bootstrap.php";
require_once __DIR__ . '/class-helpers.php';

/**
 * Loads Yoast SEO, which .wp-env.test.json installs, then the plugin under test.
 *
 * Tests of the fallback without Yoast SEO turn it off with the `llms_txt_use_yoast` filter.
 *
 * @return void
 */
function llms_txt_tests_load_plugin(): void {
	require WP_PLUGIN_DIR . '/wordpress-seo/wp-seo.php';
	require dirname( __DIR__ ) . '/llms-txt.php';
}
