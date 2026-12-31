/**
 * Helpers the browser tests share: the lab sites tools/test-browser.sh
 * seeded, axe scoped to SiteChorus's own markup, the principle checks (one
 * primary button per state, no red in a calm state), keyboard navigation, the
 * browser's preferred languages, WP-CLI on the labs, the lab steps for
 * WordPress's own screens and screenshots.
 */
const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const path = require( 'path' );
const { expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;

const ROOT = path.join( __dirname, '..', '..' );
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const WIDTHS = [ 390, 768, 1440 ];
const SCREENSHOTS = process.env.SITECHORUS_BROWSER_SCREENSHOTS || '';

const sites = {};

/**
 * A lab site: its address, what its seed script printed, and `at( path )`
 * for an absolute address on it.
 *
 * @param {'block'|'classic'|'plain'|'polylang'} theme The lab's variant.
 * @return {{url: string, seed: Object, at: function(string): string}} The site.
 */
function site( theme ) {
	if ( ! sites[ theme ] ) {
		const name = theme.toUpperCase();
		const url = process.env[ `SITECHORUS_BROWSER_${ name }_URL` ];
		const seedFile = process.env[ `SITECHORUS_BROWSER_${ name }_SEED` ];
		if ( ! url || ! seedFile ) {
			throw new Error(
				'Run the browser tests with composer run test:browser (tools/test-browser.sh), which seeds the labs.'
			);
		}
		sites[ theme ] = {
			url,
			seed: JSON.parse( fs.readFileSync( seedFile, 'utf8' ) ),
			at: ( address ) => new URL( address, url ).href,
		};
	}
	return sites[ theme ];
}

/**
 * The decoded path of an address, for comparing links with the seed's paths.
 *
 * @param {string} href Address.
 * @return {string} Path.
 */
function pathOf( href ) {
	return decodeURI( new URL( href ).pathname );
}

/**
 * Runs axe on the elements matching the selector and expects no violation
 * of WCAG 2.2 AA.
 *
 * @param {import('@playwright/test').Page} page     Page.
 * @param {string}                          selector What to check.
 * @param {string[]}                        except   Selectors inside it to leave out.
 */
async function expectAccessible( page, selector, except = [] ) {
	await expect( page.locator( selector ).first() ).toBeAttached();
	const axe = new AxeBuilder( { page } ).include( selector ).withTags( WCAG );
	for ( const inside of except ) {
		axe.exclude( `${ selector } ${ inside }` );
	}
	const results = await axe.analyze();
	const violations = results.violations.map(
		( violation ) =>
			`${ violation.id }: ${ violation.help } (${ violation.nodes
				.map(
					( node ) =>
						`${ node.target.join( ' ' ) }: ${ (
							node.failureSummary || ''
						).replace( /\s+/g, ' ' ) }`
				)
				.join( ', ' ) })`
	);
	expect( violations, `axe on ${ selector }` ).toEqual( [] );
}

/**
 * Runs axe on a page shown with JavaScript off: axe needs scripts, so the
 * page's current HTML (with its open disclosures and notices) is served at
 * the same address to a second context that may run them, with the page's
 * own scripts blocked so the markup stays as it is.
 *
 * @param {import('@playwright/test').Page} page      Page, with JavaScript off.
 * @param {string[]}                        selectors What to check.
 */
async function expectAccessibleWithoutScripts( page, selectors ) {
	const html = await page.content();
	const address = page.url();
	const context = await page
		.context()
		.browser()
		.newContext( {
			// Playwright Test gives new contexts the project's options otherwise.
			javaScriptEnabled: true,
			storageState: await page.context().storageState(),
			viewport: page.viewportSize(),
		} );
	try {
		await context.route( '**/*', ( route ) => {
			const request = route.request();
			if ( request.isNavigationRequest() && request.url() === address ) {
				return route.fulfill( {
					status: 200,
					contentType: 'text/html; charset=utf-8',
					body: html,
				} );
			}
			return request.resourceType() === 'script'
				? route.abort()
				: route.continue();
		} );
		const copy = await context.newPage();
		await copy.goto( address );
		for ( const selector of selectors ) {
			await expectAccessible( copy, selector );
		}
	} finally {
		await context.close();
	}
}

/**
 * Presses Tab until the element has focus, as a keyboard user would.
 *
 * @param {import('@playwright/test').Page}    page    Page.
 * @param {import('@playwright/test').Locator} locator The element to reach.
 * @param {number}                             limit   Most Tab presses.
 */
async function tabTo( page, locator, limit = 80 ) {
	for ( let presses = 0; presses < limit; presses++ ) {
		await page.keyboard.press( 'Tab' );
		if (
			await locator.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			)
		) {
			return;
		}
	}
	throw new Error( `Tab did not reach ${ locator } in ${ limit } presses.` );
}

