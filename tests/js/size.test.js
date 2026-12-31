/**
 * The suggestion bar's size budget: 2 KB after minification and gzip -9,
 * including its CSS. Checks the committed build in assets/build.
 */
const { readFileSync } = require( 'fs' );
const { join } = require( 'path' );
const { gzipSync } = require( 'zlib' );

const BUDGET = 2048;

it( 'keeps the built suggestion bar within 2 KB gzipped', () => {
	const built = readFileSync(
		join( __dirname, '../../assets/build/suggestion.js' )
	);
	expect( gzipSync( built, { level: 9 } ).length ).toBeLessThanOrEqual(
		BUDGET
	);
} );
