/**
 * The script of side by side: jumping between rows that need attention,
 * editing in place with Ctrl+Enter and Escape, the bar for several parts
 * being edited, saving and settling through the API with announcements,
 * and refusals shown under the part.
 */
import apiFetch from '@wordpress/api-fetch';

// The script starts itself on load; the tests start it on their page.
window.sitechorusCompareStarted = true;

const {
	attentionRow,
	partSentence,
	refusal,
	saveRequest,
	start,
} = require( '../../assets/src/compare' );

/**
 * Text as the screen escapes it.
 *
 * @param {string} text Text.
 * @return {string} HTML.
 */
function escaped( text ) {
	return text
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

/**
 * One row as the screen prints it.
 *
 * @param {string} key  Part key.
 * @param {string} text Translation.
 * @param {Object} more `attention`, `markers`, `decision`.
 * @return {string} HTML.
 */
function row( key, text, more = {} ) {
	const editor = `
		<details class="sc-edit" data-sitechorus-editor>
			<summary>Edit<span class="screen-reader-text"> German ${ key }</span></summary>
			<form method="post" action="/wp-admin/admin.php?page=sitechorus-compare" class="sc-edit-form" data-sitechorus-save="${
				more.decision ? 'text' : 'save'
			}">
				<input type="hidden" name="sitechorus_action" value="${
					more.decision ? 'text' : 'save'
				}" />
				<input type="hidden" name="key" value="${ key }" />
				<input type="hidden" name="hash" value="sha256:${ key }" />
				<input type="hidden" name="target_hash" value="sha256:t-${ key }" />
				<label for="t-${ key }">German text of ${ key }</label>
				<textarea id="t-${ key }" name="text">${ text }</textarea>
				<p class="sc-error" data-sitechorus-error hidden></p>
				<p class="sc-help" data-sitechorus-help${ more.markers ? '' : ' hidden' }>${
					more.markers
						? `<span data-sitechorus-markers-help>${ escaped(
								more.markers
							) }</span>`
						: ''
				}</p>
				<button type="submit" class="button button-primary">Save</button>
				<button type="button" class="button" data-sitechorus-cancel hidden>Cancel</button>
			</form>
		</details>`;
	const keep = more.decision
		? `<form method="post" class="sc-inline-form" data-sitechorus-resolve="keep">
				<input type="hidden" name="sitechorus_action" value="keep" />
				<input type="hidden" name="key" value="${ key }" />
				<button type="submit">Keep mine</button>
			</form>`
		: '';
	return `
		<div class="sc-part" id="sc-part-${ key }" tabindex="-1" data-sitechorus-part="${ key }"${
			more.attention ? ' data-sitechorus-attention' : ''
		} data-sitechorus-markers="${ more.markers || '' }">
			<div class="sc-trans" lang="de">
				<div class="sc-text" data-sitechorus-text>${ text }</div>
				${ keep }
				${ editor }
			</div>
		</div>`;
}

/**
 * The screen.
 *
 * @param {string} rows Rows.
 * @return {string} HTML.
 */
function screen( rows ) {
	return `
		<div class="wrap sitechorus-admin">
			<div class="sc-head"><h1>DE Watering tomatoes</h1><span class="sc-chip">Needs a decision</span></div>
			<div class="sc-live" data-sitechorus-live aria-live="polite"></div>
			<div data-sitechorus-swap="chips"><nav>All parts 3</nav></div>
			<section class="sc-card" data-sitechorus-parts>
				<div class="sc-compare" data-sitechorus-compare='{"id":41,"edition":"de","batch":"01BATCH","name":"German"}'>
					${ rows }
				</div>
			</section>
			<div class="sc-sticky-bar" data-sitechorus-edit-bar hidden>
				<strong data-sitechorus-edit-count></strong>
				<button type="button" data-sitechorus-cancel-all>Cancel all</button>
				<button type="button" data-sitechorus-save-all>Save all</button>
			</div>
		</div>`;
}

const ROWS =
	row( 'title', 'DE Watering tomatoes' ) +
	row( 'blocks-1-p', 'DE Tomatoes need water.', { attention: true } ) +
	row( 'blocks-2-p', 'DE Read the <1>guide</1>.', {
		markers: 'Keep the markers <1> and </1>; they stand for the link.',
	} ) +
	row( 'blocks-3-p', 'Meine Worte.', { attention: true, decision: true } );

async function settle() {
	for ( let index = 0; index < 40; index++ ) {
		await Promise.resolve();
	}
}

function press( target, name, options = {} ) {
	target.dispatchEvent(
		new window.KeyboardEvent( 'keydown', {
			key: name,
			bubbles: true,
			cancelable: true,
			...options,
		} )
	);
}

function editorOf( part ) {
	return document.querySelector(
		`[data-sitechorus-part="${ part }"] details[data-sitechorus-editor]`
	);
}

function live() {
	return document.querySelector( '[data-sitechorus-live]' ).textContent;
}

beforeEach( () => {
	jest.useFakeTimers();
	document.body.innerHTML = screen( ROWS );
	// The listeners go on the body, which each test replaces.
	start( document.body );
	window.fetch = jest.fn( async () => ( {
		text: async () => document.body.innerHTML,
	} ) );
} );

afterEach( () => {
	jest.useRealTimers();
	apiFetch.mockClear();
	// Each test starts the script on a fresh body.
	document.documentElement.replaceChild(
		document.createElement( 'body' ),
		document.body
	);
} );

describe( 'the keyboard', () => {
	test( 'Alt+Down and Alt+Up jump between the rows that need attention', () => {
		const first = document.querySelector(
			'[data-sitechorus-part="title"]'
		);
		first.focus();

		press( first, 'ArrowDown', { altKey: true } );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-1-p' );

		press( document.activeElement, 'ArrowDown', { altKey: true } );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-3-p' );

		press( document.activeElement, 'ArrowUp', { altKey: true } );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-1-p' );

		// Arrow keys alone never move between rows.
		press( document.activeElement, 'ArrowDown' );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-1-p' );
	} );

	test( 'the next row is found from inside a row too', () => {
		const inside = document.querySelector( '#t-blocks-2-p' );
		expect(
			attentionRow( inside, 1 ).getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-3-p' );
		expect(
			attentionRow( inside, -1 ).getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-1-p' );
	} );

	test( 'the keyboard help and Cancel show only with the script', () => {
		// The screen prints neither.
		const page = document.createElement( 'div' );
		page.innerHTML = screen( ROWS );
		expect( page.textContent ).not.toContain( 'Ctrl+Enter' );

		const title = document.querySelector(
			'[data-sitechorus-part="title"] [data-sitechorus-help]'
		);
		expect( title.hidden ).toBe( false );
		expect( title.textContent ).toBe( 'Ctrl+Enter saves, Escape cancels.' );
		expect(
			document.querySelector(
				'[data-sitechorus-part="blocks-2-p"] [data-sitechorus-help]'
			).textContent
		).toBe(
			'Keep the markers <1> and </1>; they stand for the link. Ctrl+Enter saves, Escape cancels.'
		);
		expect(
			document.querySelectorAll( '[data-sitechorus-keys]' )
		).toHaveLength( 4 );
		expect(
			document.querySelector( '[data-sitechorus-cancel]' ).hidden
		).toBe( false );
	} );

	test( 'clicking the text opens the editor in place; Escape cancels and keeps the old text', () => {
		document
			.querySelector(
				'[data-sitechorus-part="blocks-1-p"] [data-sitechorus-text]'
			)
			.click();
		const details = editorOf( 'blocks-1-p' );
		const textarea = details.querySelector( 'textarea' );

		expect( details.open ).toBe( true );
		expect( document.activeElement ).toBe( textarea );

		textarea.value = 'Changed my mind.';
		press( textarea, 'Escape' );

		expect( details.open ).toBe( false );
		expect( textarea.value ).toBe( 'DE Tomatoes need water.' );
		expect( document.activeElement ).toBe(
			details.querySelector( 'summary' )
		);
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'several parts being edited', () => {
	test( 'the sticky bar counts them and "Cancel all" closes them', () => {
		const bar = document.querySelector( '[data-sitechorus-edit-bar]' );
		document
			.querySelector(
				'[data-sitechorus-part="title"] [data-sitechorus-text]'
			)
			.click();
		expect( bar.hidden ).toBe( true );

		document
			.querySelector(
				'[data-sitechorus-part="blocks-1-p"] [data-sitechorus-text]'
			)
			.click();
		expect( bar.hidden ).toBe( false );
		expect( bar.textContent ).toContain( '2 parts being edited' );

		document.querySelector( '[data-sitechorus-cancel-all]' ).click();
		expect( bar.hidden ).toBe( true );
		expect(
			document.querySelectorAll( 'details[data-sitechorus-editor][open]' )
		).toHaveLength( 0 );
	} );

	test( '"Save all" saves each part', async () => {
		apiFetch.respond( () => ( { applied: [ 'x' ] } ) );
		document
			.querySelector(
				'[data-sitechorus-part="title"] [data-sitechorus-text]'
			)
			.click();
		document
			.querySelector(
				'[data-sitechorus-part="blocks-1-p"] [data-sitechorus-text]'
			)
			.click();

		document.querySelector( '[data-sitechorus-save-all]' ).click();
		await settle();
		await settle();

		expect(
			apiFetch.mock.calls.map(
				( call ) => call[ 0 ].data.segments[ 0 ].key
			)
		).toEqual( [ 'title', 'blocks-1-p' ] );
	} );
} );

describe( 'saving', () => {
	test( 'Ctrl+Enter saves the part by hand and announces it', async () => {
		apiFetch.respond( () => ( { applied: [ 'blocks-1-p' ] } ) );
		document
			.querySelector(
				'[data-sitechorus-part="blocks-1-p"] [data-sitechorus-text]'
			)
			.click();
		const textarea = editorOf( 'blocks-1-p' ).querySelector( 'textarea' );
		textarea.value = 'Tomaten brauchen Wasser.';

		press( textarea, 'Enter', { ctrlKey: true } );
		await settle();
		jest.advanceTimersByTime( 100 );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/sitechorus/v1/content/post/41/translations/de/segments',
			method: 'PUT',
			data: {
				batch_id: '01BATCH',
				segments: [
					{
						key: 'blocks-1-p',
						hash: 'sha256:blocks-1-p',
						text: 'Tomaten brauchen Wasser.',
						target_hash: 'sha256:t-blocks-1-p',
					},
				],
				edited_by_hand: true,
			},
		} );
		expect( live() ).toBe(
			'Saved. This part is now yours; automatic updates will not overwrite it.'
		);
		expect( window.fetch ).toHaveBeenCalled();
	} );

	test( 'a part saved with Ctrl+Enter closes its editor and leaves the parts being edited at once', async () => {
		apiFetch.respond( () => ( { applied: [ 'blocks-1-p' ] } ) );
		// Reading the screen again waits (a busy server).
		window.fetch = jest.fn( () => new Promise( () => {} ) );
		const bar = document.querySelector( '[data-sitechorus-edit-bar]' );
		for ( const part of [ 'title', 'blocks-1-p', 'blocks-2-p' ] ) {
			document
				.querySelector(
					`[data-sitechorus-part="${ part }"] [data-sitechorus-text]`
				)
				.click();
		}
		expect( bar.textContent ).toContain( '3 parts being edited' );
		const details = editorOf( 'blocks-1-p' );
		const textarea = details.querySelector( 'textarea' );
		textarea.value = 'Tomaten brauchen Wasser.';

		press( textarea, 'Enter', { ctrlKey: true } );
		await settle();

		expect( window.fetch ).toHaveBeenCalled();
		expect( details.open ).toBe( false );
		expect( bar.hidden ).toBe( false );
		expect( bar.textContent ).toContain( '2 parts being edited' );
		expect( editorOf( 'title' ).open ).toBe( true );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-1-p' );
		// Opened again, it starts from the saved text.
		textarea.value = 'Something else.';
		press( textarea, 'Escape' );
		expect( textarea.value ).toBe( 'Tomaten brauchen Wasser.' );
	} );

	test( 'a lost marker is refused under the part with its sentence', async () => {
		apiFetch.respond( () => {
			throw {
				code: 'sitechorus_segments_rejected',
				message:
					'1 part was sent and could not be applied, so nothing was changed.',
				data: {
					status: 409,
					details: {
						rejected: [
							{
								key: 'blocks-2-p',
								code: 'sitechorus_placeholder_mismatch',
								message:
									'The text for part "blocks/2/p" must keep each of the markers <1> </1>.',
							},
						],
					},
				},
			};
		} );
		const details = editorOf( 'blocks-2-p' );
		document
			.querySelector(
				'[data-sitechorus-part="blocks-2-p"] [data-sitechorus-text]'
			)
			.click();
		details.querySelector( 'textarea' ).value = 'Lies den Ratgeber.';

		details.querySelector( 'form' ).dispatchEvent(
			new window.Event( 'submit', {
				bubbles: true,
				cancelable: true,
			} )
		);
		await settle();
		jest.advanceTimersByTime( 100 );

		const error = details.querySelector( '[data-sitechorus-error]' );
		expect( error.hidden ).toBe( false );
		expect( error.textContent ).toBe(
			'Keep the markers <1> and </1>; they stand for the link.'
		);
		expect(
			details.querySelector( 'textarea' ).getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect( details.open ).toBe( true );
		expect( live() ).toBe(
			'Keep the markers <1> and </1>; they stand for the link.'
		);
		expect( window.fetch ).not.toHaveBeenCalled();

		// The sentence shows once: the help under the editor gives way to it.
		const help = details.querySelector( '[data-sitechorus-markers-help]' );
		expect( help.hidden ).toBe( true );
		press( details.querySelector( 'textarea' ), 'Escape' );
		expect( error.hidden ).toBe( true );
		expect( help.hidden ).toBe( false );
	} );

	test( 'a part someone else changed meanwhile is refused', () => {
		const found = refusal( {
			code: 'sitechorus_segments_rejected',
			message: 'None could be applied.',
			data: {
				details: {
					rejected: [
						{
							code: 'sitechorus_target_changed',
							message: 'Fetch it again.',
						},
					],
				},
			},
		} );

		expect( found.code ).toBe( 'sitechorus_target_changed' );
		expect( partSentence( found.code, found.message, null ) ).toBe(
			'This part changed since you opened the page. Reload to see the current text.'
		);
		expect(
			partSentence(
				'sitechorus_forbidden_objects',
				'You do not have permission to edit this translation.',
				null
			)
		).toBe( 'You do not have permission to edit this translation.' );
	} );

	test( 'a translation more public than its original says what to do first', () => {
		const found = refusal( {
			code: 'sitechorus_original_not_public',
			message:
				'The original is not published, so its translation was not changed.',
			data: {
				details: { reason: 'not_published', post: 42, source: 41 },
				next_step: {
					text: 'Publish the original first, then update the translation.',
				},
			},
		} );

		expect( found.code ).toBe( 'sitechorus_original_not_public' );
		expect( partSentence( found.code, found.message, null ) ).toBe(
			'The original is not published, so its translation was not changed. Publish the original first, then update the translation.'
		);

		// Other refusals keep their own sentence; their next steps are written for API clients.
		expect(
			refusal( {
				code: 'sitechorus_translation_busy',
				message: 'Another update of this translation is running.',
				data: { next_step: { text: 'Wait a moment.' } },
			} ).message
		).toBe( 'Another update of this translation is running.' );
	} );

	test( "a decision's own text goes to the decisions route", () => {
		const form = editorOf( 'blocks-3-p' ).querySelector( 'form' );
		form.querySelector( 'textarea' ).value = 'Neue Worte.';

		expect(
			saveRequest( form, { id: 41, edition: 'de', batch: 'B' } )
		).toEqual( {
			path: '/sitechorus/v1/content/post/41/conflicts',
			method: 'POST',
			data: {
				edition: 'de',
				key: 'blocks-3-p',
				resolution: 'text',
				text: 'Neue Worte.',
			},
		} );
	} );
} );

describe( 'decisions', () => {
	test( '"Keep mine" settles the decision, announces it and reads the row again', async () => {
		apiFetch.respond( () => ( { action: 'resolve_conflict' } ) );
		const calm = screen(
			ROWS.replace(
				'data-sitechorus-part="blocks-3-p" data-sitechorus-attention',
				'data-sitechorus-part="blocks-3-p"'
			)
		).replace( 'Needs a decision', 'Up to date' );
		window.fetch = jest.fn( async () => ( { text: async () => calm } ) );

		document
			.querySelector( '[data-sitechorus-resolve="keep"]' )
			.dispatchEvent(
				new window.Event( 'submit', {
					bubbles: true,
					cancelable: true,
				} )
			);
		await settle();
		await settle();
		jest.advanceTimersByTime( 100 );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/sitechorus/v1/content/post/41/conflicts',
			method: 'POST',
			data: { edition: 'de', key: 'blocks-3-p', resolution: 'keep' },
		} );
		expect( live() ).toBe( 'Kept your text.' );
		expect( document.querySelector( '.sc-head' ).textContent ).toContain(
			'Up to date'
		);
		expect(
			document
				.querySelector( '[data-sitechorus-part="blocks-3-p"]' )
				.hasAttribute( 'data-sitechorus-attention' )
		).toBe( false );
		expect(
			document.activeElement.getAttribute( 'data-sitechorus-part' )
		).toBe( 'blocks-3-p' );
	} );
} );

describe( 'after the Translate dialog started a run', () => {
	test( 'side by side reads every part again, new rows too', async () => {
		const updated = screen(
			ROWS.replace(
				'DE Tomatoes need water.',
				'DE Tomaten brauchen Wasser.'
			) + row( 'blocks-4-p', 'DE A new paragraph.' )
		).replace( 'Needs a decision', 'Up to date' );
		window.fetch = jest.fn( async () => ( { text: async () => updated } ) );

		document.dispatchEvent(
			new window.CustomEvent( 'sitechorus-translated' )
		);
		await settle();

		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( document.querySelector( '.sc-head' ).textContent ).toContain(
			'Up to date'
		);
		expect(
			document.querySelector( '[data-sitechorus-part="blocks-1-p"]' )
				.textContent
		).toContain( 'DE Tomaten brauchen Wasser.' );
		expect(
			document.querySelector( '[data-sitechorus-part="blocks-4-p"]' )
		).not.toBeNull();
		// Rows read again get what only the script adds.
		expect(
			document.querySelector(
				'[data-sitechorus-part="blocks-4-p"] [data-sitechorus-help]'
			).textContent
		).toBe( 'Ctrl+Enter saves, Escape cancels.' );
		expect(
			document.querySelector(
				'[data-sitechorus-part="blocks-4-p"] [data-sitechorus-cancel]'
			).hidden
		).toBe( false );
	} );

	test( 'side by side waits while a part is being edited', async () => {
		document
			.querySelector(
				'[data-sitechorus-part="title"] [data-sitechorus-text]'
			)
			.click();

		document.dispatchEvent(
			new window.CustomEvent( 'sitechorus-translated' )
		);
		await settle();

		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	test( 'What changed is read again as a whole', () => {
		// A page of its own, not the side by side the other tests start.
		const page = document.createElement( 'body' );
		page.innerHTML =
			'<div class="wrap sitechorus-admin"><p class="sc-intro" data-sitechorus-changes>German still shows the old text.</p><div class="sc-change">Before</div></div>';
		document.documentElement.replaceChild( page, document.body );
		const reload = jest.fn();
		start( page, reload );

		document.dispatchEvent(
			new window.CustomEvent( 'sitechorus-translated' )
		);

		expect( reload ).toHaveBeenCalledTimes( 1 );
		expect( window.fetch ).not.toHaveBeenCalled();
	} );
} );
