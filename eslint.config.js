/**
 * ESLint for assets/src and tests/js: the configuration of @wordpress/scripts.
 * The WordPress packages the blocks and the editor scripts import are not
 * all installed: WordPress provides them at run time and the build leaves
 * them out (externals).
 */
const config = require( '@wordpress/scripts/config/eslint.config.cjs' );

const wordpress = [
	'@wordpress/api-fetch',
	'@wordpress/block-editor',
	'@wordpress/blocks',
	'@wordpress/components',
	'@wordpress/data',
	'@wordpress/editor',
	'@wordpress/element',
	'@wordpress/escape-html',
	'@wordpress/i18n',
	'@wordpress/plugins',
	'@wordpress/server-side-render',
];

module.exports = [
	...config,
	{
		settings: { 'import/core-modules': wordpress },
	},
	{
		// The Jest tests render with the React that @wordpress/element wraps.
		files: [ 'tests/js/**' ],
		settings: { 'import/core-modules': [ ...wordpress, 'react' ] },
		languageOptions: { globals: { jest: 'readonly' } },
	},
];
