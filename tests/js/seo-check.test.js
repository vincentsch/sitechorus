/**
 * The Search engines screen: while a check runs, its progress is asked for
 * every three seconds, the result takes the place of the screen's part once
 * it is there, the sentence is announced once, and focus is not lost.
 */
import {
	CHECK_POLL_MS,
	followSeoCheck,
	isWorking,
	replacePart,
} from '../../assets/src/admin/seo-check';

const screen = ( status, content ) =>
	`<div class="wrap sitechorus-admin"><h1>Search engines</h1><div class="sc-stack" data-sitechorus-seo-check="${ status }">${ content }</div></div>`;
const callout =
	'<p><span class="sc-spin"></span> <span data-sitechorus-progress>Checking your pages…</span></p>';
const result =
	'<section><p>Checked today at 09:12.</p><form><button type="submit">Check again</button></form></section>' +
	'<ul><li><a href="https://example.org/wp-admin/post.php?post=12&action=edit">Contact</a>' +
	'<details id="sitechorus-seo-canonical_conflict-en"><summary>Show the 2 pages</summary><a href="https://example.org/wp-admin/post.php?post=13&action=edit">Beds</a></details></li></ul>';

describe( 'the Search engines screen', () => {
	let answers;
	let html;
	let announce;
	let enhance;

	const tick = ( looks = 1 ) =>
		jest.advanceTimersByTimeAsync( CHECK_POLL_MS * looks );

	beforeEach( () => {
		jest.useFakeTimers();
		answers = [];
		html = screen( 'done', result );
		announce = jest.fn();
		enhance = jest.fn();
		window.wp = {
			apiFetch: jest.fn( async () => {
				const answer = answers.shift();
				if ( answer instanceof Error ) {
					throw answer;
				}
				return answer;
			} ),
		};
		window.fetch = jest.fn( async () => ( { text: async () => html } ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.wp;
		delete window.fetch;
		document.body.innerHTML = '';
	} );

	test( 'a check that is queued or running is at work', () => {
		expect( isWorking( 'queued' ) ).toBe( true );
		expect( isWorking( 'running' ) ).toBe( true );
		expect( isWorking( 'done' ) ).toBe( false );
		expect( isWorking( 'never' ) ).toBe( false );
		expect( isWorking( null ) ).toBe( false );
	} );

	test( 'the progress changes in its sentence, then the result takes the place of the screen part', async () => {
		document.body.innerHTML = screen( 'queued', callout );
		answers = [
			{
				status: 'running',
				sentence: 'Checking your pages… 120 of 930.',
			},
			{
				status: 'done',
				sentence: 'Checked today at 09:12: 1 problem.',
			},
		];
		followSeoCheck( document, announce, enhance );
		expect( window.wp.apiFetch ).not.toHaveBeenCalled();

		await tick();
		expect( window.wp.apiFetch ).toHaveBeenCalledWith( {
			path: '/sitechorus/v1/seo/check',
		} );
		expect(
			document.querySelector( '[data-sitechorus-progress]' ).textContent
		).toBe( 'Checking your pages… 120 of 930.' );
		expect( window.fetch ).not.toHaveBeenCalled();
		// Progress is not read out again and again.
		expect( announce ).not.toHaveBeenCalled();

		await tick();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( document.body.textContent ).toContain(
			'Checked today at 09:12.'
		);
		expect( document.querySelector( 'h1' ) ).not.toBeNull();
		expect( enhance ).toHaveBeenCalledWith(
			document.querySelector( '[data-sitechorus-seo-check="done"]' )
		);
		expect( announce ).toHaveBeenCalledTimes( 1 );
		expect( announce ).toHaveBeenCalledWith(
			'Checked today at 09:12: 1 problem.'
		);

		await tick( 5 );
		expect( window.wp.apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'a screen without a running check asks nothing', async () => {
		document.body.innerHTML = screen( 'done', result );
		followSeoCheck( document, announce, enhance );
		document.body.innerHTML = screen( 'never', '<p></p>' );
		followSeoCheck( document, announce, enhance );
		document.body.innerHTML = '<h1>Overview</h1>';
		followSeoCheck( document, announce, enhance );
		await tick( 3 );
		expect( window.wp.apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'an answer that does not come is asked for again', async () => {
		document.body.innerHTML = screen( 'running', callout );
		answers = [
			new Error( 'offline' ),
			{ status: 'done', sentence: 'No problems found.' },
		];
		followSeoCheck( document, announce, enhance );
		await tick();
		expect(
			document.querySelector( '[data-sitechorus-progress]' )
		).not.toBeNull();
		await tick();
		expect(
			document.querySelector( '[data-sitechorus-seo-check="done"]' )
		).not.toBeNull();
	} );

	test( 'a check that another person started meanwhile is followed too', async () => {
		document.body.innerHTML = screen( 'running', callout );
		html = screen( 'queued', callout );
		answers = [
			{ status: 'done', sentence: 'Checked today at 09:12: 1 problem.' },
			{ status: 'done', sentence: 'No problems found.' },
		];
		followSeoCheck( document, announce, enhance );
		await tick();
		expect(
			document.querySelector( '[data-sitechorus-seo-check="queued"]' )
		).not.toBeNull();

		html = screen( 'done', result );
		await tick();
		expect(
			document.querySelector( '[data-sitechorus-seo-check="done"]' )
		).not.toBeNull();
	} );

	test( 'focus stays on the same link, disclosure or button, and is not taken from elsewhere', () => {
		document.body.innerHTML = `<button id="menu">Menu</button>${ screen(
			'running',
			result
		) }`;
		const part = () =>
			document.querySelector( '[data-sitechorus-seo-check]' );
		const fresh = () =>
			new window.DOMParser()
				.parseFromString( screen( 'done', result ), 'text/html' )
				.querySelector( '[data-sitechorus-seo-check]' );
		const active = () => document.activeElement;

		part().querySelector( 'li > a' ).focus();
		replacePart( part(), fresh() );
		expect( active().textContent ).toBe( 'Contact' );
		expect( part().contains( active() ) ).toBe( true );

		part().querySelector( 'summary' ).focus();
		replacePart( part(), fresh() );
		expect( active().textContent ).toBe( 'Show the 2 pages' );

		// The link is gone with its finding: the check's button is next.
		const gone = document.createElement( 'a' );
		gone.href = 'https://example.org/wp-admin/post.php?post=99&action=edit';
		part().appendChild( gone );
		gone.focus();
		replacePart( part(), fresh() );
		expect( active().textContent ).toBe( 'Check again' );

		document.getElementById( 'menu' ).focus();
		replacePart( part(), fresh() );
		expect( active().id ).toBe( 'menu' );
	} );

	test( 'what is open stays open, and a link that several findings share keeps its group', () => {
		const live =
			'<a class="button" href="https://example.org/wp-admin/admin.php?page=sitechorus-languages&view=launch&edition=fr">Go live</a>';
		const page =
			'<a href="https://example.org/wp-admin/post.php?post=12&action=edit">Seeds</a>';
		const findings =
			`<ul aria-labelledby="sitechorus-seo-warning-title"><li>${ live }<details id="sitechorus-seo-links_other_language-de"><summary>Show the page</summary>${ page }</details></li>` +
			`<li><details id="sitechorus-seo-titles_shared-de"><summary>Show the pages</summary>${ page }</details></li></ul>` +
			`<ul aria-labelledby="sitechorus-seo-notice-title"><li>${ live }</li></ul>`;
		document.body.innerHTML = screen( 'running', findings );
		const part = () =>
			document.querySelector( '[data-sitechorus-seo-check]' );
		const box = ( code ) =>
			part().querySelector( `#sitechorus-seo-${ code }-de` );
		const replace = () =>
			replacePart(
				part(),
				new window.DOMParser()
					.parseFromString( screen( 'done', findings ), 'text/html' )
					.querySelector( '[data-sitechorus-seo-check]' )
			);

		part()
			.querySelector(
				'[aria-labelledby="sitechorus-seo-notice-title"] a'
			)
			.focus();
		replace();
		expect(
			document.activeElement
				.closest( 'ul' )
				.getAttribute( 'aria-labelledby' )
		).toBe( 'sitechorus-seo-notice-title' );
		expect( box( 'titles_shared' ).open ).toBe( false );

		box( 'titles_shared' ).open = true;
		box( 'titles_shared' ).querySelector( 'a' ).focus();
		replace();
		expect( box( 'titles_shared' ).open ).toBe( true );
		expect( box( 'links_other_language' ).open ).toBe( false );
		expect(
			box( 'titles_shared' ).contains( document.activeElement )
		).toBe( true );
	} );
} );
