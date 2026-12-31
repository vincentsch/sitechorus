/**
 * A stand-in for @wordpress/editor in the Jest tests: the two plugin
 * panels render their title and content in place, so a test sees what the
 * editor's sidebar and pre-publish check would show.
 */
const { createElement } = require( '@wordpress/element' );

function PluginDocumentSettingPanel( { name, title, className, children } ) {
	return createElement(
		'section',
		{ 'data-panel': name, className },
		createElement( 'h2', null, title ),
		children
	);
}

function PluginPrePublishPanel( { title, className, children } ) {
	return createElement(
		'section',
		{ 'data-prepublish': 'true', className },
		createElement( 'h2', null, title ),
		children
	);
}

module.exports = { PluginDocumentSettingPanel, PluginPrePublishPanel };