/**
 * Makes the browser prefer these languages (navigator.languages and
 * navigator.language) on every page the page object loads.
 *
 * @param {import('@playwright/test').Page} page      Page.
 * @param {string[]}                        languages Language tags, preferred first.
 */
async function preferLanguages( page, languages ) {
	await page.addInitScript( ( list ) => {
		Object.defineProperty( Navigator.prototype, 'languages', {
			configurable: true,
			get: () => Object.freeze( list.slice() ),
		} );
		Object.defineProperty( Navigator.prototype, 'language', {
			configurable: true,
			get: () => list[ 0 ],
		} );
	}, languages );
}

/**
 * Expects that the visit set no cookie.
 *
 * @param {import('@playwright/test').BrowserContext} context Browser context.
 */
async function expectNoCookies( context ) {
	expect(
		( await context.cookies() ).map( ( cookie ) => cookie.name ),
		'cookies set for an anonymous visitor'
	).toEqual( [] );
}

/**
 * WP-CLI on a lab.
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 * @param {string[]}                  args  WP-CLI arguments.
 * @return {string} Its output.
 */
function labWp( theme, args ) {
	const lab =
		process.env[ `SITECHORUS_BROWSER_${ theme.toUpperCase() }_LAB` ] ||
		`browser-${ theme }`;
	return execFileSync(
		'bash',
		[ path.join( ROOT, 'tools', 'lab.sh' ), 'wp', lab, '--', ...args ],
		{ cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	);
}

/**
 * WP-CLI on the classic lab.
 *
 * @param {string[]} args WP-CLI arguments.
 * @return {string} Its output.
 */
function classicWp( args ) {
	return labWp( 'classic', args );
}

/**
 * Puts the plain lab back to where a person starts: the plain blog in
 * German, SiteChorus installed but not activated. Takes a few seconds.
 */
function resetPlainLab() {
	const lab = process.env.SITECHORUS_BROWSER_PLAIN_LAB || 'browser-plain';
	const options = {
		cwd: ROOT,
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'inherit' ],
	};
	execFileSync(
		'bash',
		[ path.join( ROOT, 'tools', 'lab.sh' ), 'reset', lab ],
		options
	);
	labWp( 'plain', [
		'eval-file',
		path.join( ROOT, 'tools', 'lab', 'seed-browser-plain.php' ),
	] );
}

/**
 * Puts the Polylang lab back to its seeded state: the small bilingual
 * Polylang site with Polylang active and nothing imported yet. Takes a
 * few seconds.
 */
function resetPolylangLab() {
	const lab =
		process.env.SITECHORUS_BROWSER_POLYLANG_LAB || 'browser-polylang';
	execFileSync(
		'bash',
		[ path.join( ROOT, 'tools', 'lab.sh' ), 'reset', lab ],
		{ cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'inherit' ] }
	);
}

/**
 * Logs in to a lab's admin: fills the login form and sends it with Enter.
 *
 * WordPress moves the focus to the username 200 ms after its login page has
 * loaded. When that happens between the focus on the password's field and the
 * typing, the password ends up in the username's field and the form cannot be
 * sent. So both fields are read back, and filled again when one is wrong.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {'block'|'classic'|'plain'}       theme The lab's variant.
 * @param {'default'|'dark'|'translator'}   who   The default administrator, the one with the Midnight colour scheme, or the lab's translator (an editor who can translate; the bilingual labs only).
 */
