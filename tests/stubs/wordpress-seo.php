<?php
/**
 * Declares the Yoast SEO classes the plugin calls, so PHPStan can analyse inc/ without Yoast SEO installed.
 *
 * @package LlmsTxt
 */

/**
 * Yoast SEO's options API, as of Yoast SEO 28.8.
 */
class WPSEO_Options {

	/**
	 * Returns an option value, or `$default_value` when it is not set.
	 *
	 * @param string $key           Option key.
	 * @param mixed  $default_value Value returned when the key is not set.
	 * @param array  $option_groups Option groups to prime.
	 * @return mixed
	 */
	public static function get( $key, $default_value = null, $option_groups = [] ) {}
}

/**
 * Yoast SEO's sitemap router, as of Yoast SEO 28.8.
 */
class WPSEO_Sitemaps_Router {

	/**
	 * Returns the absolute URL of a sitemap page.
	 *
	 * @param string $page Sitemap file name, such as `sitemap_index.xml`.
	 * @return string
	 */
	public static function get_base_url( $page ) {}
}

/**
 * Replaces Yoast SEO `%%variable%%` placeholders, as of Yoast SEO 28.8.
 *
 * @param string       $text Text with placeholders.
 * @param object|array $args Post, term or other object the values come from.
 * @param array        $omit Variables to leave in place.
 * @return string
 */
function wpseo_replace_vars( $text, $args, $omit = [] ) {}
