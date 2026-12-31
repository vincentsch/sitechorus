/**
 * Where the Translate dialog says a run went to the background: under a
 * SiteChorus screen's header, under the header of WordPress's own screens,
 * and among the block editor's notices.
 */
import {
	backgroundNotice,
	reloadsAfterRun,
	restoreAfterRun,
} from '../../assets/src/translate/index';

// The entry point starts itself on load; these tests call it directly.
window.sitechorusTranslateStarted = true;

const JOB = { id: '01JOB', progress: { done: 0, total: 3 } };

afterEach( () => {
	document.body.innerHTML = '';
	delete window.wp;
	delete window.sitechorusTranslateConfig;
} );

test( 'a SiteChorus screen shows it under its header', () => {
	window.sitechorusTranslateConfig = { urls: { job: '/job=' } };
	document.body.innerHTML =
		'<div class="wrap sitechorus-admin"><h1>Translations</h1><hr class="wp-header-end"></div>';

	backgroundNotice( JOB );

	const notice = document.querySelector( '.wp-header-end + .notice' );
	expect( notice.textContent ).toBe(
		'Translating 3 items. Follow it under Jobs.'
	);
	expect( notice.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
		'/job=01JOB'
	);
} );

test( 'a WordPress list shows it under its own header', () => {
	document.body.innerHTML =
		'<div class="wrap"><h1>Posts</h1><hr class="wp-header-end"><table></table></div>';

	backgroundNotice( JOB );

	expect(
		document.querySelector( '.wrap .wp-header-end + .notice' )
	).not.toBeNull();
} );

test( 'the block editor shows it as one of its own notices', () => {
	const createNotice = jest.fn();
	window.sitechorusTranslateConfig = { urls: { job: '/job=' } };
	window.wp = {
		data: {
			select: ( store ) => ( store === 'core/editor' ? {} : undefined ),
			dispatch: () => ( { createNotice } ),
		},
	};

	backgroundNotice( JOB );

	expect( createNotice ).toHaveBeenCalledWith(
		'info',
		'Translating 3 items.',
		{
			type: 'snackbar',
			actions: [ { label: 'Follow it under Jobs', url: '/job=01JOB' } ],
		}
	);
	expect( document.querySelector( '.notice' ) ).toBeNull();
} );

test( 'after a finished run the reloaded screen is where it was and reports the result', () => {
	document.body.innerHTML =
		'<div class="wrap sitechorus-admin"><h1>Overview</h1><hr class="wp-header-end"></div>';
	window.scrollTo = jest.fn();
	window.sessionStorage.setItem(
		'sitechorus-after-run',
		JSON.stringify( {
			url: window.location.href,
			scroll: 640,
			sentence: '12 posts into German with WordPress AI: 12 of 12 done.',
		} )
	);

	expect( reloadsAfterRun() ).toBe( true );
	expect( restoreAfterRun() ).toBe( true );

	const notice = document.querySelector( '.wp-header-end + .notice' );
	expect( notice.textContent ).toBe(
		'12 posts into German with WordPress AI: 12 of 12 done.'
	);
	expect( document.activeElement ).toBe( notice );
	expect( window.scrollTo ).toHaveBeenCalledWith( 0, 640 );
	expect(
		window.sessionStorage.getItem( 'sitechorus-after-run' )
	).toBeNull();

	// Another page, or the block editor, does not take it.
	expect( restoreAfterRun() ).toBe( false );
	window.wp = { data: { select: () => ( {} ) } };
	expect( reloadsAfterRun() ).toBe( false );
} );