async function logIn( page, theme, who = 'default' ) {
	const seed = site( theme ).seed;
	const account = seed.admins[ who ] || seed[ who ];
	if ( ! account ) {
		throw new Error( `The ${ theme } lab has no account "${ who }".` );
	}
	await page.goto( site( theme ).at( '/wp-login.php' ) );
	const login = page.locator( '#user_login' );
	const password = page.locator( '#user_pass' );
	await expect( async () => {
		await login.fill( account.login );
		await password.fill( account.password );
		await expect( login ).toHaveValue( account.login, { timeout: 1_000 } );
		await expect( password ).toHaveValue( account.password, {
			timeout: 1_000,
		} );
	} ).toPass( { timeout: 30_000 } );
	await Promise.all( [
		page.waitForURL( /\/wp-admin\//, { timeout: 60_000 } ),
		password.press( 'Enter' ),
	] );
}

/**
 * Runs axe on the SiteChorus parts of an admin screen (its wrap, or the
 * open dialog), and expects at most one visible primary button in that
 * state (`ux.md` 1, principle 1).
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string[]}                        except Selectors inside them axe leaves out.
 */
async function expectAccessibleAdmin( page, except = [] ) {
	const translate = '.components-modal__frame.sitechorus-translate';
	const dialog = 'dialog.sitechorus-dialog[open]';
	let scope = '.wrap.sitechorus-admin';
	if ( await page.locator( translate ).count() ) {
		scope = translate;
		// WordPress's modal fades in; axe measures colours once it is opaque.
		await page
			.locator( translate )
			.evaluate( ( frame ) =>
				Promise.all(
					frame
						.getAnimations()
						.map( ( animation ) => animation.finished )
				)
			);
	} else if ( await page.locator( dialog ).count() ) {
		scope = dialog;
	}
	await expectAccessible( page, scope, except );
	await expectOnePrimary(
		page,
		scope === '.wrap.sitechorus-admin' ? '.sitechorus-admin' : scope
	);
	await expectNoLayoutOverflow( page );
}

// The boxes of SiteChorus's screens the layout check compares: the
// screens' columns, the cards and panels of Admin\Ui, and the tables and
// filter bars. CARDS are the ones an element must stay inside.
const LAYOUT_CARDS = [
	'.sc-cols',
	'.sc-cols > *',
	'.sc-card',
	'.sc-stats',
	'.sc-callout',
	'.sc-empty',
	'.sc-footer',
].join( ', ' );
const LAYOUT_BOXES = [
	LAYOUT_CARDS,
	'.sc-table-wrap',
	'table.sc-table',
	'.sc-filters',
	'.sc-chips',
	'.sc-actions-bar',
	'.sc-tabs',
].join( ', ' );

/**
 * Expects SiteChorus's screen to fit its columns: no two of its cards,
 * panels, columns, tables or filter bars overlap by more than a pixel
 * (pairs where one sits inside the other are not compared), and no element
 * runs past the edges of the card, panel or column it sits in. Left out:
 * what sits inside a box that scrolls sideways on purpose (`overflow-x`
 * `auto` or `scroll`), visually hidden text (`.screen-reader-text`), what a
 * closed disclosure holds, and layers drawn over the page (dialogs,
 * popovers, fixed, sticky and absolutely positioned elements, such as the
 * Translate dialog and the Save bar on Strings). Does nothing on a page
 * without `.sitechorus-admin`.
 *
 * @param {import('@playwright/test').Page} page           Page.
 * @param {Object}                          [options]      Options.
 * @param {string}                          [options.name] What the page is about to become, such as a screenshot's file name, for the failure message.
 */
async function expectNoLayoutOverflow( page, { name = '' } = {} ) {
	const problems = await page.evaluate(
		( { cardSelector, boxSelector } ) => {
			const TOLERANCE = 1;
			const describe = ( element ) => {
				let selector = element.tagName.toLowerCase();
				if ( element.id ) {
					selector += `#${ element.id }`;
				}
				for ( const className of element.classList ) {
					selector += `.${ className }`;
				}
				const labelledBy = element.getAttribute( 'aria-labelledby' );
				const heading = element.querySelector(
					'h1, h2, h3, caption, legend'
				);
				const text = (
					element.getAttribute( 'aria-label' ) ||
					element
						.querySelector( ':scope > table[aria-label]' )
						?.getAttribute( 'aria-label' ) ||
					( labelledBy &&
						document.getElementById( labelledBy )?.textContent ) ||
					heading?.textContent ||
					element.textContent ||
					''
				)
					.replace( /\s+/g, ' ' )
					.trim()
					.slice( 0, 60 );
				return text ? `${ selector } "${ text }"` : selector;
			};
			// Layers over the page and boxes not laid out are not part of it.
			const layered = new Map();
			const isLayer = ( element ) => {
				if ( layered.has( element ) ) {
					return layered.get( element );
				}
				const style = window.getComputedStyle( element );
				let answer =
					element.tagName === 'DIALOG' ||
					element.hasAttribute( 'popover' ) ||
					[ 'dialog', 'alertdialog' ].includes(
						element.getAttribute( 'role' )
					) ||
					element.classList.contains( 'screen-reader-text' ) ||
					[ 'fixed', 'sticky', 'absolute' ].includes(
						style.position
					);
				if ( ! answer && element.parentElement ) {
					answer = isLayer( element.parentElement );
				}
				layered.set( element, answer );
				return answer;
			};
			const scrolling = new Map();
			const scrolls = ( element ) => {
				if ( ! scrolling.has( element ) ) {
					scrolling.set(
						element,
						[ 'auto', 'scroll' ].includes(
							window.getComputedStyle( element ).overflowX
						)
					);
				}
				return scrolling.get( element );
			};
			// Whether an ancestor below `top` scrolls sideways.
			const inScroller = ( element, top ) => {
				for (
					let parent = element.parentElement;
					parent && parent !== top;
					parent = parent.parentElement
				) {
					if ( scrolls( parent ) ) {
						return true;
					}
				}
				return false;
			};
			// Shown: rendered (not in a closed disclosure), visible, not transparent, with a size.
			const shown = ( element ) => {
				if (
					! element.checkVisibility( {
						opacityProperty: true,
						visibilityProperty: true,
					} )
				) {
					return false;
				}
				const box = element.getBoundingClientRect();
				return box.width > 0 && box.height > 0;
			};

			const roots = [
				...document.querySelectorAll( '.sitechorus-admin' ),
			].filter( ( root ) => ! isLayer( root ) && shown( root ) );
			const found = [];
			const boxes = new Set();
			for ( const root of roots ) {
				for ( const element of root.querySelectorAll( boxSelector ) ) {
					if (
						! isLayer( element ) &&
						shown( element ) &&
						! inScroller( element, root.parentElement )
					) {
						boxes.add( element );
					}
				}
			}

			// No two boxes overlap, unless one sits inside the other.
			const list = [ ...boxes ];
			const rects = new Map(
				list.map( ( element ) => [
					element,
					element.getBoundingClientRect(),
				] )
			);
			for ( let i = 0; i < list.length; i++ ) {
				for ( let j = i + 1; j < list.length; j++ ) {
					const a = list[ i ];
					const b = list[ j ];
					if ( a.contains( b ) || b.contains( a ) ) {
						continue;
					}
					const one = rects.get( a );
					const two = rects.get( b );
					const width =
						Math.min( one.right, two.right ) -
						Math.max( one.left, two.left );
					const height =
						Math.min( one.bottom, two.bottom ) -
						Math.max( one.top, two.top );
					if ( width > TOLERANCE && height > TOLERANCE ) {
						found.push(
							`${ describe( a ) } and ${ describe(
								b
							) } overlap by ${ Math.round(
								width
							) } × ${ Math.round( height ) } px`
						);
					}
				}
			}

			// Nothing runs past the edges of the card it sits in.
			for ( const card of list.filter( ( element ) =>
				element.matches( cardSelector )
			) ) {
				const edges = rects.get( card );
				for ( const element of card.querySelectorAll( '*' ) ) {
					// The innermost card checks what sits in it.
					if (
						element.parentElement.closest( cardSelector ) !==
							card ||
						isLayer( element ) ||
						inScroller( element, card ) ||
						! shown( element )
					) {
						continue;
					}
					const box = element.getBoundingClientRect();
					const past = Math.max(
						box.right - edges.right,
						edges.left - box.left
					);
					if ( past > TOLERANCE ) {
						found.push(
							`${ describe( element ) } runs ${ Math.round(
								past
							) } px past the edge of ${ describe( card ) }`
						);
					}
				}
			}
			return found;
		},
		{ cardSelector: LAYOUT_CARDS, boxSelector: LAYOUT_BOXES }
	);
	const where = `${ page.url() } at ${ page.viewportSize()?.width } px${
		name ? ` (${ name })` : ''
	}`;
	expect(
		problems,
		`the layout of ${ where }:\n${ problems.join( '\n' ) }`
	).toEqual( [] );
}

/**
 * Expects at most one visible primary button in a state: inside the open
 * dialog when there is one, otherwise in SiteChorus's markup (the screen's
 * wrap and its boxes on WordPress's screens). WordPress's own primary
 * buttons outside that markup, such as the block editor's "Save", do not
 * count.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          scope Where to count; by default the open dialog or SiteChorus's markup.
 */
async function expectOnePrimary( page, scope = '' ) {
	let where = scope;
	if ( ! where ) {
		where = '.sitechorus-admin';
		for ( const open of [
			'.components-modal__frame.sitechorus-translate',
			'dialog.sitechorus-dialog[open]',
		] ) {
			if ( await page.locator( open ).count() ) {
				where = open;
				break;
			}
		}
	}
	const primaries = page
		.locator(
			`${ where } :is(.button-primary, .components-button.is-primary)`
		)
		.filter( { visible: true } );
	const labels = ( await primaries.allInnerTexts() ).map( ( label ) =>
		label.trim()
	);
	expect(
		labels.length,
		`primary buttons in ${ where }: ${ labels.join( ', ' ) }`
	).toBeLessThanOrEqual( 1 );
}

/**
 * Expects a calm state: nothing red in SiteChorus's markup (`ux.md` 1,
 * principle 5: red is for a decision, a failed item and a broken
 * connection only), so no red chip or callout, no error notice and no
 * field error.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectCalm( page ) {
	const red = page
		.locator(
			':is(.sitechorus-admin, .sitechorus-notice, .sitechorus-editor-panel) :is(.sc-chip--bad, .sc-callout--bad, .notice-error, .sc-error), .sitechorus-notice.notice-error'
		)
		.filter( { visible: true } );
	const texts = ( await red.allInnerTexts() ).map( ( text ) => text.trim() );
	expect( texts, 'red in a calm state' ).toEqual( [] );
}

/**
 * Works through the lab's queued runs as Action Scheduler would, with
 * WP-CLI (the labs' PHP server runs one request at a time).
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 */
function runQueue( theme ) {
	// Every pending action of the lab: Action Scheduler's `--group` filter
	// refuses a group it has not cached yet on a freshly reset lab.
	// `--force` runs them also while the lab's own queue runner works a
	// batch (background work such as the link index), which would
	// otherwise refuse with "There are too many concurrent batches."
	for ( let round = 0; round < 3; round++ ) {
		labWp( theme, [ 'action-scheduler', 'run', '--quiet', '--force' ] );
	}
}

/**
 * Makes the lab's fake AI client give these answers next, one per call,
 * such as `[ 'http_error' ]` for a failed item (tools/lab/fake-ai-client.php).
 *
 * @param {'block'|'classic'|'plain'} theme   The lab's variant.
 * @param {string[]}                  answers Answers.
 */
function queueAiAnswers( theme, answers ) {
	labWp( theme, [
		'option',
		'update',
		'sitechorus_lab_fake_ai_queue',
		JSON.stringify( answers ),
		'--format=json',
	] );
}

/**
 * Keeps the lab's queued runs waiting in web requests, so only runQueue()
 * works them (tools/lab/fake-ai-client.php).
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 * @param {boolean}                   hold  Whether to hold them.
 */
function holdRuns( theme, hold ) {
	labWp(
		theme,
		hold
			? [ 'option', 'update', 'sitechorus_lab_hold_runs', '1' ]
			: [ 'option', 'delete', 'sitechorus_lab_hold_runs' ]
	);
}

/**
 * Takes the failed runs and the open decisions earlier tests left out of
 * Needs attention: the runs are dismissed and the translations marked as up
 * to date. The list shows at most eight rows, and the rows of paused runs
 * and of automatic updates and translations come after these.
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 */
function clearAttention( theme ) {
	labWp( theme, [
		'eval',
		`$actor = \\SiteChorus\\Security\\Actor::command_line();
		foreach ( ( new \\SiteChorus\\Jobs\\RunProblems() )->open( 100 ) as $problem ) {
			( new \\SiteChorus\\Jobs\\JobService() )->dismiss( $actor, $problem['job']->id, false );
		}
		foreach ( ( new \\SiteChorus\\Storage\\RecordsTable() )->with_conflicts( 100 ) as $record ) {
			( new \\SiteChorus\\Sync\\TranslationActions() )->mark_up_to_date( $actor, $record->source_id, $record->edition, false );
		}`,
	] );
}

/**
 * Puts the order of Needs attention (`ux.md` 5.1) on the block lab, with
 * tools/lab/parts-scenario.php: automatic updates of WordPress AI that
 * stopped (the person they ran for, Kim Berger, may no longer start runs),
 * `decisions` posts that need a decision in German, an outdated post in
 * German, and a translation not checked yet in German and one in Arabic.
 * Returns a function that takes the posts, the problem, the setting and
 * the person, when this made them, back.
 *
 * @param {number} decisions Posts that need a decision.
 * @return {Function} Takes it back.
 */
function attentionScenario( decisions = 1 ) {
	const scenario = path.join( ROOT, 'tools', 'lab', 'parts-scenario.php' );
	const step = ( ...args ) =>
		labWp( 'block', [
			'eval-file',
			scenario,
			...args.map( String ),
		] ).trim();
	const made = [];
	const translated = ( edition ) => {
		const pair = JSON.parse( step( 'translated', edition ) );
		made.push( pair.post, pair.translation );
		return pair.post;
	};

	for ( let count = 0; count < decisions; count++ ) {
		const post = translated( 'de' );
		step(
			'hand',
			post,
			'de',
			'Wurzelbereich',
			'Gießen Sie nur an die Wurzeln, nie über die Blätter.'
		);
		step( 'change', post, '1' );
		step( 'change', post, '2' );
	}
	step( 'change', translated( 'de' ), '1' );
	step( 'unchecked', translated( 'de' ), 'de' );
	step( 'unchecked', translated( 'ar' ), 'ar' );

	// The original that changes while automatic updates run for someone who may no longer translate.
	const changed = translated( 'de' );
	// The person's ID when this makes them, 0 when they were there already.
	const person =
		Number.parseInt(
			labWp( 'block', [
				'eval',
				`$user = get_user_by( "login", "auto-update-gone" );
				$made = false === $user;
				if ( $made ) {
					$user = get_user_by( "id", wp_create_user( "auto-update-gone", wp_generate_password(), "auto-update-gone@example.invalid" ) );
				}
				wp_update_user( array( "ID" => $user->ID, "display_name" => "Kim Berger" ) );
				$store = new \\SiteChorus\\Settings\\SettingsStore();
				$store->save( $store->get()->with_auto_update( "wordpress-ai", array( "on" => true, "by" => (int) $user->ID, "since" => gmdate( "Y-m-d\\TH:i:s\\Z" ) ) ) );
				echo $made ? (int) $user->ID : 0;`,
			] ).trim(),
			10
		) || 0;
	step( 'change', changed, '1' );
	labWp( 'block', [
		'eval',
		'( new \\SiteChorus\\Jobs\\AutoUpdates() )->run( "wordpress-ai", "de" );',
	] );

	return () => {
		labWp( 'block', [
			'eval',
			`foreach ( array( ${ made.join( ', ' ) } ) as $id ) { wp_delete_post( $id, true ); }
			delete_option( "sitechorus_auto_updates" );
			delete_option( "sitechorus_auto_update_problems" );
			( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "wordpress-ai", array( "auto_update" => false ), false );
			as_unschedule_all_actions( "sitechorus_auto_update" );
			if ( ${ person } > 0 ) {
				require_once ABSPATH . "wp-admin/includes/user.php";
				wp_delete_user( ${ person } );
			}`,
		] );
	};
}

/**
 * Presses Shift+Tab until the element has focus.
 *
 * @param {import('@playwright/test').Page}    page    Page.
 * @param {import('@playwright/test').Locator} locator The element to reach.
 * @param {number}                             limit   Most presses.
 */
async function shiftTabTo( page, locator, limit = 80 ) {
	for ( let presses = 0; presses < limit; presses++ ) {
		await page.keyboard.press( 'Shift+Tab' );
		if (
			await locator.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			)
		) {
			return;
		}
	}
	throw new Error(
		`Shift+Tab did not reach ${ locator } in ${ limit } presses.`
	);
}

