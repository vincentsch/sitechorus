/**
 * The admin script: folding for searches, remembered disclosures, the add
 * dialog's live search, summary, button and region select.
 */

// The script starts itself on load; the tests start the parts they need.
window.sitechorusAdminStarted = true;

const {
	activePairs,
	bulkDialogArgs,
	chipFor,
	enhance,
	followJob,
	followTranslations,
	enhanceAddLanguage,
	enhanceBulk,
	enhanceOnePerLanguage,
	enhanceUnsavedChanges,
	fold,
	joinList,
	matchesWordStart,
	rememberDisclosures,
	reasonFor,
	roleFor,
} = require( '../../assets/src/admin' );

const ADD = `
<div class="sitechorus-admin" data-sitechorus-user="7">
<div class="sc-dialog-body" data-sitechorus-add-language data-site="example.com/">
	<form data-sitechorus-filter-form>
		<input type="search" data-sitechorus-language-search />
		<button type="submit" data-sitechorus-no-js>Filter</button>
	</form>
	<form data-sitechorus-add-form>
		<fieldset class="sc-langlist">
			<div class="sc-group">Common</div>
			<label data-search="english english en"><input type="radio" name="language" value="en" data-name="English" data-locale="en_US" data-prefix="en" data-files="installed" data-regions="en-GB" /></label>
			<label data-search="german deutsch de"><input type="radio" name="language" value="de" data-name="German" data-locale="de_DE" data-prefix="de" data-files="missing" data-regions="de-AT" /></label>
			<div class="sc-group">All languages</div>
			<label data-search="bengali বাংলা bn"><input type="radio" name="language" value="bn" data-name="Bengali" data-locale="bn_BD" data-prefix="bn" data-files="missing" data-regions="" /></label>
			<label data-search="francais francais fr"><input type="radio" name="language" value="fr" data-name="French" data-locale="fr_FR" data-prefix="fr" data-files="missing" data-regions="" /></label>
			<label data-search="spanish espanol es" data-search-regions="spanish (mexico) espanol (mexico) es-mx spanish (chile) espanol (chile) es-cl"><input type="radio" name="language" value="es" data-added data-name="Spanish" data-locale="es_ES" data-prefix="es" data-files="installed" data-regions="es-MX es-CL" /></label>
			<p data-sitechorus-no-match hidden>No language matches.</p>
		</fieldset>
		<div data-sitechorus-summary>Choose a language.</div>
		<details data-sitechorus-address open>
			<summary>Change address</summary>
			<input type="radio" name="address_mode" value="prefix" checked />
			<input type="radio" name="address_mode" value="domain" />
			<input type="text" name="prefix" data-sitechorus-prefix />
			<p data-sitechorus-prefix-preview></p>
			<input type="text" name="domain" />
		</details>
		<label data-sitechorus-install><input type="checkbox" name="install_files" checked /><span data-sitechorus-install-label>Install</span></label>
		<details data-sitechorus-region>
			<summary>Add a region or market</summary>
			<select data-sitechorus-region-select name="region">
				<option value="">None</option>
				<optgroup label="English" data-language="en"><option value="en-GB" data-name="English (United Kingdom)" data-locale="en_GB">United Kingdom</option></optgroup>
				<optgroup label="German" data-language="de"><option value="de-AT" data-name="German (Austria)" data-locale="de_AT">Austria</option></optgroup>
				<optgroup label="Spanish" data-language="es"><option value="es-CL" disabled data-name="Spanish (Chile)" data-locale="es_CL" data-search="spanish (chile) espanol (chile) es-cl">Chile (already added)</option><option value="es-MX" data-name="Spanish (Mexico)" data-locale="es_MX" data-search="spanish (mexico) espanol (mexico) es-mx">Mexico</option></optgroup>
			</select>
		</details>
		<button type="submit" data-sitechorus-add-button>Add the language</button>
	</form>
</div>
</div>`;

/**
 * Changes a form control as a person would.
 *
 * @param {HTMLElement} element Control.
 */
function change( element ) {
	element.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
}

describe( 'fold', () => {
	it( 'compares names without case and accents', () => {
		expect( fold( 'Français' ) ).toBe( 'francais' );
		expect( fold( 'ENG' ) ).toBe( 'eng' );
	} );
} );

describe( 'matchesWordStart', () => {
	it( 'finds a language from the start of a word of its names or tag', () => {
		expect( matchesWordStart( 'english english en', 'eng' ) ).toBe( true );
		expect( matchesWordStart( 'bengali বাংলা bn', 'eng' ) ).toBe( false );
		expect(
			matchesWordStart(
				'portuguese (brazil) portugues do brasil pt-br',
				'pt-br'
			)
		).toBe( true );
		expect( matchesWordStart( 'german deutsch de', 'Deu' ) ).toBe( true );
		expect( matchesWordStart( 'german deutsch de', 'utsch' ) ).toBe(
			false
		);
		expect( matchesWordStart( 'german deutsch de', '  ' ) ).toBe( true );
	} );
} );

