const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaultConfig,
	{
		settings: {
			// WordPress loads these at runtime and the build maps them to wp.* globals, so they are not installed.
			'import/core-modules': [
				'@wordpress/components',
				'@wordpress/data',
				'@wordpress/editor',
				'@wordpress/i18n',
				'@wordpress/plugins',
			],
		},
	},
];
