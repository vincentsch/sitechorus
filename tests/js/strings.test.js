/**
 * The Strings screen: a text's fields save on Enter and when the focus
 * leaves them changed through the API, a
 * refused placeholder shows its sentence under the field, Shift+Enter adds
 * a line, and the Translate dialog's rules for theme and plugin texts.
 */
import {
	changed,
	chipFor,
	enhanceBulk,
	enhanceStrings,
	listAddress,
	requestBody,
} from '../../assets/src/admin/strings';
import {
	directPairs,
	forStrings,
	stringsThenLines,
	whatSentence,
} from '../../assets/src/translate/logic';

const TABLE = `
<div class="wrap sitechorus-admin">
<form data-sitechorus-strings-bulk><span data-sitechorus-bulk-count></span><button type="submit" name="bulk" value="translate">Translate checked with…</button>
<table data-sitechorus-strings='{"edition":"de","saved":"Saved.","removed":"Removed.","failed":"Not saved."}'><tbody>
<tr data-sitechorus-string-row="12"><td><input type="checkbox" name="rows[]" value="12" /></td><td class="sc-string-text"><span class="sc-strong">Designed with %s</span></td>
<td><span data-sitechorus-string-chip><span class="sc-chip sc-chip--idle">Untranslated</span></span>
<div class="sc-string-forms" data-sitechorus-string="12">
<textarea id="sitechorus-string-12" name="strings[12]" rows="1"></textarea>
<input type="hidden" name="strings_was[12]" value="" />
<div class="sc-row"><button type="button" data-sitechorus-string-save hidden>Save</button><span data-sitechorus-string-result></span></div>
</div></td></tr>
<tr data-sitechorus-string-row="13"><td><input type="checkbox" name="rows[]" value="13" /></td><td class="sc-string-text"><span class="sc-strong">%d comment</span></td>
<td><span data-sitechorus-string-chip></span>
<div class="sc-string-forms" data-sitechorus-string="13">
<textarea id="sitechorus-string-13-0" name="strings[13][0]" rows="1">%d Kommentar</textarea>
<input type="hidden" name="strings_was[13][0]" value="%d Kommentar" />
<textarea id="sitechorus-string-13-1" name="strings[13][1]" rows="1">%d Kommentare</textarea>
<input type="hidden" name="strings_was[13][1]" value="%d Kommentare" />
<div class="sc-row"><button type="button" data-sitechorus-string-save hidden>Save</button><span data-sitechorus-string-result></span></div>
</div></td></tr>
</tbody></table></form></div>`;

/**
 * Types into a field as a person would.
 *
 * @param {HTMLTextAreaElement} field Field.
 * @param {string}              value New value.
 */
function type( field, value ) {
	field.value = value;
	field.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
}

/**
 * Presses a key in a field.
 *
 * @param {HTMLElement} field Field.
 * @param {Object}      init  Key event.
 * @return {KeyboardEvent} The event.
 */
