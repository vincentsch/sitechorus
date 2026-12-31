/**
 * What the Show in languages block says and stores, without drawing
 * anything: the label above its blocks and the languages after a checkbox
 * changes.
 */
import { __, sprintf } from '@wordpress/i18n';
import { languageList } from '../translate/logic';

/**
 * The site's languages, as PHP printed them before the block's script.
 *
 * @return {Object[]} Languages: `id`, `name`, in the site's order.
 */
export function siteLanguages() {
	const config = window.sitechorusShowInConfig;
	return ( config && config.editions ) || [];
}

/**
 * The label above the block's content: "Only in German and English", in
 * the site's order. IDs the site does not know are left out of it.
 *
 * @param {string[]} chosen    Chosen language IDs.
 * @param {Object[]} languages The site's languages.
 * @return {string} Label.
 */
export function showInLabel( chosen, languages ) {
	const names = languages
		.filter( ( language ) => chosen.includes( language.id ) )
		.map( ( language ) => language.name );
	if ( ! names.length ) {
		return __(
			'Not shown in any language. Choose languages in the block settings.',
			'sitechorus'
		);
	}
	return sprintf(
		/* translators: %s: Language names, such as "German and English". */
		__( 'Only in %s', 'sitechorus' ),
		languageList( names )
	);
}

/**
 * The chosen languages after a checkbox changed. Unknown IDs stay.
 *
 * @param {string[]} chosen  Chosen language IDs.
 * @param {string}   id      The checkbox's language.
 * @param {boolean}  checked Whether it is checked now.
 * @return {string[]} Chosen language IDs.
 */
export function toggleLanguage( chosen, id, checked ) {
	const others = chosen.filter( ( item ) => item !== id );
	return checked ? [ ...others, id ] : others;
}
