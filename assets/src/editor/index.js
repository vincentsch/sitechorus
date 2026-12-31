/**
 * SiteChorus in the block editor (`ux.md` 5.8): the Translations panel in
 * the document sidebar, the pre-publish check for an original with
 * translations, and the canvas, the categories and the tags in the post's
 * language.
 *
 * PHP prints `window.sitechorusEditorConfig` before this script, only for
 * post types SiteChorus translates; without it nothing is added. The
 * panel's buttons open the Translate dialog (`window.sitechorus.translate`),
 * which the page loads next to this script.
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginPrePublishPanel,
} from '@wordpress/editor';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { watchCanvasLanguage } from './canvas';
import { saveBeforeLeaving } from './leave';
import { editionOf, prePublishSentences } from './logic';
import { TranslationsPanel, useTranslations } from './panel';
import { refreshPostTerms, refreshTerms, termRequests } from './terms';

const PLUGIN = 'sitechorus';
const PANEL = 'sitechorus-translations';

// The language the canvas shows, and the watcher that keeps it there.
let canvasEdition = '';
let canvas = null;

/**
 * Shows the canvas, and offers categories and tags, in a language of the site.
 *
 * @param {string} edition Language ID.
 */
export function showEdition( edition ) {
	if ( edition && edition !== canvasEdition ) {
		// Known for the first time, the editor just loaded what the post has.
		if ( canvasEdition ) {
			refreshPostTerms( window.sitechorusEditorConfig || {} );
		}
		canvasEdition = edition;
		if ( canvas ) {
			canvas.refresh();
		}
		refreshTerms( window.sitechorusEditorConfig || {} );
	}
}

/**
 * Opens the panel the first time someone edits a translatable post; after
 * that the editor remembers whether they keep it open or closed.
 *
 * @param {string} panelName The panel's name in the editor's preferences.
 */
function useOpenOnce( panelName ) {
	useEffect( () => {
		const preferences = select( 'core/preferences' );
		const editor = select( 'core/editor' );
		if (
			! preferences ||
			! editor ||
			! editor.isEditorPanelOpened ||
			preferences.get( PLUGIN, 'translationsPanelShown' )
		) {
			return;
		}
		if ( ! editor.isEditorPanelOpened( panelName ) ) {
			dispatch( 'core/editor' ).toggleEditorPanelOpened( panelName );
		}
		dispatch( 'core/preferences' ).set(
			PLUGIN,
			'translationsPanelShown',
			true
		);
	}, [ panelName ] );
}

/**
 * The panel and the pre-publish check, sharing what they read.
 *
 * @param {Object} props        Props.
 * @param {Object} props.config The page's configuration.
 * @return {Element} The panels.
 */
export function EditorTranslations( { config } ) {
	const translations = useTranslations( config );
	useOpenOnce( `${ PLUGIN }/${ PANEL }` );
	const sentences = prePublishSentences( translations.detail, config );
	return (
		<>
			<PluginDocumentSettingPanel
				name={ PANEL }
				title={ __( 'Translations', 'sitechorus' ) }
				className="sitechorus-editor-panel"
			>
				<TranslationsPanel
					config={ config }
					translations={ translations }
					onEdition={ showEdition }
				/>
			</PluginDocumentSettingPanel>
			{ sentences.length > 0 && (
				<PluginPrePublishPanel
					title={ __( 'Translations', 'sitechorus' ) }
					initialOpen
					className="sitechorus-editor-panel"
				>
					<p className="sitechorus-editor-panel__prepublish">
						{ sentences.join( ' ' ) }
					</p>
				</PluginPrePublishPanel>
			) }
		</>
	);
}

/**
 * The plugin's render: nothing on post types SiteChorus does not translate.
 *
 * @return {Element|null} The panels.
 */
function render() {
	return window.sitechorusEditorConfig ? (
		<EditorTranslations config={ window.sitechorusEditorConfig } />
	) : null;
}

/**
 * Starts asking for terms in the post's language, before the editor asks for any.
 */
function startTerms() {
	const config = window.sitechorusEditorConfig;
	if ( config && config.taxonomies && config.taxonomies.length > 0 ) {
		apiFetch.use( termRequests( config ) );
	}
}

/**
 * Starts keeping the canvas in the post's language.
 */
function startCanvas() {
	const config = window.sitechorusEditorConfig;
	if ( ! config || canvas ) {
		return;
	}
	canvasEdition = canvasEdition || config.postEdition || '';
	canvas = watchCanvasLanguage( () => {
		if ( ! canvasEdition ) {
			return null;
		}
		const edition = editionOf( config, canvasEdition );
		return { language: edition.language, direction: edition.direction };
	} );
}

if ( typeof document !== 'undefined' ) {
	// The Translate dialog saves the post with it before "Connect UnSpar" leaves the editor.
	window.sitechorus = window.sitechorus || {};
	window.sitechorus.saveBeforeLeaving = saveBeforeLeaving;
	registerPlugin( PLUGIN, { render, icon: 'translation' } );
	startTerms();
	if ( document.body ) {
		startCanvas();
	} else {
		document.addEventListener( 'DOMContentLoaded', startCanvas );
	}
}