function press( field, init ) {
	const event = new window.KeyboardEvent( 'keydown', {
		bubbles: true,
		cancelable: true,
		...init,
	} );
	field.dispatchEvent( event );
	return event;
}

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'the Strings screen', () => {
	let calls;
	let answer;

	beforeEach( () => {
		document.body.innerHTML = TABLE;
		calls = [];
		answer = () => Promise.reject( new Error( 'No answer set.' ) );
		window.wp = {
			apiFetch: ( request ) => {
				calls.push( request );
				return answer( request );
			},
		};
		enhanceStrings( document, () => {} );
	} );

	afterEach( () => {
		delete window.wp;
		delete window.sitechorus;
	} );

	test( 'Save appears once a text changes and Enter saves it', async () => {
		const field = document.querySelector( '#sitechorus-string-12' );
		const save = document.querySelectorAll(
			'[data-sitechorus-string-save]'
		)[ 0 ];

		expect( save.hidden ).toBe( true );
		type( field, 'Gestaltet mit %s' );
		expect( save.hidden ).toBe( false );

		answer = () =>
			Promise.resolve( {
				string: {
					translated_by: 'person',
					translation: { text: 'Gestaltet mit %s' },
				},
			} );
		const event = press( field, { key: 'Enter' } );
		expect( event.defaultPrevented ).toBe( true );
		await flush();

		expect( calls[ 0 ] ).toEqual( {
			path: '/sitechorus/v1/strings/12/translations/de',
			method: 'PUT',
			data: { text: 'Gestaltet mit %s' },
		} );
		expect( save.hidden ).toBe( true );
		expect(
			document.querySelector( '[data-sitechorus-string-result]' )
				.textContent
		).toBe( 'Saved.' );
		expect(
			document.querySelector(
				'tr[data-sitechorus-string-row="12"] .sc-chip'
			).textContent
		).toBe( 'Translated' );
		expect(
			document.querySelector( 'input[name="strings_was[12]"]' ).value
		).toBe( 'Gestaltet mit %s' );
	} );

	test( 'a text saves when the focus leaves it changed, not while moving between its forms', async () => {
		const first = document.querySelector( '#sitechorus-string-13-0' );
		const second = document.querySelector( '#sitechorus-string-13-1' );
		const elsewhere = document.querySelector( '#sitechorus-string-12' );
		answer = () =>
			Promise.resolve( {
				string: {
					translated_by: 'person',
					translation: { plural: [] },
				},
			} );

		type( first, '%d Kommentar insgesamt' );
		first.dispatchEvent(
			new window.FocusEvent( 'focusout', {
				bubbles: true,
				relatedTarget: second,
			} )
		);
		await flush();
		expect( calls ).toHaveLength( 0 );

		second.dispatchEvent(
			new window.FocusEvent( 'focusout', {
				bubbles: true,
				relatedTarget: elsewhere,
			} )
		);
		await flush();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ].data ).toEqual( {
			plural: [ '%d Kommentar insgesamt', '%d Kommentare' ],
		} );

		// Unchanged now: leaving again sends nothing.
		second.dispatchEvent(
			new window.FocusEvent( 'focusout', {
				bubbles: true,
				relatedTarget: elsewhere,
			} )
		);
		await flush();
		expect( calls ).toHaveLength( 1 );
	} );

	test( 'Shift+Enter adds a line instead of saving', () => {
		const field = document.querySelector( '#sitechorus-string-12' );
		type( field, 'Gestaltet' );
		const event = press( field, { key: 'Enter', shiftKey: true } );

		expect( event.defaultPrevented ).toBe( false );
		expect( calls ).toHaveLength( 0 );
	} );

	test( 'a refused text shows the sentence under its field', async () => {
		const field = document.querySelector( '#sitechorus-string-12' );
		type( field, 'Gestaltet mit WordPress' );
		answer = () =>
			Promise.reject( {
				code: 'sitechorus_string_placeholder_mismatch',
				message: 'Keep %s; WordPress fills it in.',
			} );
		press( field, { key: 'Enter' } );
		await flush();

		const error = document.querySelector( '#sitechorus-string-12-error' );
		expect( error.textContent ).toBe( 'Keep %s; WordPress fills it in.' );
		expect( field.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( field.getAttribute( 'aria-describedby' ) ).toBe(
			'sitechorus-string-12-error'
		);
	} );

	test( 'plural forms are sent together', async () => {
		const other = document.querySelector( '#sitechorus-string-13-1' );
		type( other, '%d Kommentare insgesamt' );
		answer = () =>
			Promise.resolve( {
				string: {
					translated_by: 'person',
					translation: { plural: [] },
				},
			} );
		press( other, { key: 'Enter' } );
		await flush();

		expect( calls[ 0 ].data ).toEqual( {
			plural: [ '%d Kommentar', '%d Kommentare insgesamt' ],
		} );
	} );

	test( 'Translate checked with… opens the Translate dialog with the texts', () => {
		const opened = [];
		window.sitechorus = {
			translate: { open: ( request ) => opened.push( request ) },
		};
		document.querySelector( 'input[value="13"]' ).checked = true;
		document
			.querySelector( 'form[data-sitechorus-strings-bulk]' )
			.dispatchEvent(
				new window.Event( 'submit', {
					bubbles: true,
					cancelable: true,
				} )
			);

		expect( opened ).toEqual( [
			{
				selection: { strings: { ids: [ 13 ] } },
				editions: [ 'de' ],
				from: 'strings',
			},
		] );
	} );
} );