/**
 * Sets the layout of the classic lab's switcher menu items (the primary menu
 * and its German version) and returns their options before the change.
 *
 * @param {string} layout `list`, `dropdown` or `links`.
 * @return {Object<string, Object>} Options by menu item ID, for restoreMenuItems().
 */
function setMenuLayout( layout ) {
	const ids = site( 'classic' ).seed.menu_items;
	if ( ! ids.length ) {
		throw new Error( 'The classic lab has no switcher menu item.' );
	}
	const php = `
		$before = array();
		foreach ( array( ${ ids.map( Number ).join( ', ' ) } ) as $id ) {
			$options       = get_post_meta( $id, '_sitechorus_switcher', true );
			$options       = is_array( $options ) ? $options : array();
			$before[ $id ] = $options;
			update_post_meta( $id, '_sitechorus_switcher', array( 'layout' => '${ layout.replace(
				/[^a-z]/g,
				''
			) }' ) + $options );
		}
		echo wp_json_encode( $before );`;
	return JSON.parse( classicWp( [ 'eval', php ] ) );
}

/**
 * Puts the menu items' options back as setMenuLayout() found them.
 *
 * @param {Object<string, Object>} before What setMenuLayout() returned.
 */
function restoreMenuItems( before ) {
	const php = `
		foreach ( json_decode( base64_decode( '${ Buffer.from(
			JSON.stringify( before )
		).toString( 'base64' ) }' ), true ) as $id => $options ) {
			update_post_meta( (int) $id, '_sitechorus_switcher', $options );
		}`;
	classicWp( [ 'eval', php ] );
}

