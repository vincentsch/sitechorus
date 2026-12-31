/**
 * The block binding source `sitechorus/market` in the block editor: a bound
 * block shows the market detail of the post's own language, along its
 * fallback chain, from the values printed with this script
 * (`window.sitechorusMarketBinding`), without a request per block. The
 * values are read only: a person changes them in the language's market
 * details.
 */
import { registerBlockBindingsSource } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { boundValues, fields } from './logic';

const config = window.sitechorusMarketBinding || { values: {} };

registerBlockBindingsSource( {
	name: 'sitechorus/market',
	label: __( 'Market details', 'sitechorus' ),
	getValues( { select, clientId, bindings } ) {
		const name = select( 'core/block-editor' ).getBlockName( clientId );
		return boundValues( config, name, bindings );
	},
	getFieldsList() {
		return fields( config );
	},
} );