describe( 'rules for theme and plugin texts', () => {
	test( 'the list shows again without the last notice', () => {
		expect(
			listAddress(
				'http://example.org/wp-admin/admin.php?page=sitechorus-strings&edition=de&notice=scan_started&count=3&search=more'
			)
		).toBe(
			'http://example.org/wp-admin/admin.php?page=sitechorus-strings&edition=de&search=more'
		);
	} );

	test( 'helpers', () => {
		expect( changed( [ 'a' ], [ 'a' ] ) ).toBe( false );
		expect( changed( [ 'a', 'b' ], [ 'a', 'c' ] ) ).toBe( true );
		expect( requestBody( false, [ 'Weiter' ] ) ).toEqual( {
			text: 'Weiter',
		} );
		expect( requestBody( true, [ 'a', 'b' ] ) ).toEqual( {
			plural: [ 'a', 'b' ],
		} );
		expect( chipFor( 'language_pack' ).text ).toBe(
			'Translated · from the language pack'
		);
		expect( chipFor( 'language_pack' ).tone ).toBe( 'ok' );
		expect( chipFor( null ) ).toEqual( {
			tone: 'idle',
			text: 'Untranslated',
		} );
	} );

	test( 'the check column checks every text of the page', () => {
		document.body.innerHTML = `<form data-sitechorus-strings-bulk>
<span data-sitechorus-bulk-count></span>
<table><thead><tr><th><input type="checkbox" data-sitechorus-select-page /></th></tr></thead><tbody>
<tr><td><input type="checkbox" name="rows[]" value="12" /></td></tr>
<tr><td><input type="checkbox" name="rows[]" value="13" /></td></tr>
</tbody></table></form>`;
		const form = document.querySelector( 'form' );
		enhanceBulk( form, 'de' );
		const page = form.querySelector( '[data-sitechorus-select-page]' );
		const rows = Array.from(
			form.querySelectorAll( 'input[name="rows[]"]' )
		);
		const count = form.querySelector( '[data-sitechorus-bulk-count]' );

		page.click();
		expect( rows.map( ( box ) => box.checked ) ).toEqual( [ true, true ] );
		expect( count.textContent ).toBe( '2 checked' );

		rows[ 0 ].click();
		expect( page.checked ).toBe( false );
		expect( page.indeterminate ).toBe( true );
		expect( count.textContent ).toBe( '1 checked' );

		rows[ 0 ].click();
		expect( page.checked ).toBe( true );
		expect( page.indeterminate ).toBe( false );
	} );

	test( 'only sources that translate texts are offered', () => {
		const sources = [
			{ id: 'manual', capabilities: { strings: false } },
			{ id: 'wordpress-ai', capabilities: { strings: true } },
			{ id: 'other' },
		];

		expect( forStrings( sources ).map( ( source ) => source.id ) ).toEqual(
			[ 'wordpress-ai' ]
		);
	} );

	test( 'the dialog says what it translates and when it shows', async () => {
		expect(
			whatSentence(
				{ selection: { strings: { ids: [ 12, 13 ] } } },
				'German',
				null
			)
		).toBe( '2 theme or plugin texts into German.' );
		expect(
			whatSentence(
				{
					selection: {
						strings: { filter: { status: 'untranslated' } },
					},
				},
				'German',
				{ strings: 40 }
			)
		).toBe(
			'Everything untranslated in German: 40 theme or plugin texts.'
		);
		expect( stringsThenLines() ).toEqual( [
			'Translations show on your site when the run ends. Texts you translated yourself are kept.',
		] );
		await expect(
			directPairs(
				{
					selection: { strings: { ids: [ 12 ] } },
					editions: [ 'de' ],
				},
				() => Promise.resolve( [] ),
				20
			)
		).resolves.toBeNull();
	} );
} );
