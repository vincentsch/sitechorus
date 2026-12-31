/**
 * Builds assets/src into assets/build (the built files are committed).
 *
 * - switcher-block/: the editor script of the sitechorus/switcher block, with
 *   its block.json copied next to it.
 * - switcher: the dropdown enhancement of the language switcher and its
 *   stylesheet (switcher.css).
 * - suggestion: the suggestion bar, which injects its own CSS.
 * - admin: the script of the SiteChorus admin screens (dialogs, remembered
 *   disclosures, reordering, refreshing work in progress). It imports
 *   WordPress's i18n package and reads api-fetch from `wp.apiFetch`, which
 *   Ui::enqueue_script() adds as a dependency.
 * - translate: the Translate dialog, a React component on WordPress's
 *   element, components, api-fetch and i18n packages (all external: the
 *   asset file lists them as script dependencies).
 * - compare: the script of side by side and What changed (saving parts and
 *   settling decisions in place, keyboard shortcuts, the bar for several
 *   parts being edited), on WordPress's api-fetch and i18n packages.
 * - editor: the block editor's Translations panel, its pre-publish check,
 *   and the canvas, categories and tags in the post's language, on
 *   WordPress's plugins, editor, data, element, components, api-fetch and
 *   i18n packages (its styles are assets/admin/editor.css, which is not
 *   built).
 * - show-in-block/: the editor script of the sitechorus/show-in block
 *   ("Show in languages"), with its block.json copied next to it.
 * - media-versions: "Image for … pages" in a media file's Languages box,
 *   which opens WordPress's media library (`wp.media`, from
 *   wp_enqueue_media()) to choose an image version; its texts come from
 *   the box's markup, so it imports nothing.
 * - post-terms: categories and tags of a post's own language in the classic
 *   editor, quick edit and bulk edit; it works on WordPress's own scripts
 *   there (jQuery and `inlineEditPost`), so it imports nothing.
 * - market-binding: the block binding source sitechorus/market in the block
 *   editor, on WordPress's blocks, escape-html and i18n packages; it shows
 *   bound blocks the market details printed with it.
 *
 * The front-end scripts use no WordPress packages, so their asset files list
 * no dependencies; the admin script's asset file lists wp-i18n.
 */
const path = require( 'path' );

// The default config reads the source directory when it is loaded.
process.env.WP_SOURCE_PATH = process.env.WP_SOURCE_PATH || 'assets/src';

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const source = ( file ) => path.resolve( __dirname, 'assets/src', file );

module.exports = {
	...defaultConfig,
	entry: {
		'switcher-block/index': source( 'switcher-block/index.js' ),
		switcher: source( 'switcher/index.js' ),
		suggestion: source( 'suggestion/index.js' ),
		admin: source( 'admin/index.js' ),
		translate: source( 'translate/index.js' ),
		compare: source( 'compare/index.js' ),
		editor: source( 'editor/index.js' ),
		'show-in-block/index': source( 'show-in-block/index.js' ),
		'media-versions': source( 'media-versions/index.js' ),
		'post-terms': source( 'post-terms/index.js' ),
		'market-binding': source( 'market-binding/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets/build' ),
	},
	optimization: {
		...defaultConfig.optimization,
		// Keep each entry's CSS in a file named after the entry
		// (switcher.css) instead of the default style-*.css split.
		splitChunks: false,
	},
};
