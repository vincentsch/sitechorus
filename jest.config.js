/**
 * Jest for the JavaScript unit tests in tests/js, on top of the configuration
 * of @wordpress/scripts (jsdom and its Babel transform).
 */
const config = require( '@wordpress/scripts/config/jest-unit.config' );

module.exports = {
	...config,
	roots: [ '<rootDir>/tests/js' ],
	testMatch: [ '**/*.test.js' ],
	// WordPress loads these packages as wp.components, wp.apiFetch, wp.data,
	// wp.editor and wp.plugins; the tests use small stand-ins that answer the
	// same way.
	moduleNameMapper: {
		...( config.moduleNameMapper || {} ),
		'^@wordpress/components$': '<rootDir>/tests/js/stubs/components.js',
		'^@wordpress/api-fetch$': '<rootDir>/tests/js/stubs/api-fetch.js',
		'^@wordpress/data$': '<rootDir>/tests/js/stubs/data.js',
		'^@wordpress/editor$': '<rootDir>/tests/js/stubs/editor.js',
		'^@wordpress/plugins$': '<rootDir>/tests/js/stubs/plugins.js',
	},
};