/**
 * A step of tools/lab/editor-scenario.php on a lab: posts in a language,
 * the classic editor for a post, the seed's objects for screenshots.
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 * @param {...string}                 args  Step and its arguments.
 * @return {string} What it printed.
 */
function editorScenario( theme, ...args ) {
	return labWp( theme, [
		'eval-file',
		path.join( ROOT, 'tools', 'lab', 'editor-scenario.php' ),
		...args.map( String ),
	] ).trim();
}

/**
 * Turns off the block editor's welcome guide for the lab's administrators,
 * as someone who dismissed it once would have it, and opens its settings
 * sidebar again (WordPress 7 remembers it closed after a phone-width visit).
 *
 * @param {'block'|'classic'|'plain'} theme The lab's variant.
 */
function quietBlockEditor( theme ) {
	labWp( theme, [
		'eval',
		`global $wpdb;
		foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) as $id ) {
			$key   = $wpdb->get_blog_prefix() . 'persisted_preferences';
			$prefs = get_user_meta( (int) $id, $key, true );
			$prefs = is_array( $prefs ) ? $prefs : array();
			foreach ( array( 'core/edit-post', 'core' ) as $scope ) {
				$prefs[ $scope ] = array( 'welcomeGuide' => false ) + ( is_array( $prefs[ $scope ] ?? null ) ? $prefs[ $scope ] : array() );
			}
			// The settings sidebar open again: the editor closes it at phone widths and remembers that.
			unset( $prefs['core']['isComplementaryAreaVisible'] );
			$prefs['_modified'] = gmdate( 'c' );
			update_user_meta( (int) $id, $key, $prefs );
		}`,
	] );
}