describe( 'Unsaved changes on the language page', () => {
	const page = ( start = '' ) => {
		document.body.innerHTML = `<div class="wrap sitechorus-admin">
			<div class="sc-head"><h1>German</h1><button type="submit" form="sitechorus-edit-form" class="button button-primary sc-head-action">Save</button></div>
			<div class="sc-stack sc-edit-language">
				<form id="sitechorus-edit-form">
					<input type="hidden" name="edition" value="de" />
					<input name="name" value="German" />
					<input type="radio" name="update_rule" value="publish" checked />
					<input type="radio" name="update_rule" value="draft" />
				</form>
				<form class="sc-inline-form"><button type="submit" class="button">Move up</button></form>
				<div class="sc-sticky-bar sc-unsaved-bar" data-sitechorus-unsaved="sitechorus-edit-form"${ start } hidden><span class="sc-grow"><strong>Unsaved changes</strong></span><button type="submit" form="sitechorus-edit-form" class="button button-primary">Save</button></div>
			</div>
		</div>`;
		enhanceUnsavedChanges( document );
		return document.querySelector( '[data-sitechorus-unsaved]' );
	};
	// Whether leaving the page asks first.
	const leave = () => {
		const event = new window.Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( event );
		return event.defaultPrevented;
	};
	const primaries = () =>
		Array.from( document.querySelectorAll( '.button-primary' ) ).filter(
			( button ) => ! button.closest( '[hidden]' )
		);
	const type = ( field, value ) => {
		field.value = value;
		field.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	};
	const save = () =>
		document.getElementById( 'sitechorus-edit-form' ).dispatchEvent(
			new window.Event( 'submit', {
				bubbles: true,
				cancelable: true,
			} )
		);

	it( 'shows the bar with the only Save once a field changed and asks before the page is left', () => {
		const bar = page();
		const head = document.querySelector( '.sc-head .sc-head-action' );
		expect( bar.hidden ).toBe( true );
		expect( primaries() ).toEqual( [ head ] );
		expect(
			document
				.querySelector( '.sitechorus-admin' )
				.hasAttribute( 'data-sitechorus-unsaved-watch' )
		).toBe( true );
		expect( leave() ).toBe( false );

		const name = document.querySelector( 'input[name="name"]' );
		type( name, 'Deutsch' );
		expect( bar.hidden ).toBe( false );
		expect( primaries() ).toEqual( [ bar.querySelector( 'button' ) ] );
		expect( leave() ).toBe( true );

		// Typed back to what was loaded: nothing is unsaved.
		type( name, 'German' );
		expect( bar.hidden ).toBe( true );
		expect( primaries() ).toEqual( [ head ] );
		expect( leave() ).toBe( false );

		// A choice counts too, and saving leaves without asking.
		const draft = document.querySelector( 'input[value="draft"]' );
		draft.checked = true;
		change( draft );
		expect( bar.hidden ).toBe( false );
		expect( leave() ).toBe( true );
		save();
		expect( leave() ).toBe( false );
	} );

	it( 'starts with the changes unsaved after a refused save', () => {
		const bar = page( ' data-sitechorus-unsaved-start' );
		expect( bar.hidden ).toBe( false );
		expect( primaries() ).toEqual( [ bar.querySelector( 'button' ) ] );
		expect( leave() ).toBe( true );

		// The fields as they came back are not saved yet, so typing them back changes nothing.
		const name = document.querySelector( 'input[name="name"]' );
		type( name, 'Deutsch' );
		type( name, 'German' );
		expect( bar.hidden ).toBe( false );
		save();
		expect( leave() ).toBe( false );
	} );
} );

