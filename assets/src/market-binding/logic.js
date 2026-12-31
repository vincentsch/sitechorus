/**
 * What the block editor shows for a block bound to `sitechorus/market`: the
 * same answers as the server's binding (`Markets\MarketOutput`), for the
 * values of the post's own language that come with the script.
 */
import { escapeHTML } from '@wordpress/escape-html';

/**
 * How each bound attribute is written: `text` is rich text (escaped, so a
 * detail stays text), `plain` an attribute value as stored, `url` an
 * address. Attributes not named here get no value, so the block keeps its
 * own, as on the page.
 */
export const ATTRIBUTES = {
	'core/paragraph': { content: 'text' },
	'core/heading': { content: 'text' },
	'core/list-item': { content: 'text' },
	'core/button': { text: 'text', url: 'url' },
	'core/image': { caption: 'text', alt: 'plain', title: 'plain', url: 'url' },
	'core/navigation-link': { url: 'url' },
	'core/navigation-submenu': { url: 'url' },
};

const KEY = /^[a-z0-9_]{1,64}$/;

/**
 * A text of one of the script's maps by key, or undefined.
 *
 * @param {Object} map Texts by key.
 * @param {*}      key The binding's key.
 * @return {string|undefined} The text.
 */
function read( map, key ) {
	if ( typeof key !== 'string' || ! KEY.test( key ) ) {
		return undefined;
	}
	const texts = map || {};
	const value = Object.prototype.hasOwnProperty.call( texts, key )
		? texts[ key ]
		: undefined;
	return typeof value === 'string' && value !== '' ? value : undefined;
}

/**
 * A detail of the post's language as text, or undefined.
 *
 * @param {Object} config `values`: the details by key, as text.
 * @param {*}      key    The binding's key.
 * @return {string|undefined} The detail.
 */
export function detail( config, key ) {
	return read( config && config.values, key );
}

/**
 * A detail of the post's language as a link's address, as the page writes
 * it, or undefined when the page takes it for no address. The server
 * decides (`links`), so the editor and the page agree on every detail.
 *
 * @param {Object} config `links`: the details that are addresses, by key.
 * @param {*}      key    The binding's key.
 * @return {string|undefined} The address.
 */
export function address( config, key ) {
	return read( config && config.links, key );
}

/**
 * The value one bound attribute shows, or undefined to keep the block's own.
 *
 * @param {Object} config    The script's configuration.
 * @param {string} blockName The block, such as `core/paragraph`.
 * @param {string} attribute The bound attribute.
 * @param {Object} args      The binding's arguments: `key`.
 * @return {string|undefined} The value.
 */
export function boundValue( config, blockName, attribute, args ) {
	const kind = ( ATTRIBUTES[ blockName ] || {} )[ attribute ];
	const text = kind ? detail( config, ( args || {} ).key ) : undefined;
	if ( text === undefined ) {
		return undefined;
	}
	if ( kind === 'text' ) {
		return escapeHTML( text );
	}
	if ( kind === 'url' ) {
		return address( config, ( args || {} ).key );
	}
	return text;
}

/**
 * The values of a block's bound attributes, only those that have one.
 *
 * @param {Object} config    The script's configuration.
 * @param {string} blockName The block.
 * @param {Object} bindings  Bound attributes, each with its `args`.
 * @return {Object} Values by attribute.
 */
export function boundValues( config, blockName, bindings ) {
	const values = {};
	Object.entries( bindings || {} ).forEach( ( [ attribute, binding ] ) => {
		const value = boundValue(
			config,
			blockName,
			attribute,
			binding && binding.args
		);
		if ( value !== undefined ) {
			values[ attribute ] = value;
		}
	} );
	return values;
}

/**
 * The details a block can be bound to: every key the post's language can
 * read, its own and those of the languages it falls back to.
 *
 * @param {Object} config The script's configuration.
 * @return {Object[]} Fields: `label`, `args`, `type`.
 */
export function fields( config ) {
	return Object.keys( ( config && config.values ) || {} )
		.filter( ( key ) => KEY.test( key ) )
		.map( ( key ) => ( { label: key, args: { key }, type: 'string' } ) );
}