/**
 * Whether screenshots are wanted (SITECHORUS_BROWSER_SCREENSHOTS).
 *
 * @return {boolean} Whether to take them.
 */
function screenshotsWanted() {
	return SCREENSHOTS !== '';
}

/**
 * Saves a screenshot of the viewport as <name>.png in the screenshot
 * directory, with animations finished, after checking the layout of
 * SiteChorus's screen (expectNoLayoutOverflow(); nothing on visitor pages).
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name File name without extension.
 */
async function screenshot( page, name ) {
	await expectNoLayoutOverflow( page, { name: `${ name }.png` } );
	await page.screenshot( {
		path: path.join( SCREENSHOTS, `${ name }.png` ),
		animations: 'disabled',
	} );
}

/**
 * A new image on a lab, with an alt text and a title of its own in the
 * main language, and unless `alone` a published post that shows it as its
 * featured image (its list of images counted, as a save counts it), for
 * the image texts in runs, coverage and the Media Library.
 *
 * @param {'block'|'classic'} theme The lab's variant.
 * @param {string}            title Image title, such as "Herb spiral".
 * @param {boolean}           alone Whether no post shows it.
 * @return {{image: number, post: number}} IDs; `post` is 0 when alone.
 */
function imagePost( theme, title, alone = false ) {
	const slug = title.toLowerCase().replace( /[^a-z]+/g, '-' );
	const code = [
		`$image = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => ${ JSON.stringify(
			title
		) }, 'post_status' => 'inherit' ), ${ JSON.stringify(
			`${ slug }.png`
		) } );`,
		`update_post_meta( $image, '_wp_attachment_image_alt', ${ JSON.stringify(
			`A photo of the ${ title.toLowerCase() }`
		) } );`,
		'$post = 0;',
		alone
			? ''
			: `$post = wp_insert_post( array( 'post_title' => ${ JSON.stringify(
					`About the ${ title.toLowerCase() }`
				) }, 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>Notes from the garden.</p><!-- /wp:paragraph -->' ) ); set_post_thumbnail( $post, $image ); ( new SiteChorus\\Sync\\WordCounts() )->count( get_post( $post ) );`,
		'echo wp_json_encode( array( "image" => $image, "post" => $post ) );',
	].join( ' ' );
	const lines = labWp( theme, [ 'eval', code ] ).trim().split( '\n' );
	return JSON.parse( lines[ lines.length - 1 ] );
}