describe( 'Link as translations', () => {
	const texts = JSON.stringify( {
		sentence: '%1$s are both in %2$s. Pick one row per language.',
		two: '{0} and {1}',
		three: '{0}, {1}, and {2}',
	} );
	// The dialog opens with one row per language ticked; after a refusal it shows the rows that were sent.
	const dialog = ( second ) => {
		document.body.innerHTML = `<form><fieldset class="sc-checks" data-sitechorus-one-per-language='${ texts }'>
			<p class="sc-error" id="sitechorus-link-error" role="alert"></p>
			<input type="checkbox" id="a" name="members[]" value="post:1" data-edition="en" data-language="English" data-title="Herb spiral" checked />
			<input type="checkbox" id="b" name="members[]" value="post:2" data-edition="en" data-language="English" data-title="Herb garden"${
				second ? ' checked' : ''
			} />
			<input type="checkbox" id="c" name="members[]" value="post:3" data-edition="de" data-language="German" data-title="Kräuterspirale" checked />
			</fieldset><button type="submit">Link as translations</button></form>`;
		enhanceOnePerLanguage( document );
	};
	const sentence =
		'"Herb spiral" and "Herb garden" are both in English. Pick one row per language.';

	it( 'says so as soon as two rows of one language are ticked and holds the button until one is unticked', () => {
		dialog( false );
		const error = document.getElementById( 'sitechorus-link-error' );
		const list = document.querySelector( 'fieldset' );
		const button = document.querySelector( 'button' );
		expect( error.textContent ).toBe( '' );
		expect( button.disabled ).toBe( false );

		const second = document.getElementById( 'b' );
		second.checked = true;
		change( second );
		expect( error.textContent ).toBe( sentence );
		expect( list.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( list.getAttribute( 'aria-describedby' ) ).toBe(
			'sitechorus-link-error'
		);
		expect( button.disabled ).toBe( true );

		second.checked = false;
		change( second );
		expect( error.textContent ).toBe( '' );
		expect( list.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( button.disabled ).toBe( false );
	} );

	it( "holds a form sent with two rows of one language, with the server's sentence", () => {
		dialog( true );
		const form = document.querySelector( 'form' );
		const button = document.querySelector( 'button' );
		expect( button.disabled ).toBe( true );
		const sent = jest.fn();
		form.addEventListener( 'submit', ( event ) => {
			if ( ! event.defaultPrevented ) {
				sent();
			}
			event.preventDefault();
		} );
		form.dispatchEvent(
			new window.Event( 'submit', { bubbles: true, cancelable: true } )
		);

		expect( sent ).not.toHaveBeenCalled();
		expect(
			document.getElementById( 'sitechorus-link-error' ).textContent
		).toBe( sentence );
		const list = document.querySelector( 'fieldset' );
		expect( list.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( document.activeElement.id ).toBe( 'a' );

		// One English row left: the sentence goes and the form is sent.
		const second = document.getElementById( 'b' );
		second.checked = false;
		change( second );
		expect(
			document.getElementById( 'sitechorus-link-error' ).textContent
		).toBe( '' );
		expect( list.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( button.disabled ).toBe( false );
		form.dispatchEvent(
			new window.Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect( sent ).toHaveBeenCalledTimes( 1 );
	} );

	it( "keeps the server's other refusals when the dialog opens", () => {
		document.body.innerHTML = `<form><fieldset class="sc-checks" data-sitechorus-one-per-language='${ texts }' aria-invalid="true" aria-describedby="sitechorus-link-error">
			<p class="sc-error" id="sitechorus-link-error" role="alert">Something else went wrong.</p>
			<input type="checkbox" id="a" name="members[]" value="post:1" data-edition="en" data-language="English" data-title="Herb spiral" checked />
			<input type="checkbox" id="c" name="members[]" value="post:3" data-edition="de" data-language="German" data-title="Kräuterspirale" checked />
			</fieldset><button type="submit">Link as translations</button></form>`;
		enhanceOnePerLanguage( document );
		expect(
			document.getElementById( 'sitechorus-link-error' ).textContent
		).toBe( 'Something else went wrong.' );
		expect( document.querySelector( 'button' ).disabled ).toBe( false );
	} );

	it( 'joins lists as WordPress does', () => {
		const patterns = { two: '{0} and {1}', three: '{0}, {1}, and {2}' };
		expect( joinList( [ 'A' ], patterns ) ).toBe( 'A' );
		expect( joinList( [ 'A', 'B' ], patterns ) ).toBe( 'A and B' );
		expect( joinList( [ 'A', 'B', 'C', 'D' ], patterns ) ).toBe(
			'A, B, C, and D'
		);
	} );
} );

describe( 'remembered disclosures', () => {
	beforeEach( () => window.localStorage.clear() );

	it( 'keeps a disclosure open or closed per person', () => {
		document.body.innerHTML =
			'<div data-sitechorus-user="7"><details data-sitechorus-remember="command-line"><summary>Command line</summary></details></div>';
		rememberDisclosures( document );
		const details = document.querySelector( 'details' );
		details.open = true;
		details.dispatchEvent( new window.Event( 'toggle' ) );
		expect(
			window.localStorage.getItem( 'sitechorus:7:details:command-line' )
		).toBe( 'open' );

		document.body.innerHTML =
			'<div data-sitechorus-user="7"><details data-sitechorus-remember="command-line"><summary>Command line</summary></details></div>';
		rememberDisclosures( document );
		expect( document.querySelector( 'details' ).open ).toBe( true );
	} );

	it( 'leaves a disclosure with a field to fix open', () => {
		window.localStorage.setItem(
			'sitechorus:7:details:technical',
			'closed'
		);
		document.body.innerHTML =
			'<div data-sitechorus-user="7"><details open data-sitechorus-remember="technical"><summary>Technical details</summary><input aria-invalid="true" /></details></div>';
		rememberDisclosures( document );
		expect( document.querySelector( 'details' ).open ).toBe( true );
	} );
} );

describe( 'add a language', () => {
	let box;

	beforeEach( () => {
		document.body.innerHTML = ADD;
		box = document.querySelector( '[data-sitechorus-add-language]' );
		enhance( document );
	} );

	it( 'hides the controls that only work without JavaScript and closes the address choice', () => {
		expect( box.querySelector( '[data-sitechorus-no-js]' ).hidden ).toBe(
			true
		);
		expect( box.querySelector( '[data-sitechorus-address]' ).open ).toBe(
			false
		);
		expect(
			box.querySelector( '[data-sitechorus-add-button]' ).disabled
		).toBe( true );
	} );

	it( 'filters the list by both names and the tag from the start of a word', () => {
		const search = box.querySelector( '[data-sitechorus-language-search]' );
		const visible = () =>
			Array.from( box.querySelectorAll( '.sc-langlist label' ) )
				.filter( ( label ) => ! label.hidden )
				.map( ( label ) => label.querySelector( 'input' ).value );

		search.value = 'eng';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [ 'en' ] );

		search.value = 'bn';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [ 'bn' ] );

		search.value = 'Deutsch';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [ 'de' ] );
		expect( box.querySelectorAll( '.sc-group' )[ 1 ].hidden ).toBe( true );

		search.value = 'FRANÇAIS';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [ 'fr' ] );

		search.value = 'klingon';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [] );
		expect( box.querySelector( '[data-sitechorus-no-match]' ).hidden ).toBe(
			false
		);
	} );

	it( 'shows the address, names the button and offers the language files', () => {
		const german = box.querySelector( 'input[value="de"]' );
		german.checked = true;
		change( german );

		expect(
			box.querySelector( '[data-sitechorus-summary]' ).textContent
		).toBe(
			'German will be at example.com/de/, hidden until you go live.'
		);
		expect(
			box.querySelector( '[data-sitechorus-add-button]' ).textContent
		).toBe( 'Add German' );
		expect( box.querySelector( '[data-sitechorus-install]' ).hidden ).toBe(
			false
		);
		expect(
			box.querySelector( '[data-sitechorus-install-label]' ).textContent
		).toBe( "Install WordPress's language files for German (de_DE)" );

		const prefix = box.querySelector( '[data-sitechorus-prefix]' );
		prefix.value = 'deutsch';
		prefix.dispatchEvent( new window.Event( 'input' ) );
		expect(
			box.querySelector( '[data-sitechorus-summary]' ).textContent
		).toBe(
			'German will be at example.com/deutsch/, hidden until you go live.'
		);

		const english = box.querySelector( 'input[value="en"]' );
		english.checked = true;
		change( english );
		expect( box.querySelector( '[data-sitechorus-install]' ).hidden ).toBe(
			true
		);
	} );

	it( 'lists the regions of the chosen language and uses the chosen one', () => {
		const region = box.querySelector( '[data-sitechorus-region-select]' );
		const english = box.querySelector( 'input[value="en"]' );
		english.checked = true;
		change( english );

		expect(
			Array.from( region.options ).map( ( option ) => option.value )
		).toEqual( [ '', 'en-GB' ] );

		region.value = 'en-GB';
		change( region );
		expect(
			box.querySelector( '[data-sitechorus-summary]' ).textContent
		).toBe(
			'English (United Kingdom) will be at example.com/en-gb/, hidden until you go live.'
		);

		const french = box.querySelector( 'input[value="fr"]' );
		french.checked = true;
		change( french );
		expect( region.closest( 'details' ).hidden ).toBe( true );
		expect( region.value ).toBe( '' );
	} );

	it( 'asks for a region of a language the site already has', () => {
		const region = box.querySelector( '[data-sitechorus-region-select]' );
		const details = region.closest( 'details' );
		const button = box.querySelector( '[data-sitechorus-add-button]' );
		const summary = box.querySelector( '[data-sitechorus-summary]' );
		const spanish = box.querySelector( 'input[value="es"]' );
		spanish.checked = true;
		change( spanish );

		expect( details.open ).toBe( true );
		expect( region.value ).toBe( '' );
		expect( region.options[ 0 ].textContent ).toBe( 'Choose a region' );
		expect( summary.textContent ).toBe(
			'Spanish is already on your site. To add it for another country, choose a region, such as Mexico.'
		);
		expect( button.disabled ).toBe( true );
		expect( button.textContent ).toBe( 'Add the language' );
		expect( box.querySelector( '[data-sitechorus-install]' ).hidden ).toBe(
			true
		);

		region.value = 'es-MX';
		change( region );
		expect( summary.textContent ).toBe(
			'Spanish (Mexico) will be at example.com/es-mx/, hidden until you go live.'
		);
		expect( button.disabled ).toBe( false );
		expect( button.textContent ).toBe( 'Add Spanish (Mexico)' );
		expect(
			box.querySelector( '[data-sitechorus-prefix]' ).placeholder
		).toBe( 'es-mx' );
		expect( box.querySelector( '[data-sitechorus-install]' ).hidden ).toBe(
			false
		);

		const english = box.querySelector( 'input[value="en"]' );
		english.checked = true;
		change( english );
		expect( region.options[ 0 ].textContent ).toBe( 'None' );
		expect( button.disabled ).toBe( false );
	} );

	it( 'finds a language by its regions and chooses the one searched for', () => {
		const search = box.querySelector( '[data-sitechorus-language-search]' );
		const region = box.querySelector( '[data-sitechorus-region-select]' );
		const spanish = box.querySelector( 'input[value="es"]' );
		const visible = () =>
			Array.from( box.querySelectorAll( '.sc-langlist label' ) )
				.filter( ( label ) => ! label.hidden )
				.map( ( label ) => label.querySelector( 'input' ).value );

		search.value = 'Méx';
		search.dispatchEvent( new window.Event( 'input' ) );
		expect( visible() ).toEqual( [ 'es' ] );
		spanish.checked = true;
		change( spanish );
		expect( region.value ).toBe( 'es-MX' );
		expect( region.closest( 'details' ).open ).toBe( true );

		// The language itself was searched for, or a region the site has: nothing is chosen.
		for ( const text of [ 'es', 'chile' ] ) {
			region.value = '';
			search.value = text;
			search.dispatchEvent( new window.Event( 'input' ) );
			change( spanish );
			expect( region.value ).toBe( '' );
		}
	} );

	it( 'runs once per dialog', () => {
		expect( () =>
			enhanceAddLanguage( document.createElement( 'div' ) )
		).not.toThrow();
	} );
} );

