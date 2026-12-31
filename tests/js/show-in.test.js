/**
 * The Show in languages block: the label above its blocks and the
 * languages it stores when a checkbox changes.
 */
import {
	showInLabel,
	siteLanguages,
	toggleLanguage,
} from '../../assets/src/show-in-block/languages';

const LANGUAGES = [
	{ id: 'de', name: 'German' },
	{ id: 'en', name: 'English' },
	{ id: 'fr', name: 'French' },
];

afterEach( () => {
	delete window.sitechorusShowInConfig;
} );

test( 'the label names the chosen languages in the site’s order', () => {
	expect( showInLabel( [ 'en', 'de' ], LANGUAGES ) ).toBe(
		'Only in German and English'
	);
	expect( showInLabel( [ 'fr', 'en', 'de' ], LANGUAGES ) ).toBe(
		'Only in German, English and French'
	);
	expect( showInLabel( [ 'fr' ], LANGUAGES ) ).toBe( 'Only in French' );
} );

test( 'unknown languages are left out of the label', () => {
	expect( showInLabel( [ 'xx', 'en' ], LANGUAGES ) ).toBe(
		'Only in English'
	);
	expect( showInLabel( [ 'xx' ], LANGUAGES ) ).toBe(
		'Not shown in any language. Choose languages in the block settings.'
	);
	expect( showInLabel( [], LANGUAGES ) ).toBe(
		'Not shown in any language. Choose languages in the block settings.'
	);
} );

test( 'a checkbox adds or removes its language and keeps unknown ones', () => {
	expect( toggleLanguage( [ 'xx', 'de' ], 'en', true ) ).toEqual( [
		'xx',
		'de',
		'en',
	] );
	expect( toggleLanguage( [ 'xx', 'de' ], 'de', false ) ).toEqual( [ 'xx' ] );
	expect( toggleLanguage( [ 'de' ], 'de', true ) ).toEqual( [ 'de' ] );
} );

test( 'the languages come from the page, or none', () => {
	expect( siteLanguages() ).toEqual( [] );
	window.sitechorusShowInConfig = { editions: LANGUAGES };
	expect( siteLanguages() ).toBe( LANGUAGES );
} );