/**
 * The image items a run of some posts into a language brings along, by
 * the run's own rule (`SiteChorus\Jobs\SelectionResolver::images_of()`):
 * the images their pages show that miss a text there, each once. Runs of
 * posts take them along with a source that translates image texts, so a
 * spec that counts a run's items adds them.
 *
 * @param {'block'|'classic'} theme   The lab's variant.
 * @param {number[]}          ids     Post IDs.
 * @param {string}            edition Language ID.
 * @return {{total: number, each: Object<string, number>}} Images of all the posts together, and of each post alone.
 */
function imageItems( theme, ids, edition ) {
	const list = ids.map( ( id ) => Number( id ) ).join( ', ' );
	const code = [
		'$resolver = new SiteChorus\\Jobs\\SelectionResolver();',
		`$pair = static fn ( int $id ): array => array( 'kind' => 'post', 'id' => $id, 'edition' => ${ JSON.stringify(
			edition
		) }, 'depth' => 0 );`,
		`$ids = array( ${ list } );`,
		'$each = array();',
		'foreach ( $ids as $id ) { $each[ $id ] = count( $resolver->images_of( array( $pair( $id ) ) ) ); }',
		'echo wp_json_encode( array( "total" => count( $resolver->images_of( array_map( $pair, $ids ) ) ), "each" => (object) $each ) );',
	].join( ' ' );
	const lines = labWp( theme, [ 'eval', code ] ).trim().split( '\n' );
	return JSON.parse( lines[ lines.length - 1 ] );
}