const TEMPLATES = {
	chips: {
		missing: { label: 'Missing', tone: 'idle' },
		outdated: { label: 'Outdated', tone: 'warn' },
		decision: { label: 'Needs a decision', tone: 'bad' },
		draft: { label: 'Draft', tone: 'info' },
		unknown_baseline: { label: 'Not checked yet', tone: 'dashed' },
		up_to_date: { label: 'Up to date', tone: 'ok' },
		translating: { label: 'Translating', tone: 'info' },
	},
	editions: [ 'en' ],
	urls: {
		changes: '/changes&kind=post&id={id}&edition={edition}',
		compare: '/compare&kind=post&id={id}&edition={edition}',
		draft: '/post.php?action=edit&post={translation}',
		term: '/term.php?tag_ID={translation}',
		translate: '/translate&objects={kind}:{id}&editions={edition}',
		translating: '/jobs&status=running',
	},
};

describe( 'the Translations list', () => {
	const row = ( translation ) => ( {
		kind: 'post',
		id: 41,
		title: 'Tomaten',
		translations: { en: translation },
	} );

	it( 'draws each chip again with the link of its status', () => {
		const missing = chipFor(
			TEMPLATES,
			row( { id: null, status: 'missing', conflicts: 0 } ),
			'en',
			false
		);
		expect( missing.className ).toBe( 'sc-chip sc-chip--idle' );
		expect( missing.getAttribute( 'href' ) ).toBe(
			'/translate&objects=post:41&editions=en'
		);
		expect(
			JSON.parse( missing.getAttribute( 'data-sitechorus-translate' ) )
				.selection
		).toEqual( {
			objects: [ { kind: 'post', id: 41 } ],
		} );

		expect(
			chipFor(
				TEMPLATES,
				row( { id: 88, status: 'outdated', conflicts: 0 } ),
				'en',
				false
			).getAttribute( 'href' )
		).toBe( '/changes&kind=post&id=41&edition=en' );
		const decision = chipFor(
			TEMPLATES,
			row( { id: 88, status: 'outdated', conflicts: 2 } ),
			'en',
			false
		);
		expect( decision.textContent ).toBe( 'Needs a decision Tomaten' );
		expect( decision.getAttribute( 'href' ) ).toBe(
			'/compare&kind=post&id=41&edition=en'
		);
		expect(
			chipFor(
				TEMPLATES,
				row( { id: 88, status: 'draft', conflicts: 0 } ),
				'en',
				false
			).getAttribute( 'href' )
		).toBe( '/post.php?action=edit&post=88' );

		const busy = chipFor(
			TEMPLATES,
			row( { id: null, status: 'missing', conflicts: 0 } ),
			'en',
			true
		);
		expect( busy.className ).toBe( 'sc-chip sc-chip--info sc-chip--busy' );
		expect( busy.querySelector( '.sc-spin' ) ).not.toBeNull();
		expect( busy.textContent ).toBe( 'Translating Tomaten' );

		const term = chipFor(
			TEMPLATES,
			{
				...row( { id: 7, status: 'unknown_baseline', conflicts: 0 } ),
				kind: 'term',
			},
			'en',
			false
		);
		expect( term.getAttribute( 'href' ) ).toBe( '/term.php?tag_ID=7' );
	} );

	it( 'counts the parts an outdated translation needs, when the list knows them', () => {
		const outdated = ( parts ) =>
			chipFor(
				TEMPLATES,
				row( {
					id: 88,
					status: 'outdated',
					conflicts: 0,
					changed_parts: parts,
				} ),
				'en',
				false
			).textContent;

		expect( outdated( 3 ) ).toBe( 'Outdated · 3 parts Tomaten' );
		expect( outdated( 1 ) ).toBe( 'Outdated · 1 part Tomaten' );
		expect( outdated( null ) ).toBe( 'Outdated Tomaten' );
		expect( outdated( undefined ) ).toBe( 'Outdated Tomaten' );
	} );

	it( 'draws a market page with its market address, and a page left out of a market with the Translate dialog', () => {
		const templates = {
			...TEMPLATES,
			chips: {
				...TEMPLATES.chips,
				market_page: { label: 'Market page', tone: 'info' },
				not_in_market: { label: 'Not in this market', tone: 'dashed' },
			},
		};
		const shown = chipFor(
			templates,
			row( {
				id: null,
				status: 'market_page',
				url: 'https://example.com/at/tomaten/',
				conflicts: 0,
			} ),
			'en',
			false
		);
		expect( shown.className ).toBe( 'sc-chip sc-chip--info' );
		expect( shown.getAttribute( 'href' ) ).toBe(
			'https://example.com/at/tomaten/'
		);
		expect( shown.textContent ).toBe( 'Market page Tomaten' );
		expect( shown.hasAttribute( 'data-sitechorus-translate' ) ).toBe(
			false
		);

		// Without an address there is nothing to link.
		expect(
			chipFor(
				templates,
				row( {
					id: null,
					status: 'market_page',
					url: null,
					conflicts: 0,
				} ),
				'en',
				false
			).tagName
		).toBe( 'SPAN' );

		const left = chipFor(
			templates,
			row( {
				id: null,
				status: 'left_untranslated',
				left_untranslated_by: 'market',
				conflicts: 0,
			} ),
			'en',
			false
		);
		expect( left.className ).toBe( 'sc-chip sc-chip--dashed' );
		expect( left.textContent ).toBe( 'Not in this market Tomaten' );
		expect( left.getAttribute( 'href' ) ).toBe(
			'/translate&objects=post:41&editions=en'
		);
		expect( left.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
	} );

	it( 'says why a market does not show a page or a term', () => {
		const templates = {
			...TEMPLATES,
			names: { en: 'English', 'de-at': 'German (Austria)' },
			title: '"{title}"',
			kinds: {
				post: { post: 'Posts' },
				term: { category: 'Categories' },
			},
			reasons: {
				type: '{kind} are not chosen for market pages.',
				left_out: 'Left out of {language}.',
				address: '{title} has this address in {language}.',
				empty: 'Nothing in it is shown in {language}.',
				address_unnamed: 'Another page has this address in {language}.',
			},
		};
		const line = ( entry, more = {} ) =>
			reasonFor(
				templates,
				{
					kind: 'post',
					type: 'post',
					id: 41,
					translations: { 'de-at': entry },
					...more,
				},
				'de-at'
			).map( ( element ) => [ element.className, element.textContent ] );
		const says = ( sentence ) => [ [ 'sc-reason', sentence ] ];
		const address = { market_reason: 'address' };
		const taken = { kind: 'post', id: 57, edition: 'de-at' };

		expect( line( { market_reason: 'type' } ) ).toEqual(
			says( 'Posts are not chosen for market pages.' )
		);
		expect(
			line(
				{ market_reason: 'type' },
				{ kind: 'term', type: 'category' }
			)
		).toEqual( says( 'Categories are not chosen for market pages.' ) );
		expect( line( { market_reason: 'left_out' } ) ).toEqual(
			says( 'Left out of German (Austria).' )
		);
		expect( line( { market_reason: 'empty' } ) ).toEqual(
			says( 'Nothing in it is shown in German (Austria).' )
		);
		// Titles are shown as they are, whatever they hold.
		expect(
			line( {
				...address,
				taken_by: { ...taken, title: '<b>{language}</b> $& Wien' },
			} )
		).toEqual(
			says(
				'"<b>{language}</b> $& Wien" has this address in German (Austria).'
			)
		);
		expect(
			line( { ...address, taken_by: { ...taken, title: '' } } )
		).toEqual( says( 'post 57 has this address in German (Austria).' ) );
		expect( line( { ...address, taken_by: null } ) ).toEqual(
			says( 'Another page has this address in German (Austria).' )
		);
		expect( line( { market_reason: null } ) ).toEqual( [] );
		expect(
			reasonFor( templates, { kind: 'post', type: 'post' }, 'en' )
		).toEqual( [] );
	} );

	it( 'names the language a page is kept only in, and the role of an adapted version', () => {
		const templates = {
			...TEMPLATES,
			chips: {
				...TEMPLATES.chips,
				market_only: { label: 'Only in {language}', tone: 'dashed' },
			},
			adapted: 'Adapted version',
			names: { en: 'English', 'de-at': 'German (Austria)' },
		};
		const only = chipFor(
			templates,
			{
				...row( {
					id: null,
					role: null,
					status: 'left_untranslated',
					left_untranslated_by: 'market_only',
					conflicts: 0,
				} ),
				edition: 'de-at',
			},
			'en',
			false
		);
		expect( only.className ).toBe( 'sc-chip sc-chip--dashed' );
		expect( only.textContent ).toBe( 'Only in German (Austria) Tomaten' );
		expect( only.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );

		const version = ( role ) =>
			roleFor(
				templates,
				row( { id: 88, role, status: 'outdated', conflicts: 0 } ),
				'en'
			);
		expect( version( 'adaptation' ) ).toHaveLength( 1 );
		expect( version( 'adaptation' )[ 0 ].textContent ).toBe(
			'Adapted version'
		);
		expect( version( 'translation' ) ).toEqual( [] );
		expect( roleFor( templates, row( undefined ), 'en' ) ).toEqual( [] );
	} );

	it( 'finds the rows runs work on from the running and queued runs', async () => {
		const apiFetch = jest.fn( async ( { path } ) => {
			if ( path.startsWith( '/sitechorus/v1/jobs?status=running' ) ) {
				return { items: [ { id: 'RUN' } ] };
			}
			if ( path.startsWith( '/sitechorus/v1/jobs?status=queued' ) ) {
				return { items: [] };
			}
			return {
				items: [
					{
						object: { kind: 'post', id: 41 },
						edition: 'en',
						status: 'running',
					},
					{
						object: { kind: 'post', id: 42 },
						edition: 'en',
						status: 'done',
					},
					{
						object: { kind: 'term', id: 7 },
						edition: 'fr',
						status: 'waiting',
					},
				],
			};
		} );

		expect( Array.from( await activePairs( apiFetch ) ).sort() ).toEqual( [
			'post:41|en',
			'term:7|fr',
		] );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/sitechorus/v1/jobs/RUN',
		} );
	} );

	it( 'shows the bulk bar once rows are checked and checks ranges with Shift', () => {
		document.body.innerHTML = `
			<form data-sitechorus-bulk-form action="/wp-admin/admin.php">
				<input type="hidden" name="edition" value="en" />
				<div data-sitechorus-bulk-bar><select name="bulk"><option value="">Bulk actions</option><option value="translate">Translate…</option></select><button type="submit">Apply</button><span data-sitechorus-bulk-count></span></div>
				<table><tbody>
					<tr data-sitechorus-row="post:1" data-sitechorus-type="post"><td><input type="checkbox" name="rows[]" value="post:1" /></td></tr>
					<tr data-sitechorus-row="post:2" data-sitechorus-type="page"><td><input type="checkbox" name="rows[]" value="post:2" /></td></tr>
					<tr data-sitechorus-row="post:3" data-sitechorus-type="post"><td><input type="checkbox" name="rows[]" value="post:3" /></td></tr>
				</tbody></table>
			</form>`;
		enhanceBulk( document );
		const form = document.querySelector( 'form' );
		const bar = form.querySelector( '[data-sitechorus-bulk-bar]' );
		const boxes = form.querySelectorAll( 'input[name="rows[]"]' );

		expect( bar.hidden ).toBe( true );
		boxes[ 0 ].click();
		expect( bar.hidden ).toBe( false );
		boxes[ 2 ].dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true, shiftKey: true } )
		);
		expect( Array.from( boxes ).map( ( box ) => box.checked ) ).toEqual( [
			true,
			true,
			true,
		] );
		expect(
			form.querySelector( '[data-sitechorus-bulk-count]' ).textContent
		).toBe( '3 checked' );

		const open = jest.fn();
		window.sitechorus = { translate: { open } };
		form.elements.bulk.value = 'translate';
		form.dispatchEvent(
			new window.Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect( open ).toHaveBeenCalledWith(
			{
				selection: {
					objects: [
						{ kind: 'post', id: 1 },
						{ kind: 'post', id: 2 },
						{ kind: 'post', id: 3 },
					],
				},
				// The rows' types, so the dialog's heading says "2 posts and 1 page" before its estimate answers.
				counts: {
					posts: 3,
					terms: 0,
					media: 0,
					post_types: { post: 2, page: 1 },
					taxonomies: {},
				},
				editions: [ 'en' ],
				title: '',
				from: 'translations',
			},
			form.querySelector( 'button[type="submit"]' )
		);
		delete window.sitechorus;
	} );

	it( 'checks the whole page from the header, then offers everything that matches', () => {
		document.body.innerHTML = `
			<form data-sitechorus-bulk-form action="/wp-admin/admin.php">
				<input type="hidden" name="page" value="sitechorus-translations" />
				<input type="hidden" name="edition" value="de" />
				<input type="hidden" name="status" value="unknown_baseline" />
				<div data-sitechorus-bulk-bar><select name="bulk"><option value="">Bulk actions</option><option value="mark">Mark</option></select><button type="submit">Apply</button><span data-sitechorus-bulk-count></span>
				<label data-sitechorus-select-matching hidden><input type="checkbox" name="all" value="1" /> Select all 136 that match</label></div>
				<table><thead><tr><th><input type="checkbox" data-sitechorus-select-page /></th></tr></thead><tbody>
					<tr data-sitechorus-row="post:1"><td><input type="checkbox" name="rows[]" value="post:1" /></td></tr>
					<tr data-sitechorus-row="post:2"><td><input type="checkbox" name="rows[]" value="post:2" /></td></tr>
				</tbody></table>
			</form>`;
		enhanceBulk( document );
		const form = document.querySelector( 'form' );
		const page = form.querySelector( '[data-sitechorus-select-page]' );
		const matching = form.querySelector(
			'[data-sitechorus-select-matching]'
		);

		page.click();
		expect(
			Array.from( form.querySelectorAll( 'input[name="rows[]"]' ) ).map(
				( box ) => box.checked
			)
		).toEqual( [ true, true ] );
		expect( matching.hidden ).toBe( false );

		// Unchecking a row hides the offer and takes it back.
		matching.querySelector( 'input' ).checked = true;
		form.querySelector( 'input[value="post:2"]' ).click();
		expect( matching.hidden ).toBe( true );
		expect( matching.querySelector( 'input' ).checked ).toBe( false );
		expect( page.indeterminate ).toBe( true );
	} );

	it( "opens a bulk dialog with the list's filter, the rows or everything that matches", () => {
		const filter = { edition: 'de', status: 'missing', search: 'tomato' };

		expect(
			bulkDialogArgs( 'leave', filter, [ 'post:1', 'term:3' ], false )
		).toEqual( {
			edition: 'de',
			status: 'missing',
			search: 'tomato',
			page: 'sitechorus-translations',
			view: 'leave',
			left: '1',
			objects: 'post:1,term:3',
		} );
		expect( bulkDialogArgs( 'unleave', filter, [], true ) ).toEqual( {
			edition: 'de',
			status: 'missing',
			search: 'tomato',
			page: 'sitechorus-translations',
			view: 'leave',
			left: '0',
			all: 'filter',
		} );
		expect(
			bulkDialogArgs( 'mark', filter, [ 'post:1' ], false ).view
		).toBe( 'mark' );

		// "Leave out of …" and "Show in …" share the market dialog.
		const austria = { edition: 'de-at', status: 'market_page' };
		expect(
			bulkDialogArgs( 'market_out', austria, [ 'post:1' ], false )
		).toEqual( {
			edition: 'de-at',
			status: 'market_page',
			page: 'sitechorus-translations',
			view: 'market',
			shown: '0',
			objects: 'post:1',
		} );
		expect( bulkDialogArgs( 'market_in', austria, [], true ) ).toEqual( {
			edition: 'de-at',
			status: 'market_page',
			page: 'sitechorus-translations',
			view: 'market',
			shown: '1',
			all: 'filter',
		} );
	} );
} );

