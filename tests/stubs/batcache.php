<?php
/**
 * Declares the part of Batcache's `advanced-cache.php` (humanmade/batcache) that inc/page-cache.php uses.
 *
 * @package LlmsTxt
 */

/**
 * Batcache's page cache, created as the `$batcache` global before WordPress loads.
 */
class batcache {

	/**
	 * Object cache group holding cached pages and their version keys.
	 *
	 * @var string
	 */
	public $group = 'batcache';
}