/**
 * The post ID of a Translations row's checkbox (`post:41`).
 *
 * @param {import('@playwright/test').Locator} box The row's checkbox.
 * @return {Promise<number>} Post ID.
 */
async function rowPost( box ) {
	return Number( ( await box.inputValue() ).split( ':' )[ 1 ] );
}

/**
 * The texts an image has in the languages besides the main one, as
 * stored: `{ "de": { "alt": "…", "title": "…" } }`.
 *
 * @param {'block'|'classic'} theme The lab's variant.
 * @param {number}            id    Attachment ID.
 * @return {Object} Texts by language and field.
 */
function mediaTexts( theme, id ) {
	const lines = labWp( theme, [
		'eval',
		`echo wp_json_encode( (object) SiteChorus\\Media\\MediaTextsService::stored( ${ Number(
			id
		) } )->to_meta() );`,
	] )
		.trim()
		.split( '\n' );
	return JSON.parse( lines[ lines.length - 1 ] );
}

/**
 * Whether a page may load a file from a host: a lab's own, or WordPress's
 * own for the admin bar's avatar (Gravatar, on by default) and its emoji
 * (`s.w.org`). Nothing SiteChorus adds loads from anywhere else.
 *
 * @param {string} host Host name.
 * @return {boolean} Whether it may.
 */
function allowedHost( host ) {
	const labs = Object.keys( process.env )
		.filter( ( name ) => /^SITECHORUS_BROWSER_[A-Z]+_URL$/.test( name ) )
		.map( ( name ) => new URL( process.env[ name ] ).hostname );

	return (
		labs.includes( host ) ||
		host === 's.w.org' ||
		host === 'gravatar.com' ||
		host.endsWith( '.gravatar.com' )
	);
}

/**
 * Note every request of a browser context that goes to another host.
 *
 * @param {import('@playwright/test').BrowserContext} context Context.
 * @param {Set<string>}                               found   Addresses found so far.
 */
function watchContext( context, found ) {
	context.on( 'request', ( request ) => {
		const address = request.url();

		if (
			/^https?:/i.test( address ) &&
			! allowedHost( new URL( address ).hostname )
		) {
			found.add( address );
		}
	} );
}

/**
 * Fail each test of a spec when a page it opened loaded a script, style,
 * font, image or anything else from a host other than the lab's and
 * WordPress's own (`allowedHost()`), in the test's own context and in every
 * context it opens with `browser.newContext()` or `browser.newPage()`.
 *
 * @param {import('@playwright/test').TestType} test The spec's `test`.
 */
function expectOnlyOwnHosts( test ) {
	let found = new Set();

	test.beforeEach( async ( { context, browser } ) => {
		found = new Set();
		watchContext( context, found );

		const open = Object.getPrototypeOf( browser ).newContext;
		browser.newContext = async function ( ...args ) {
			const created = await open.apply( this, args );
			watchContext( created, found );
			return created;
		};
	} );

	test.afterEach( async ( { browser } ) => {
		delete browser.newContext;
		expect(
			[ ...found ],
			'Every file comes from the site or from WordPress.'
		).toEqual( [] );
	} );
}

module.exports = {
	WIDTHS,
	attentionScenario,
	classicWp,
	clearAttention,
	editorScenario,
	expectAccessible,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectCalm,
	expectNoLayoutOverflow,
	expectOnePrimary,
	expectOnlyOwnHosts,
	labWp,
	logIn,
	resetPlainLab,
	resetPolylangLab,
	expectNoCookies,
	holdRuns,
	imageItems,
	imagePost,
	mediaTexts,
	pathOf,
	preferLanguages,
	queueAiAnswers,
	quietBlockEditor,
	restoreMenuItems,
	rowPost,
	runQueue,
	screenshot,
	screenshotsWanted,
	setMenuLayout,
	shiftTabTo,
	site,
	tabTo,
};