describe( 'the Translations list after the Translate dialog', () => {
	it( 'redraws every visible row when the dialog changed something', async () => {
		document.body.innerHTML = `
			<table data-sitechorus-translations='${ JSON.stringify( TEMPLATES ) }'><tbody>
				<tr data-sitechorus-row="post:41"><td><span data-sitechorus-chip="en"><a class="sc-chip sc-chip--idle">Missing</a></span></td></tr>
			</tbody></table>`;
		const calls = [];
		window.wp = {
			apiFetch: jest.fn( async ( { path } ) => {
				calls.push( path );
				if ( path.startsWith( '/sitechorus/v1/jobs' ) ) {
					return { items: [] };
				}
				return {
					items: [
						{
							kind: 'post',
							id: 41,
							edition: 'de',
							title: 'Tomaten',
							translations: {
								en: {
									id: 90,
									status: 'draft',
									conflicts: 0,
								},
							},
						},
					],
				};
			} ),
		};
		followTranslations( document );

		document.dispatchEvent(
			new window.CustomEvent( 'sitechorus-translated' )
		);
		for ( let index = 0; index < 5; index++ ) {
			await Promise.resolve();
		}

		expect( calls ).toContain(
			'/sitechorus/v1/content?include=41&limit=100'
		);
		expect(
			document.querySelector( '[data-sitechorus-chip="en"]' ).textContent
		).toBe( 'Draft Tomaten' );
		delete window.wp;
	} );
} );

