<?php
/**
 * Declares the WP-CLI API the plugin calls, so PHPStan can analyse inc/cli.php without WP-CLI installed.
 *
 * @package LlmsTxt
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile

namespace {

	/**
	 * WP-CLI's static API.
	 */
	class WP_CLI {

		/**
		 * Registers a command.
		 *
		 * @param string                $name     Command name, such as "llms-txt regenerate".
		 * @param callable|string|array $callable Command implementation.
		 * @param array                 $args     Registration options: shortdesc, synopsis, longdesc, when.
		 * @return bool
		 */
		public static function add_command( $name, $callable, $args = [] ) {}

		/**
		 * Prints a success message.
		 *
		 * @param string $message Message.
		 * @return void
		 */
		public static function success( $message ) {}

		/**
		 * Prints a warning without exiting.
		 *
		 * @param string $message Message.
		 * @return void
		 */
		public static function warning( $message ) {}

		/**
		 * Prints an error and, by default, exits with status 1.
		 *
		 * @param string   $message Message.
		 * @param bool|int $exit    Whether to exit, or the exit status.
		 * @return void
		 */
		public static function error( $message, $exit = true ) {}
	}
}

namespace WP_CLI\Utils {

	/**
	 * Returns a flag's value, or `$default_value` when it is not set; handles negated flags.
	 *
	 * @param array      $assoc_args    Associative arguments.
	 * @param string|int $flag          Flag name.
	 * @param mixed      $default_value Value returned when the flag is not set.
	 * @return mixed
	 */
	function get_flag_value( $assoc_args, $flag, $default_value = null ) {}
}
