<?php
/**
 * Plugin Name:       HM llms.txt
 * Plugin URI:        https://github.com/humanmade/hm-llms-txt
 * Description:       Serves an llms.txt file for every site on a WordPress network, built in the background from the posts editors choose to include.
 * Version:           0.2.0
 * Requires at least: 7.1
 * Requires PHP:      8.4
 * Author:            Human Made
 * License:           GPL-2.0-or-later
 * Text Domain:       llms-txt
 * Network:           true
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt;

defined( 'ABSPATH' ) || exit;

const PLUGIN_FILE = __FILE__;

/**
 * Plugin version, matching the header's Version: requests read this, because reading the header would touch the filesystem.
 */
const VERSION = '0.2.0';

require_once __DIR__ . '/inc/namespace.php';
require_once __DIR__ . '/inc/admin-list.php';
require_once __DIR__ . '/inc/builder.php';
require_once __DIR__ . '/inc/bulk-edit.php';
require_once __DIR__ . '/inc/collector.php';
require_once __DIR__ . '/inc/editor.php';
require_once __DIR__ . '/inc/lifecycle.php';
require_once __DIR__ . '/inc/list-sections.php';
require_once __DIR__ . '/inc/listing-status.php';
require_once __DIR__ . '/inc/markdown.php';
require_once __DIR__ . '/inc/page-cache.php';
require_once __DIR__ . '/inc/rebuild.php';
require_once __DIR__ . '/inc/routing.php';
require_once __DIR__ . '/inc/save-lock.php';
require_once __DIR__ . '/inc/scheduler.php';
require_once __DIR__ . '/inc/settings.php';
require_once __DIR__ . '/inc/settings-page.php';
require_once __DIR__ . '/inc/storage.php';
require_once __DIR__ . '/inc/template.php';
require_once __DIR__ . '/inc/triggers.php';
require_once __DIR__ . '/inc/variable-triggers.php';
require_once __DIR__ . '/inc/yoast.php';

bootstrap();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/inc/cli.php';
	CLI\bootstrap();
}