describe( 'the Job screen', () => {
	const SENTENCE =
		'Paused: UnSpar cannot translate right now. SiteChorus tries again at 14:20 and goes on by itself when UnSpar works again. Nothing waiting was charged.';

	/**
	 * The screen as the server renders it.
	 *
	 * @param {string} intro  Sentence under the title.
	 * @param {number} done   Items done.
	 * @param {string} paused When a paused run tries again, empty when it is not paused.
	 * @return {string} HTML.
	 */
	const screen = ( intro, done, paused ) => `
		<div class="sitechorus-admin">
			<div class="sc-head"><h1>Run</h1></div>
			<p class="sc-intro">${ intro }</p>
			<div data-sitechorus-job="RUN1" data-sitechorus-job-status="running" data-sitechorus-job-done="${ done }" data-sitechorus-job-paused="${ paused }">${ done } of 10 done.</div>
			<div aria-live="polite" data-sitechorus-live></div>
		</div>`;

	/**
	 * What a screen reader is told last.
	 *
	 * @return {string} Message.
	 */
	const spoken = () => {
		jest.advanceTimersByTime( 60 );
		return document.querySelector( '[data-sitechorus-live]' ).textContent;
	};

	const settle = async () => {
		for ( let index = 0; index < 10; index++ ) {
			await Promise.resolve();
		}
	};

	afterEach( () => {
		jest.useRealTimers();
		delete window.wp;
		delete window.fetch;
	} );

	it( 'shows a pause of the run and that it goes on again without a reload by hand', async () => {
		jest.useFakeTimers();
		const at = '2026-12-16T13:20:00+00:00';
		const run = {
			id: 'RUN1',
			status: 'running',
			progress: { done: 0, total: 10, failed: 0 },
			counts: { waiting: 10 },
			cancel_requested: false,
			paused: null,
		};
		let answer = run;
		let html = '';
		window.wp = { apiFetch: jest.fn( async () => answer ) };
		window.fetch = jest.fn( async () => ( { text: async () => html } ) );

		document.body.innerHTML = screen( 'Started by Lena.', 0, '' );
		followJob( document );

		// Nothing moved: the page stays as it is.
		jest.advanceTimersByTime( 5000 );
		await settle();
		expect( window.wp.apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( window.fetch ).not.toHaveBeenCalled();

		// UnSpar is down: no item is done or failed, only the pause is new.
		answer = {
			...run,
			paused: { next_try_at: at, sentence: SENTENCE },
		};
		html = screen( `Started by Lena. ${ SENTENCE }`, 0, at );
		jest.advanceTimersByTime( 5000 );
		await settle();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( document.querySelector( '.sc-intro' ).textContent ).toBe(
			`Started by Lena. ${ SENTENCE }`
		);
		expect( spoken() ).toBe( `0 of 10 done. ${ SENTENCE }` );

		// It goes on.
		answer = { ...run, progress: { done: 4, total: 10, failed: 0 } };
		html = screen( 'Started by Lena.', 4, '' );
		jest.advanceTimersByTime( 5000 );
		await settle();
		expect( document.querySelector( '.sc-intro' ).textContent ).toBe(
			'Started by Lena.'
		);
		expect( spoken() ).toBe( '4 of 10 done.' );
	} );

	it( 'opened while the run is paused, it reloads only once the pause changed', async () => {
		jest.useFakeTimers();
		const at = '2026-12-16T13:20:00+00:00';
		window.wp = {
			apiFetch: jest.fn( async () => ( {
				id: 'RUN1',
				status: 'running',
				progress: { done: 0, total: 10 },
				counts: {},
				cancel_requested: false,
				paused: { next_try_at: at, sentence: SENTENCE },
			} ) ),
		};
		window.fetch = jest.fn();
		document.body.innerHTML = screen( SENTENCE, 0, at );
		followJob( document );

		jest.advanceTimersByTime( 10000 );
		await settle();
		expect( window.wp.apiFetch ).toHaveBeenCalled();
		expect( window.fetch ).not.toHaveBeenCalled();
	} );
} );
