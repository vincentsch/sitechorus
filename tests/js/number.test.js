/**
 * Numbers in the scripts: the admin user's locale from the page's
 * `<html lang>`, as the PHP screens write them, and never the browser's
 * own language.
 */
import { readdirSync, readFileSync, statSync } from 'fs';
import { join } from 'path';
import { formatNumber } from '../../assets/src/number';

afterEach( () => {
	document.documentElement.removeAttribute( 'lang' );
} );

test( 'numbers follow the language of the page', () => {
	document.documentElement.lang = 'en-US';
	expect( formatNumber( 801021 ) ).toBe( '801,021' );
	document.documentElement.lang = 'de-DE';
	expect( formatNumber( 801021 ) ).toBe( '801.021' );
} );

test( 'a language tag the browser cannot read falls back to its language, then to the browser', () => {
	// WordPress's Portuguese (Portugal, AO90).
	document.documentElement.lang = 'pt-PT-ao90';
	expect( formatNumber( 801021 ) ).toBe(
		new Intl.NumberFormat( 'pt' ).format( 801021 )
	);
	document.documentElement.removeAttribute( 'lang' );
	expect( formatNumber( 801021 ) ).toBe(
		new Intl.NumberFormat().format( 801021 )
	);
} );

test( 'no script formats a number in the language of the browser', () => {
	const scripts = ( directory ) =>
		readdirSync( directory ).flatMap( ( name ) => {
			const path = join( directory, name );
			if ( statSync( path ).isDirectory() ) {
				return scripts( path );
			}
			return name.endsWith( '.js' ) ? [ path ] : [];
		} );
	const calls = scripts( join( __dirname, '../../assets/src' ) ).filter(
		( path ) => readFileSync( path, 'utf8' ).includes( 'toLocaleString' )
	);
	expect( calls ).toEqual( [] );
} );
