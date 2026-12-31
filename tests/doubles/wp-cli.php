<?php
/**
 * Stands in for WP-CLI in the tests: records messages, and throws where WP-CLI would exit.
 *
 * @package LlmsTxt
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile

namespace {

	/**
	 * WP-CLI's static API, recording what a command printed.
	 */
	class WP_CLI {

		/**
		 * Messages printed, as [ type, message ] pairs.
		 *
		 * @var array[]
		 */
		public static $messages = [];

		/**
		 * Records a success message.
		 *
		 * @param string $message Message.
		 * @return void
		 */
		public static function success( string $message ): void {
			self::$messages[] = [ 'success', $message ];
		}

		/**
		 * Records a warning.
		 *
		 * @param string $message Message.
		 * @return void
		 */
		public static function warning( string $message ): void {
			self::$messages[] = [ 'warning', $message ];
		}

		/**
		 * Throws, as WP-CLI exits.
		 *
		 * @param string $message Message.
		 * @return void
		 * @throws RuntimeException Always.
		 */
		public static function error( string $message ): void {
			throw new RuntimeException( $message );
		}
	}
}

namespace WP_CLI\Utils {

	/**
	 * Returns a flag's value, or `$default_value` when it is not set.
	 *
	 * @param array  $assoc_args    Associative arguments.
	 * @param string $flag          Flag name.
	 * @param mixed  $default_value Value when the flag is not set.
	 * @return mixed
	 */
	function get_flag_value( array $assoc_args, string $flag, $default_value = null ) {
		return $assoc_args[ $flag ] ?? $default_value;
	}
}
