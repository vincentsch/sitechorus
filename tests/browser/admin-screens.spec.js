/**
 * The manifest of admin screenshots for review rounds (`composer run
 * ux:screens`): one entry per SiteChorus screen and `view=` state, each
 * shot at 390, 768 and 1440 px as the default administrator and as the one
 * with the Midnight colour scheme. The shots run only when
 * SITECHORUS_BROWSER_SCREENSHOTS names a directory. Screens added later add
 * their entries to SCREENS. One test runs every time: it opens the
 * Overview, Languages and German's page, Translations, Jobs, every
 * Settings tab and the Translate dialog, so that the check of the hosts
 * files come from (expectOnlyOwnHosts()) sees each of them.
 *
 * Each entry: `name` (file name start), `lab` (`plain` or `block`),
 * `path` (admin address, or a function that returns it once the setup ran)
 * and optional `prepare( page )` (open a dialog or a
 * disclosure after loading) and `accounts` (who to shoot it as instead of
 * both administrators, such as `[ 'translator' ]`). `setup` names the state the lab is put in
 * first: `first-run` (the plain lab, SiteChorus just activated),
 * `language-added` (the plain lab with English added),
 * `seo-check-no-problems` (that, reset first, with its links and images
 * read and an SEO check that has nothing to report), `activity-none`
 * (the plain lab with its activity cleared, for Activity with nothing in
 * it and no filter) or `bilingual` (the
 * block lab as seeded, French hidden), `ai-unavailable` (WordPress AI as
 * before WordPress 7.0; Translation sources then offers no "Running paid
 * runs"), `cap-reached` (WordPress AI's monthly cap at one
 * word), `seo-check-never`, `seo-check-findings`, `seo-check-running` and
 * `seo-check-failed` (Search engines before its first check, with problems
 * planted by tools/lab/seo-check-scenario.php while search engines are
 * discouraged, also on the Overview's card, halfway through a new check
 * with the earlier findings below, and a new check that stopped before it
 * was done; taken back afterwards), `runs` (runs start and
 * wait), `runs-done` (they are worked through), `runs-update` (a post translated into French, changed and
 * updated, so Jobs lists "Update of …" above the run that made it),
 * `runs-failed` (a run with a failed item; the Overview shows its row
 * in Needs attention with "Dismiss"), `translate-again` (two posts
 * translated into German, whose versions can be translated again),
 * `translate-again-offer` (those, and German's notes changed: the
 * Overview's row and German's "Translation notes" card offer to translate
 * it again, with "Not now"), `images` (a new post whose
 * featured image has texts only in English: the coverage card's line about
 * images and the Translate dialog with them), `images-run` (such a post
 * translated into German, its image coming along: the Job screen with an
 * image's line), `runs-settled` (a run with a failed part whose draft was
 * then marked as up to date: "It is up to date now."), `runs-failed-part`
 * (two new posts into French, one with a part whose link markers the fake
 * client drops, so the run is done with a failed item and a draft), `parts` (posts for
 * side by side and What changed in each state, from
 * tools/lab/parts-scenario.php; the waiting update shows its fourth block,
 * the translation after the update), `strings-never`, `strings-scanning`,
 * `strings-list` and `strings-packs` (Strings before its first scan,
 * halfway through one, after one with two German texts, shown to visitors
 * by default and with "All texts", and with a fake German language pack;
 * tools/lab/strings-scenario.php), `activity` (the
 * block lab's own entries from the setups before plus a week of a site's
 * changes by the administrator, the translator, WP-CLI and SiteChorus from
 * tools/lab/activity-scenario.php, shown in full, filtered by a chip and a
 * language, and filtered to nothing), `settings` (the block lab as it is:
 * every Settings tab, Connected tools with a new token, Connected tools
 * as the lab's translator, device approval asked, with a wrong code and
 * approved, and the consent screen of a tool that comes through the
 * browser, on the same approval card), `wpml` (the block lab with the fictional plugin written for
 * WPML active, so Settings → Content shows the rules of its
 * wpml-config.xml; removed again at the end), `address-front` (the block
 * lab under `/thema/%postname%/` with German's start of post addresses
 * translated to `artikel`, so Settings → Addresses shows that row; the
 * structure and the word are put back afterwards), `live` (the block lab with French
 * live and both setup answers given, so the checklist is done),
 * `scheduled-tasks-off` (the block lab with a lab-only mu-plugin that
 * defines `DISABLE_WP_CRON` and a core WP-Cron event two hours overdue, so
 * the Overview shows the `scheduled_tasks_off` row; removed again
 * afterwards), `three-hidden` (the block lab with two more hidden languages next to
 * French: the live Overview with three hidden-language cards),
 * `left-untranslated` (two posts left in English in French on purpose and
 * pages kept in English: the Left untranslated chip and Settings →
 * Content's "Keep in English"; taken back at the end) or
 * `many-languages` (the live block lab with five more). The Overview after
 * the import from Polylang is shot by tests/browser/admin-polylang.spec.js
 * (`polylang-overview-after-import-*`, with the import's card, confirm
 * dialog and result), part of `composer run ux:screens`. The automatic-update states (the
 * block editor row "Updates by itself in a few minutes", the run's
 * Activity lines, the WordPress AI and UnSpar cards with automatic updates
 * on, the Job screen and the attention rows) are shot by
 * tests/browser/auto-updates.spec.js (`auto-update-*`,
 * `unspar-auto-update-on-ended-*`). UnSpar's states are shot by
 * tests/browser/translate-unspar.spec.js (`unspar-dialog-*`, every state
 * of the Translate dialog with UnSpar, also at 1366×768 and 1440×900, and
 * `unspar-job-*`) and tests/browser/admin-unspar.spec.js (`unspar-*`: the
 * source card connected, not connected with automatic updates on, in the
 * trial gate and its other states, and `unspar-callback-*`, the purchase
 * return included). The block lab is
 * put back as seeded at the end.
 *
 * WORDPRESS_SCREENS, shot by their own test (`--grep "WordPress screens"`),
 * are SiteChorus in WordPress's own screens: the block editor's
 * Translations panel with a row in each state, its pre-publish check, the
 * classic editor's box, a term's Translations section, the Posts list's
 * Languages column, an image's Languages box, the Languages section of
 * Appearance → Menus (on the classic lab) and the front-end admin bar node
 * opened. Their entries may name `ready` (what shows the screen is there,
 * instead of SiteChorus's wrap), `fullPage: false` and `unlock()` (run
 * before each administrator opens the screen); their setup
 * `editor` makes the posts with tools/lab/parts-scenario.php and
 * tools/lab/editor-scenario.php and holds one update run so a row reads
 * Translating until the test ends.
 *
 * Before each shot, expectNoLayoutOverflow() checks that SiteChorus's
 * cards, columns and tables neither overlap nor run past their card; a
 * failure names the file it was about to write.
 */
const crypto = require( 'crypto' );
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	WIDTHS,
	attentionScenario,
	editorScenario,
	expectAccessible,
	expectAccessibleAdmin,
	expectCalm,
	expectNoLayoutOverflow,
	expectOnlyOwnHosts,
	holdRuns,
	imagePost,
	labWp,
	logIn,
	queueAiAnswers,
	quietBlockEditor,
	resetPlainLab,
	runQueue,
	screenshotsWanted,
	site,
} = require( './support' );
const { leftOutForAxe } = require( './market-site' );

// No page loads a file from a host other than the lab's and WordPress's own.
expectOnlyOwnHosts( test );

const SCREENSHOTS = process.env.SITECHORUS_BROWSER_SCREENSHOTS || '';
// SITECHORUS_SCREENS_ONLY=<regular expression> shoots only the entries whose
// name matches, to shoot a few screens again.
const ONLY = process.env.SITECHORUS_SCREENS_ONLY
	? new RegExp( process.env.SITECHORUS_SCREENS_ONLY )
	: null;
const LANGUAGES = '/wp-admin/admin.php?page=sitechorus-languages';
const OVERVIEW = '/wp-admin/admin.php?page=sitechorus';
const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';
const JOBS = '/wp-admin/admin.php?page=sitechorus-jobs';
const STRINGS = '/wp-admin/admin.php?page=sitechorus-strings&edition=de';
const ACTIVITY = '/wp-admin/admin.php?page=sitechorus-activity';
const SETTINGS = '/wp-admin/admin.php?page=sitechorus-settings';
const SEO_CHECK = `${ OVERVIEW }&view=seo-check`;
const SETTINGS_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'settings-scenario.php'
);
const SEO_CHECK_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'seo-check-scenario.php'
);
const ACTIVITY_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'activity-scenario.php'
);

// The `scheduled-tasks-off` setup's lab-only mu-plugin, removed again by undoSetup().
const CRON_OFF = path.join(
	process.env.SITECHORUS_LAB_DIR ||
		path.join( __dirname, '..', '..', '.lab' ),
	'sites',
	process.env.SITECHORUS_BROWSER_BLOCK_LAB || 'browser-block',
	'wordpress/wp-content/mu-plugins/sitechorus-lab-cron-off.php'
);

// The rows the `activity` setup wrote, removed again at the end.
const ACTIVITY_ROWS = [];
const STRINGS_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'strings-scenario.php'
);
const FRENCH_MISSING = `${ TRANSLATIONS }&edition=fr&status=missing&type=post%3Apost`;
const TRANSLATE_MODAL = '.components-modal__frame.sitechorus-translate';
// The rows of the Overview's Needs attention card (the coverage cards' lists share the class).
const ATTENTION_ROWS =
	'section[aria-labelledby="sitechorus-attention-title"] .sc-attention-list > li';
const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'parts-scenario.php'
);

const CONNECT = '/wp-admin/admin.php?page=sitechorus-connect';
// A tool that comes through the browser (OAuth with PKCE), as the MCP
// server would; the lab never follows the return address.
const CONSENT = `/wp-admin/admin.php?page=sitechorus-authorize&${ new URLSearchParams(
	{
		response_type: 'code',
		client_id: 'sitechorus-mcp',
		redirect_uri: 'http://127.0.0.1:9999/callback',
		scope: 'read write translate',
		state: 'review',
		code_challenge: crypto
			.createHash( 'sha256' )
			.update( 'v'.repeat( 50 ) )
			.digest( 'base64url' ),
		code_challenge_method: 'S256',
	}
) }`;

// Runs the progress shots of the Translate dialog started so far.
let progressRuns = 0;

// The posts of the `parts` setup by state, filled when it runs.
const PARTS = {};

// The posts and objects of the `editor` setup, filled when it runs.
const EDITOR = {};

/**
 * The address of side by side or What changed for a post of the `parts` setup.
 *
 * @param {string} screen  `compare` or `changes`.
 * @param {string} state   The post's state.
 * @param {string} edition Language.
 * @return {Function} The address, once the setup ran.
 */
function partsPath( screen, state, edition = 'de' ) {
	return () =>
		`/wp-admin/admin.php?page=sitechorus-${ screen }&kind=post&id=${ PARTS[ state ] }&edition=${ edition }`;
}

/**
 * Opens a dialog from a link and waits for it.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Link name.
 */
async function openDialog( page, name ) {
	await page.getByRole( 'link', { name } ).first().click();
	await expect(
		page.locator( 'dialog.sitechorus-dialog[open]' )
	).toBeVisible();
}

/**
 * Checks rows of the Translations list and applies a bulk action.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string}                          action `translate`, `mark` or `link`.
 * @param {number}                          rows   Rows to check.
 */
async function bulk( page, action, rows ) {
	const boxes = page.locator( 'input[name="rows[]"]' );
	for ( let index = 0; index < rows; index++ ) {
		await boxes.nth( index ).check();
	}
	await page.locator( '#sitechorus-bulk' ).selectOption( action );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();
}

/**
 * Opens the Translate dialog from the header and waits for its estimate.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function openTranslate( page ) {
	await page.locator( '.sc-head-action' ).click();
	await expect(
		page.locator( TRANSLATE_MODAL ).locator( '[data-sitechorus-estimate]' )
	).toBeVisible( { timeout: 20_000 } );
}

/**
 * Starts a device login as the command-line tool would and opens the
 * approval card for its code.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function openDeviceLogin( page ) {
	const answer = await page.request.post(
		site( 'block' ).at( '/wp-json/sitechorus/v1/oauth/device' ),
		{
			form: {
				client_id: 'sitechorus-cli',
				scope: 'read write translate manage',
				device_name: 'lena-laptop',
				client_version: '0.3.1',
			},
		}
	);
	const { user_code: code } = await answer.json();
	await page.goto( site( 'block' ).at( `${ CONNECT }&user_code=${ code }` ) );
	await expect( page.locator( '.sc-code' ) ).toHaveText( code );
}

/**
 * The last run of the block lab.
 *
 * @return {string} Run ID.
 */
// The posts of the `runs-failed-part` setup.
const FAILED_PART = { linked: '', plain: '' };

/**
 * Two new published posts on the block lab: one with a linked paragraph,
 * whose markers the fake client drops when asked, and one without.
 *
 * @return {string[]} Their IDs, the linked one first.
 */
function failedPartPosts() {
	const post = ( title, content ) =>
		labWp( 'block', [
			'post',
			'create',
			`--post_title=${ title }`,
			`--post_content=${ content }`,
			'--post_status=publish',
			'--porcelain',
		] ).trim();

	return [
		post(
			'Mulching the beds',
			'<!-- wp:paragraph --><p>Read the <a href="https://garden.example/mulch">mulch guide</a> first.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->'
		),
		post(
			'Sowing the beans',
			'<!-- wp:paragraph --><p>Sow the beans in May.</p><!-- /wp:paragraph -->'
		),
	];
}

function lastRun() {
	return labWp( 'block', [
		'eval',
		'echo ( new SiteChorus\\Storage\\JobsTable() )->page( null, 1 )[0]->id ?? "";',
	] ).trim();
}

let againMade = false;

/**
 * Two posts translated into German with the lab's fake AI, once: the
 * block lab's German posts are not checked yet, and only versions that are
 * up to date, outdated or drafts can be translated again.
 */
function againPosts() {
	if ( againMade ) {
		return;
	}
	const post = ( title, content ) =>
		labWp( 'block', [
			'post',
			'create',
			`--post_title=${ title }`,
			`--post_content=${ content }`,
			'--post_status=publish',
			'--porcelain',
		] ).trim();
	labWp( 'block', [
		'sitechorus',
		'translate',
		post(
			'Planting garlic',
			'<!-- wp:paragraph --><p>Plant the cloves in October.</p><!-- /wp:paragraph -->'
		),
		post(
			'Harvesting kale',
			'<!-- wp:paragraph --><p>Pick the lower leaves first.</p><!-- /wp:paragraph -->'
		),
		'--edition=de',
		'--source=wordpress-ai',
		'--yes',
		'--wait',
	] );
	againMade = true;
}

/**
 * Opens the Remove card of a language's page and shows it.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function openRemove( page ) {
	const remove = page.locator( '#sitechorus-language-remove' );
	// Loading the same address again can keep the card open, and an open card's attribute is "".
	if ( ( await remove.getAttribute( 'open' ) ) === null ) {
		await remove.locator( 'summary' ).click();
	}
	await expect( remove ).toHaveAttribute( 'open', '' );
	await remove.scrollIntoViewIfNeeded();
}

// What the `french-kept` setup keeps for French, and how it goes again:
// notes for translators and French alt texts on the block lab's first two images.
const FRENCH_KEPT = {
	on: "$a = SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ); $s = new SiteChorus\\Settings\\SettingsService(); $n = ( new SiteChorus\\Settings\\SettingsStore() )->get()->translation_notes; $n['fr'] = array( 'form_of_address' => 'formal', 'instructions' => 'Write for gardeners in France.' ); $s->update( $a, array( 'translation_notes' => $n ) ); foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 2, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) ) as $i ) { ( new SiteChorus\\Media\\MediaTextsService() )->update( $a, (int) $i, 'fr', array( 'alt' => 'Une image du jardin' ) ); }",
	off: "$a = SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ); $n = ( new SiteChorus\\Settings\\SettingsStore() )->get()->translation_notes; unset( $n['fr'] ); ( new SiteChorus\\Settings\\SettingsService() )->update( $a, array( 'translation_notes' => $n ) ); foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 2, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) ) as $i ) { ( new SiteChorus\\Media\\MediaTextsService() )->update( $a, (int) $i, 'fr', array( 'alt' => null ) ); }",
};

// Takes the `attention-order` and `attention-many` setups back (attentionScenario()).
const ATTENTION = { undo: null };

// The original of the `runs-trashed` setup's failed item, in the trash.
const TRASHED = { post: '' };

// German's rule for updates before the `flag-only` setup.
const UPDATE_RULE = { before: '' };

// The person of the `privacy` setup and their request to erase their personal data.
const PRIVACY = { email: 'robin-weber@example.invalid' };

// PHP that removes the `privacy` setup's person and their requests, from an earlier run too.
const PRIVACY_FORGET = `require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ( get_posts( array( 'post_type' => 'user_request', 'post_status' => array( 'request-pending', 'request-confirmed', 'request-failed', 'request-completed' ), 'posts_per_page' => -1, 'fields' => 'ids', 'title' => '${ PRIVACY.email }' ) ) as $id ) { wp_delete_post( $id, true ); } $gone = get_user_by( 'email', '${ PRIVACY.email }' ); if ( $gone ) { wp_delete_user( $gone->ID ); }`;

/**
 * Automatic updates on for sources, as the lab's admin turned them on.
 *
 * @param {string[]} sources Source IDs.
 * @param {string}   login   Who turned them on.
 */
function autoUpdatesOn( sources, login = 'admin' ) {
	labWp( 'block', [
		'eval',
		`$store = new SiteChorus\\Settings\\SettingsStore(); $settings = $store->get(); foreach ( array( ${ sources
			.map( ( id ) => `'${ id }'` )
			.join(
				', '
			) } ) as $id ) { $settings = $settings->with_auto_update( $id, array( 'on' => true, 'by' => (int) get_user_by( 'login', '${ login }' )->ID, 'since' => gmdate( 'Y-m-d\\TH:i:s\\Z' ) ) ); } $store->save( $settings );`,
	] );
}

/**
 * UnSpar connected to the lab's fake UnSpar with a new team key, so it can run.
 */
function connectUnSpar() {
	labWp( 'block', [
		'eval',
		'( new SiteChorus\\Sources\\UnSpar\\UnSparService() )->connect_with_key( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), sitechorus_lab_fake_unspar()->add_key(), false );',
	] );
}

/**
 * Automatic updates off for every source, with their problems and waiting runs.
 */
function autoUpdatesOff() {
	labWp( 'block', [
		'eval',
		'delete_option( "sitechorus_auto_updates" ); delete_option( "sitechorus_auto_update_problems" ); foreach ( array( "wordpress-ai", "unspar" ) as $id ) { ( new SiteChorus\\Sources\\SourceService() )->update( SiteChorus\\Security\\Actor::system(), $id, array( "auto_update" => false ), false ); } as_unschedule_all_actions( "sitechorus_auto_update" );',
	] );
}

const SCREENS = [
	{
		setup: 'first-run',
		lab: 'plain',
		name: 'overview-first-run',
		calm: true,
		path: OVERVIEW,
	},
	{
		setup: 'first-run',
		lab: 'plain',
		name: 'languages-one-language',
		calm: true,
		path: LANGUAGES,
	},
	{
		setup: 'first-run',
		lab: 'plain',
		name: 'languages-add-dialog',
		calm: true,
		path: LANGUAGES,
		prepare: async ( page ) => {
			await openDialog( page, 'Add a language' );
			const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
			await dialog.getByLabel( 'Search languages' ).fill( 'eng' );
			await dialog
				.locator( 'input[name="language"][value="en"]' )
				.check();
		},
	},
	{
		setup: 'first-run',
		lab: 'plain',
		name: 'languages-add-page',
		calm: true,
		path: `${ LANGUAGES }&view=add&q=eng`,
	},
	{
		setup: 'language-added',
		lab: 'plain',
		name: 'overview-checklist',
		calm: true,
		path: OVERVIEW,
	},
	{
		setup: 'seo-check-no-problems',
		lab: 'plain',
		name: 'seo-check-no-problems',
		calm: true,
		path: SEO_CHECK,
		prepare: async ( page ) => {
			await expect(
				page.getByText( /^No problems found\. Checked today at / )
			).toBeVisible();
		},
		fullPage: true,
	},
	{
		setup: 'activity-none',
		lab: 'plain',
		name: 'activity-empty-unfiltered',
		calm: true,
		path: ACTIVITY,
		prepare: async ( page ) => {
			await expect( page.locator( '.sc-empty' ) ).toBeVisible();
		},
		fullPage: true,
	},
	{
		// German is live, so this is the live Overview with French as its one hidden language.
		setup: 'bilingual',
		lab: 'block',
		name: 'overview-live-one-hidden',
		path: OVERVIEW,
	},
	{
		// WordPress's scheduled tasks off and overdue: the first Needs attention row.
		setup: 'scheduled-tasks-off',
		lab: 'block',
		name: 'overview-scheduled-tasks-off',
		path: OVERVIEW,
		prepare: async ( page ) => {
			await expect(
				page.locator( '.sc-attention-list li' ).first()
			).toContainText( "WordPress's scheduled tasks are off" );
		},
		fullPage: true,
	},
	{
		setup: 'seo-check-never',
		lab: 'block',
		name: 'seo-check-never',
		path: SEO_CHECK,
	},
	{
		// A finding's pages opened: the linking page of "links to French pages, but French is hidden".
		setup: 'seo-check-findings',
		lab: 'block',
		name: 'seo-check-findings',
		path: SEO_CHECK,
		prepare: async ( page ) => {
			const pages = page.locator(
				'#sitechorus-seo-hidden_language_linked-fr'
			);
			if ( ( await pages.getAttribute( 'open' ) ) === null ) {
				await pages.locator( 'summary' ).click();
			}
			await expect( pages.getByRole( 'link' ).first() ).toBeVisible();
		},
		fullPage: true,
	},
	{
		setup: 'seo-check-findings',
		lab: 'block',
		name: 'overview-seo-check',
		path: OVERVIEW,
		prepare: async ( page ) => {
			await expect(
				page.getByRole( 'region', { name: 'Search engines' } )
			).toContainText( /^Search engines\s*Checked today at / );
		},
		fullPage: true,
	},
	{
		// The last check found two German pages with one title: the coverage card says so.
		setup: 'seo-check-findings',
		lab: 'block',
		name: 'overview-coverage-titles',
		path: OVERVIEW,
		prepare: async ( page ) => {
			const titles = page.locator( '.sc-coverage-titles > li', {
				hasText: 'in German',
			} );
			await expect(
				titles.getByRole( 'link', {
					name: 'Show them the titles in German',
				} )
			).toBeVisible();
			await titles.scrollIntoViewIfNeeded();
		},
	},
	{
		setup: 'seo-check-running',
		lab: 'block',
		name: 'seo-check-running',
		path: SEO_CHECK,
		prepare: async ( page ) => {
			await expect(
				page.getByText( /^Checking your pages… \d+ of \d+\.$/ )
			).toBeVisible();
		},
		fullPage: true,
	},
	{
		// A check that stopped: what to do, "Check again", and the earlier result below.
		setup: 'seo-check-failed',
		lab: 'block',
		name: 'seo-check-failed',
		path: SEO_CHECK,
		prepare: async ( page ) => {
			await expect(
				page.getByText( /^The last check stopped before it was done\./ )
			).toBeVisible();
		},
		fullPage: true,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-list',
		calm: true,
		path: LANGUAGES,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-edit',
		calm: true,
		path: `${ LANGUAGES }&view=edit&edition=de`,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-go-live',
		path: LANGUAGES,
		prepare: async ( page ) => {
			await openDialog( page, 'Go live with French' );
			// French has categories and tags without a version, and its pages
			// are missing too, so "Change" stays after the pages and posts.
			const facts = page.locator(
				'dialog.sitechorus-dialog[open] .sc-facts li'
			);
			await expect(
				facts.filter( {
					hasText:
						/categor(y or tag has|ies and tags have) no French version yet/,
				} )
			).toHaveCount( 1 );
			await expect(
				facts
					.filter( { hasText: /pages and posts in French/ } )
					.getByRole( 'link', { name: /^Change/ } )
			).toHaveCount( 1 );
			await expect(
				facts.getByRole( 'link', { name: /^Change/ } )
			).toHaveCount( 1 );
		},
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-hide',
		calm: true,
		path: LANGUAGES,
		prepare: ( page ) => openDialog( page, 'Hide German' ),
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-remove-preview',
		path: `${ LANGUAGES }&view=edit&edition=fr`,
		prepare: openRemove,
	},
	{
		// French has notes for translators and texts on two images: the Remove card names them.
		setup: 'french-kept',
		lab: 'block',
		name: 'languages-remove-what-goes',
		path: `${ LANGUAGES }&view=edit&edition=fr`,
		prepare: async ( page ) => {
			await openRemove( page );
			await expect(
				page.locator( '#sitechorus-language-remove' )
			).toContainText( 'deleted with it' );
		},
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translations-default',
		path: TRANSLATIONS,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translations-filtered',
		path: FRENCH_MISSING,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translations-empty',
		path: `${ TRANSLATIONS }&edition=de&status=decision`,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translations-mark-dialog',
		path: `${ TRANSLATIONS }&edition=de&status=up_to_date`,
		prepare: async ( page ) => {
			await bulk( page, 'mark', 2 );
			await expect(
				page.locator( 'dialog.sitechorus-dialog[open]' )
			).toBeVisible();
		},
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translations-link-dialog',
		path: FRENCH_MISSING,
		prepare: async ( page ) => {
			await bulk( page, 'link', 2 );
			await expect(
				page.locator( 'dialog.sitechorus-dialog[open]' )
			).toBeVisible();
		},
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translate-dialog-estimate',
		calm: true,
		path: FRENCH_MISSING,
		prepare: openTranslate,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translate-dialog-by-hand',
		calm: true,
		path: FRENCH_MISSING,
		prepare: async ( page ) => {
			await openTranslate( page );
			await page
				.locator( TRANSLATE_MODAL )
				.locator( 'input[value="manual"]' )
				.check();
			await expect(
				page
					.locator( TRANSLATE_MODAL )
					.getByRole( 'button', { name: /^Copy/ } )
			).toBeEnabled();
		},
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'translate-page',
		calm: true,
		path: `${ TRANSLATIONS }&view=translate&edition=fr&status=missing&type=post%3Apost`,
	},
	{
		setup: 'bilingual',
		lab: 'block',
		name: 'settings-general-readers',
		path: `${ SETTINGS }&tab=general`,
		prepare: async ( page ) => {
			// The disclosure remembers that it was opened at the width before.
			const lines = page.locator( '#sitechorus-notes-lines-de' );
			if ( ! ( await lines.evaluate( ( details ) => details.open ) ) ) {
				await lines.locator( 'summary' ).click();
			}
			await expect( lines.locator( 'ul[lang="en"]' ) ).toBeVisible();
		},
	},
	{
		setup: 'translate-again',
		lab: 'block',
		name: 'translate-dialog-again',
		path: `${ TRANSLATIONS }&edition=de&status=up_to_date&type=post%3Apost`,
		prepare: async ( page ) => {
			await page
				.locator( 'tr[data-sitechorus-row]' )
				.first()
				.getByRole( 'link', { name: /^Translate again/ } )
				.click();
			await expect(
				page.locator( TRANSLATE_MODAL ).getByRole( 'button', {
					name: /^Translate \d+ (posts?|pages?|items?) again$/,
				} )
			).toBeEnabled( { timeout: 20_000 } );
		},
	},
	{
		setup: 'translate-again',
		lab: 'block',
		name: 'translate-page-again',
		path: `${ TRANSLATIONS }&view=translate&edition=de&status=up_to_date&type=post%3Apost&again=1`,
	},
	{
		setup: 'translate-again-offer',
		lab: 'block',
		name: 'overview-translate-again-offer',
		path: '/wp-admin/admin.php?page=sitechorus',
	},
	{
		setup: 'translate-again-offer',
		lab: 'block',
		name: 'languages-edit-translation-notes',
		calm: true,
		path: '/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=de',
		prepare: async ( page ) => {
			await page
				.locator( '#sitechorus-notes-title' )
				.scrollIntoViewIfNeeded();
		},
	},
	{
		// Needs attention in its order: automatic updates that stopped and a decision first, in the bad tone,
		// and the translations not checked yet in German and Arabic folded into one row.
		setup: 'attention-order',
		lab: 'block',
		name: 'overview-attention-order',
		path: OVERVIEW,
		fullPage: true,
		prepare: async ( page ) => {
			const rows = page.locator( ATTENTION_ROWS );
			await expect( rows.first() ).toHaveClass( /sc-attention--bad/ );
			await expect( rows.first() ).toContainText(
				'Automatic updates with WordPress AI stopped'
			);
			await expect(
				rows.filter( { hasText: /are not checked yet\.$/ } )
			).toHaveCount( 1 );
		},
	},
	{
		// More rows than the card shows: eight, and the way to the rest.
		setup: 'attention-many',
		lab: 'block',
		name: 'overview-attention-more-than-eight',
		path: OVERVIEW,
		fullPage: true,
		prepare: async ( page ) => {
			await expect( page.locator( ATTENTION_ROWS ) ).toHaveCount( 8 );
			await expect(
				page.getByRole( 'link', { name: 'See all in Translations' } )
			).toBeVisible();
		},
	},
	...[
		[
			'auto-updates-on',
			'on',
			/Automatic updates: on with WordPress AI\./,
		],
		[
			'auto-updates-two',
			'two-sources',
			/Automatic updates: on with WordPress AI and UnSpar\./,
		],
		[
			'auto-updates-cannot-run',
			'cannot-run',
			/^Automatic updates: on with UnSpar\. WordPress AI cannot run on this site\. Change automatic updates$/,
		],
		[
			'flag-only',
			'flag-only',
			/Updates only mark German translations as outdated/,
		],
		[ 'bilingual', 'off', /Automatic updates are off\./ ],
	].map( ( [ setup, state, line ] ) => ( {
		// The line of "When a translation is updated" for each way updates can go.
		setup,
		lab: 'block',
		name: `languages-edit-updates-${ state }`,
		path: `${ LANGUAGES }&view=edit&edition=de`,
		calm: true,
		prepare: async ( page ) => {
			const card = page.locator(
				'section[aria-labelledby="sitechorus-updates-title"]'
			);
			await expect(
				card.locator( '[data-sitechorus-auto-update-line]' )
			).toHaveText( line );
			await card.scrollIntoViewIfNeeded();
		},
	} ) ),
	{
		// A changed field: the "Unsaved changes" bar takes the place of the header's Save.
		setup: 'bilingual',
		lab: 'block',
		name: 'languages-edit-unsaved',
		calm: true,
		path: `${ LANGUAGES }&view=edit&edition=de`,
		prepare: async ( page ) => {
			// The next width opens the page again, which leaves the change.
			page.removeAllListeners( 'dialog' );
			page.on( 'dialog', ( dialog ) => dialog.accept() );
			await page
				.getByRole( 'textbox', { name: 'Name', exact: true } )
				.click();
			await page.keyboard.press( 'End' );
			await page.keyboard.type( ' ' );
			await expect(
				page.locator( '[data-sitechorus-unsaved]' )
			).toBeVisible();
		},
	},
	{
		// A coding tool is connected: the Coding agent card loses "No tool connected".
		setup: 'agent-connected',
		lab: 'block',
		name: 'settings-sources-agent-connected',
		calm: true,
		path: `${ SETTINGS }&tab=sources`,
		fullPage: true,
		prepare: async ( page ) => {
			await expect(
				page.getByRole( 'region', { name: 'Coding agent' } )
			).not.toContainText( 'No tool connected' );
		},
	},
	{
		setup: 'ai-unavailable',
		lab: 'block',
		name: 'translate-dialog-source-not-ready',
		path: FRENCH_MISSING,
		prepare: openTranslate,
	},
	{
		setup: 'ai-unavailable',
		lab: 'block',
		name: 'settings-sources-ai-unavailable',
		path: `${ SETTINGS }&tab=sources`,
		prepare: async ( page ) => {
			// No paid source is ready, so "Running paid runs" is not offered.
			await expect(
				page.getByRole( 'region', { name: 'WordPress AI' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'region', { name: 'Running paid runs' } )
			).toHaveCount( 0 );
		},
		fullPage: true,
	},
	{
		setup: 'cap-reached',
		lab: 'block',
		name: 'translate-dialog-problem',
		path: FRENCH_MISSING,
		prepare: async ( page ) => {
			await openTranslate( page );
			await page
				.locator( TRANSLATE_MODAL )
				.getByRole( 'button', {
					name: /^Translate \d+ (posts?|pages?|items?)$/,
				} )
				.click();
			await expect(
				page
					.locator( TRANSLATE_MODAL )
					.locator( '[data-sitechorus-problem]' )
			).toBeVisible();
		},
	},
	{
		setup: 'runs',
		lab: 'block',
		name: 'translate-dialog-progress',
		path: FRENCH_MISSING,
		prepare: async ( page ) => {
			// Each shot starts its own run. A row an earlier shot's run still
			// works on stays listed as missing, with nothing left to
			// translate, so every shot takes the next row.
			await page
				.locator( 'input[name="rows[]"]' )
				.nth( progressRuns++ )
				.check();
			await bulk( page, 'translate', 0 );
			// The button counts the row; an image the post shows comes along in a sentence of its own.
			const start = page
				.locator( TRANSLATE_MODAL )
				.getByRole( 'button', { name: /^Translate 1 (post|page)$/ } );
			await expect( start ).toBeEnabled( { timeout: 20_000 } );
			await start.click();
			// Past "Starting the run…"; runs are held here, so it stays at none done.
			await expect(
				page
					.locator( TRANSLATE_MODAL )
					.locator( '[data-sitechorus-progress]' )
			).toContainText(
				/Translating 1 (post|page)( and \d+ images?)? into French\. 0 of \d+ done\./
			);
		},
	},
	{
		setup: 'runs',
		lab: 'block',
		name: 'jobs-running',
		path: JOBS,
	},
	{
		setup: 'runs',
		lab: 'block',
		name: 'job-running',
		path: JOBS,
		prepare: async ( page ) => {
			await page.locator( 'table.sc-table a.sc-strong' ).first().click();
			await expect( page.locator( '.sc-head .sc-chip' ) ).toBeVisible();
		},
	},
	{
		setup: 'runs-done',
		lab: 'block',
		name: 'jobs-done',
		path: JOBS,
	},
	{
		setup: 'runs-failed',
		lab: 'block',
		name: 'job-with-failures',
		path: JOBS,
		prepare: async ( page ) => {
			await page.goto(
				site( 'block' ).at( `${ JOBS }&job=${ lastRun() }` )
			);
			await expect(
				page.locator( '#sitechorus-failed-title' )
			).toBeVisible();
		},
	},
	{
		// The run's row in Needs attention, with "Open the run" and "Dismiss".
		setup: 'runs-failed',
		lab: 'block',
		name: 'overview-attention-dismiss',
		fullPage: true,
		path: OVERVIEW,
		prepare: async ( page ) => {
			const row = page
				.locator( 'ul.sc-attention-list > li', {
					hasText:
						/A run into French finished, but \d+ items? failed\./,
				} )
				.first();
			await expect(
				row.getByRole( 'button', { name: /^Dismiss/ } )
			).toBeVisible();
		},
	},
	{
		setup: 'runs-failed-part',
		lab: 'block',
		name: 'jobs-done-with-a-failed-part',
		path: `${ JOBS }&status=failed`,
		prepare: async ( page ) => {
			await expect(
				page.locator( 'table.sc-table tr', {
					hasText: '1 of 2 done, 1 failed.',
				} )
			).not.toHaveCount( 0 );
		},
	},
	{
		setup: 'runs-failed-part',
		lab: 'block',
		name: 'compare-failed-part',
		path: () =>
			`/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=${ FAILED_PART.linked }&edition=fr`,
		prepare: async ( page ) => {
			await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
				'This part could not be translated.'
			);
		},
	},
	{
		setup: 'runs-failed-part',
		lab: 'block',
		name: 'translate-dialog-failed-part',
		path: FRENCH_MISSING,
		prepare: async ( page ) => {
			// A fresh pair of posts for each shot, run in the dialog with one part failing.
			const ids = failedPartPosts();
			queueAiAnswers( 'block', [ 'drop_placeholders' ] );
			await page.evaluate(
				( objects ) =>
					window.sitechorus.translate.open( {
						selection: { objects },
						editions: [ 'fr' ],
					} ),
				ids.map( ( id ) => ( { kind: 'post', id: Number( id ) } ) )
			);
			await expect(
				page
					.locator( TRANSLATE_MODAL )
					.getByRole( 'button', { name: /^Translate 2 posts$/ } )
			).toBeEnabled( { timeout: 20_000 } );
			await page
				.locator( TRANSLATE_MODAL )
				.getByRole( 'button', { name: /^Translate 2 posts$/ } )
				.click();
			runQueue( 'block' );
			await expect( page.locator( TRANSLATE_MODAL ) ).toContainText(
				'1 of 2 done, 1 failed.',
				{ timeout: 20_000 }
			);
		},
	},
	{
		// A page translated, changed and updated: Jobs tells the update from its translation.
		setup: 'runs-update',
		lab: 'block',
		name: 'jobs-with-an-update',
		path: JOBS,
		prepare: async ( page ) => {
			await expect(
				page.locator( 'table.sc-table a.sc-strong', {
					hasText:
						/^Update of "Sowing the beans" in French with WordPress AI$/,
				} )
			).toHaveCount( 1 );
		},
	},
	{
		setup: 'runs-failed',
		lab: 'block',
		name: 'job-done',
		path: JOBS,
		prepare: async ( page ) => {
			await page
				.locator( 'table.sc-table tr', { hasText: 'Done' } )
				.nth( 1 )
				.locator( 'a.sc-strong' )
				.click();
			await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
				'Done'
			);
		},
	},
	{
		// The coverage card's line about images that need texts.
		setup: 'images',
		lab: 'block',
		name: 'overview-coverage-images',
		fullPage: true,
		path: OVERVIEW,
		prepare: async ( page ) => {
			await expect(
				page.locator( 'ul.sc-coverage-images > li', {
					hasText: 'texts in German.',
				} )
			).toBeVisible();
		},
	},
	{
		// The Translate dialog with the images German misses, from that line.
		setup: 'images',
		lab: 'block',
		name: 'translate-dialog-images',
		path: OVERVIEW,
		prepare: async ( page ) => {
			await page
				.locator( 'ul.sc-coverage-images > li', {
					hasText: 'texts in German.',
				} )
				.getByRole( 'link', {
					name: 'Translate the texts of images in German',
				} )
				.click();
			await expect(
				page
					.locator( TRANSLATE_MODAL )
					.getByRole( 'button', { name: /^Translate \d+ images?$/ } )
			).toBeEnabled( { timeout: 20_000 } );
		},
	},
	{
		// A run of a post that brought its image along: the image's line and note.
		setup: 'images-run',
		lab: 'block',
		name: 'job-with-images',
		fullPage: true,
		path: () => `${ JOBS }&job=${ lastRun() }`,
		prepare: async ( page ) => {
			await expect(
				page.locator( 'table.sc-table tr', { hasText: 'Image texts' } )
			).not.toHaveCount( 0 );
		},
	},
	{
		// A failed item whose translation was marked as up to date afterwards.
		setup: 'runs-settled',
		lab: 'block',
		name: 'job-settled-note',
		fullPage: true,
		path: () => `${ JOBS }&job=${ lastRun() }`,
		prepare: async ( page ) => {
			await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
				'It is up to date now.'
			);
		},
	},
	{
		// A failed item whose original went to the trash afterwards.
		setup: 'runs-trashed',
		lab: 'block',
		name: 'job-settled-original-in-trash',
		fullPage: true,
		path: () => `${ JOBS }&job=${ lastRun() }`,
		prepare: async ( page ) => {
			await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
				'Its original is gone or in the trash.'
			);
		},
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'changes-outdated',
		path: partsPath( 'changes', 'outdated' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'changes-moved-and-removed',
		path: partsPath( 'changes', 'structure' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'changes-nothing-changed',
		calm: true,
		path: partsPath( 'changes', 'up' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'changes-not-checked-yet',
		path: partsPath( 'changes', 'unchecked' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'changes-waiting-update',
		path: partsPath( 'changes', 'waiting' ),
		// The waiting update's fourth block, "In German after the update".
		prepare: async ( page ) => {
			await expect(
				page.locator( '[data-sitechorus-pending-text]' ).first()
			).toBeVisible();
		},
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-up-to-date',
		calm: true,
		path: partsPath( 'compare', 'up' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		// Under 1100 px (the 390 and 768 px shots) the columns stack per part.
		name: 'compare-outdated',
		path: partsPath( 'compare', 'outdated' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-needs-a-decision',
		path: partsPath( 'compare', 'decision' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-editing',
		path: partsPath( 'compare', 'outdated' ),
		prepare: async ( page ) => {
			for ( const phrase of [
				'grass-clipping mulch',
				'Water the root area',
			] ) {
				await page
					.locator( '[data-sitechorus-part]', { hasText: phrase } )
					.locator( 'summary' )
					.click();
			}
			await expect(
				page.locator( '[data-sitechorus-edit-bar]' )
			).toBeVisible();
		},
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-draft',
		path: partsPath( 'compare', 'draft' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-not-checked-yet',
		path: partsPath( 'compare', 'unchecked' ),
	},
	{
		setup: 'parts',
		lab: 'block',
		name: 'compare-right-to-left',
		path: partsPath( 'compare', 'rtl', 'ar' ),
	},
	{
		// Two list items still in English: the confirm warns before marking.
		setup: 'parts',
		lab: 'block',
		name: 'compare-mark-same-as-original',
		path: () => `${ partsPath( 'compare', 'same' )() }&view=mark`,
		prepare: async ( page ) => {
			const warning = page.locator( '.sc-callout--warn', {
				hasText: 'still have the same text as the English original',
			} );
			await expect( warning ).toBeVisible();
			await warning.scrollIntoViewIfNeeded();
		},
	},
	{
		setup: 'strings-never',
		lab: 'block',
		name: 'strings-never-scanned',
		calm: true,
		path: STRINGS,
	},
	{
		setup: 'strings-scanning',
		lab: 'block',
		name: 'strings-scanning',
		path: STRINGS,
	},
	{
		setup: 'strings-list',
		lab: 'block',
		name: 'strings-list',
		path: STRINGS,
	},
	{
		// "All texts": also the ones only the editors show (theme.json labels, pattern titles).
		setup: 'strings-list',
		lab: 'block',
		name: 'strings-all-texts',
		path: `${ STRINGS }&shown=all`,
	},
	{
		setup: 'strings-list',
		lab: 'block',
		name: 'strings-empty',
		path: `${ STRINGS }&search=nothing+matches+this`,
	},
	{
		setup: 'strings-packs',
		lab: 'block',
		name: 'strings-language-pack-rows',
		path: `${ STRINGS }&status=translated`,
	},
	{
		setup: 'activity',
		lab: 'block',
		name: 'activity-filled',
		path: ACTIVITY,
	},
	{
		setup: 'activity',
		lab: 'block',
		name: 'activity-filtered',
		path: `${ ACTIVITY }&kind=runs&edition=de`,
	},
	{
		setup: 'activity',
		lab: 'block',
		name: 'activity-empty',
		calm: true,
		path: `${ ACTIVITY }&from=2001-01-01&to=2001-01-31`,
	},
	...[ 'general', 'addresses', 'content', 'sources', 'tools', 'privacy' ].map(
		( tab ) => ( {
			setup: 'settings',
			lab: 'block',
			name: `settings-${ tab }`,
			path: `${ SETTINGS }&tab=${ tab }`,
			calm: true,
		} )
	),
	{
		setup: 'wpml',
		lab: 'block',
		name: 'settings-content-file-rules',
		path: `${ SETTINGS }&tab=content`,
	},
	{
		setup: 'address-front',
		lab: 'block',
		name: 'settings-addresses-front',
		calm: true,
		path: `${ SETTINGS }&tab=addresses`,
	},
	{
		// IndexNow on with a last batch, stored in the options: nothing is sent.
		setup: 'indexnow',
		lab: 'block',
		name: 'settings-addresses-indexnow',
		calm: true,
		path: `${ SETTINGS }&tab=addresses`,
		prepare: async ( page ) => {
			await expect(
				page.locator( '#sitechorus-indexnow-enabled' )
			).toBeChecked();
			// The card's last line, so the shot holds the whole card at every width.
			await page.locator( '.sc-key-file' ).scrollIntoViewIfNeeded();
		},
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'settings-tools-new-token',
		calm: true,
		path: `${ SETTINGS }&tab=tools`,
		fullPage: true,
		prepare: async ( page ) => {
			// One token per shot: end the ones the other widths created.
			for ( const login of [ 'admin', 'night' ] ) {
				labWp( 'block', [
					'eval-file',
					SETTINGS_SCENARIO,
					'end-tokens',
					login,
				] );
			}
			await page.reload();
			await page
				.getByRole( 'region', {
					name: 'Create a personal access token',
				} )
				.getByLabel( 'Name' )
				.fill( 'Deploy script' );
			await Promise.all( [
				page.waitForEvent( 'load' ),
				page.getByRole( 'button', { name: 'Create token' } ).click(),
			] );
			await expect(
				page.locator( '[data-sitechorus-new-token]' )
			).toBeVisible();
		},
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'settings-tools-as-translator',
		calm: true,
		path: SETTINGS,
		accounts: [ 'translator' ],
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'connect-asked',
		calm: true,
		path: CONNECT,
		fullPage: true,
		prepare: async ( page ) => {
			await openDeviceLogin( page );
		},
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'connect-wrong-code',
		path: `${ CONNECT }&user_code=WDJB-MJHX`,
		fullPage: true,
		prepare: async ( page ) => {
			await expect(
				page.getByLabel( 'Code from your terminal' )
			).toHaveAttribute( 'aria-invalid', 'true' );
		},
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'connect-approved',
		calm: true,
		path: CONNECT,
		fullPage: true,
		prepare: async ( page ) => {
			await openDeviceLogin( page );
			await Promise.all( [
				page.waitForURL( /result=approved/ ),
				page.getByRole( 'button', { name: 'Allow' } ).click(),
			] );
			await expect( page.locator( '.sc-connect' ) ).toContainText(
				'Done.'
			);
		},
	},
	{
		setup: 'settings',
		lab: 'block',
		name: 'consent',
		calm: true,
		path: CONSENT,
		fullPage: true,
		// The device approval's card: the tool, "From: Browser", the permissions it asked for.
		prepare: async ( page ) => {
			await expect( page.locator( '.sc-connect' ) ).toContainText(
				'From: Browser'
			);
		},
	},
	{
		setup: 'live',
		lab: 'block',
		name: 'overview-live',
		path: OVERVIEW,
	},
	{
		setup: 'three-hidden',
		lab: 'block',
		name: 'overview-live-three-hidden',
		path: OVERVIEW,
	},
	{
		setup: 'left-untranslated',
		lab: 'block',
		name: 'translations-left-untranslated',
		calm: true,
		path: `${ TRANSLATIONS }&edition=fr&status=left_untranslated`,
	},
	{
		setup: 'left-untranslated',
		lab: 'block',
		name: 'settings-content-keep-in-english',
		calm: true,
		path: `${ SETTINGS }&tab=content`,
		fullPage: true,
	},
	{
		setup: 'many-languages',
		lab: 'block',
		name: 'overview-many-languages',
		path: OVERVIEW,
	},
	{
		setup: 'many-languages',
		lab: 'block',
		name: 'languages-many',
		calm: true,
		path: LANGUAGES,
	},
];

/**
 * The edit screen of a post of the `editor` setup.
 *
 * @param {string} key The post's key in EDITOR.
 * @return {Function} The address, once the setup ran.
 */
function editorPath( key ) {
	return () => `/wp-admin/post.php?post=${ EDITOR[ key ] }&action=edit`;
}

/**
 * Releases the post lock of a post of the `editor` setup, so the next
 * administrator opens it without "This post is already being edited".
 *
 * @param {string} key The post's key in EDITOR.
 * @return {Function} The `unlock` step.
 */
function unlock( key ) {
	return () =>
		labWp( 'block', [
			'eval',
			`delete_post_meta( ${ Number( EDITOR[ key ] ) }, '_edit_lock' );`,
		] );
}

/**
 * Shows the block editor's Translations panel: the settings sidebar open
 * on its Post tab (closed by default under 782 px), the panel expanded and
 * scrolled into view.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function showEditorPanel( page ) {
	const panel = page.locator(
		'.components-panel__body.sitechorus-editor-panel'
	);
	if ( ! ( await panel.isVisible() ) ) {
		await page
			.locator( '.editor-header' )
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
	}
	const tab = page.getByRole( 'tab', { name: 'Post' } );
	if (
		( await tab.count() ) &&
		( await tab.getAttribute( 'aria-selected' ) ) !== 'true'
	) {
		await tab.click();
	}
	await expect( panel ).toBeVisible();
	const toggle = panel.locator( '.components-panel__body-toggle' );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await toggle.click();
	}
	await expect(
		panel.locator( '.sitechorus-editor-panel__row' ).first()
	).toBeVisible( { timeout: 20_000 } );
	await panel.scrollIntoViewIfNeeded();
}

/**
 * Scrolls a part of a WordPress screen into view.
 *
 * @param {string} selector What to show.
 * @return {Function} The `prepare` step.
 */
function scrollTo( selector ) {
	return async ( page ) => {
		await page.locator( selector ).first().scrollIntoViewIfNeeded();
	};
}

// The editor panel's rows in each state, as `[ name, post ]`.
const PANEL_STATES = [
	[ 'missing', 'missing' ],
	[ 'draft', 'draft' ],
	[ 'up-to-date', 'up' ],
	[ 'outdated', 'outdated' ],
	[ 'needs-a-decision', 'decision' ],
	[ 'translating', 'translating' ],
	[ 'not-checked-yet', 'unchecked' ],
];

const WORDPRESS_SCREENS = [
	...PANEL_STATES.map( ( [ name, key ] ) => ( {
		setup: 'editor',
		lab: 'block',
		name: `editor-panel-${ name }`,
		path: editorPath( key ),
		unlock: unlock( key ),
		ready: 'iframe[name="editor-canvas"]',
		part: '.sitechorus-editor-panel',
		fullPage: false,
		prepare: showEditorPanel,
	} ) ),
	{
		setup: 'editor',
		lab: 'block',
		name: 'editor-pre-publish',
		path: editorPath( 'prepublish' ),
		unlock: unlock( 'prepublish' ),
		ready: 'iframe[name="editor-canvas"]',
		part: '.editor-post-publish-panel .sitechorus-editor-panel__prepublish',
		fullPage: false,
		prepare: async ( page ) => {
			await page.locator( '.editor-post-publish-panel__toggle' ).click();
			const check = page.locator(
				'.editor-post-publish-panel .sitechorus-editor-panel__prepublish'
			);
			await expect( check ).toContainText(
				'The German version is marked outdated when you publish this.'
			);
			await check.scrollIntoViewIfNeeded();
		},
	},
	{
		setup: 'editor',
		lab: 'block',
		name: 'classic-editor-box',
		path: editorPath( 'classic' ),
		unlock: unlock( 'classic' ),
		ready: '#sitechorus-translations .sitechorus-box',
		part: '#sitechorus-translations',
		fullPage: false,
		prepare: scrollTo( '#sitechorus-translations' ),
	},
	{
		setup: 'editor',
		lab: 'block',
		name: 'term-translations',
		path: () =>
			`/wp-admin/term.php?taxonomy=category&tag_ID=${ EDITOR.term }`,
		ready: '.sitechorus-term-translations',
		part: '.sitechorus-term-translations',
	},
	{
		setup: 'editor',
		lab: 'block',
		name: 'posts-languages-column',
		path: '/wp-admin/edit.php',
		// Under 783 px WordPress folds the column into each row's details.
		ready: 'table.wp-list-table',
		part: 'table.wp-list-table td.column-sitechorus_languages',
	},
	{
		setup: 'editor',
		lab: 'block',
		name: 'media-languages',
		path: () =>
			`/wp-admin/post.php?post=${ EDITOR.attachment }&action=edit`,
		unlock: unlock( 'attachment' ),
		ready: '#sitechorus-media-texts .sitechorus-media-texts',
		part: '#sitechorus-media-texts',
		fullPage: false,
		prepare: scrollTo( '#sitechorus-media-texts' ),
	},
	{
		// The German image version's own box: which image it stands in for.
		setup: 'editor',
		lab: 'block',
		name: 'media-languages-version',
		path: () =>
			`/wp-admin/post.php?post=${ EDITOR.attachment_version }&action=edit`,
		unlock: unlock( 'attachment_version' ),
		ready: '#sitechorus-media-texts .sc-media-version-of',
		part: '#sitechorus-media-texts',
		fullPage: false,
		prepare: scrollTo( '#sitechorus-media-texts' ),
	},
	{
		setup: 'editor',
		lab: 'classic',
		name: 'menus-languages',
		path: () => `/wp-admin/nav-menus.php?action=edit&menu=${ EDITOR.menu }`,
		ready: '#nav-menu-meta',
		part: '#sitechorus-switcher-box',
		fullPage: false,
		prepare: async ( page ) => {
			// New users see only some boxes; Screen Options shows SiteChorus's.
			const box = page.locator( '#sitechorus-switcher-box' );
			if ( ! ( await box.isVisible() ) ) {
				await page.locator( '#show-settings-link' ).click();
				await page.locator( '#sitechorus-switcher-box-hide' ).check();
				await page.locator( '#show-settings-link' ).click();
			}
			// Its accordion section opens like the other boxes there.
			const trigger = box.locator( 'button.accordion-trigger' );
			if (
				( await trigger.getAttribute( 'aria-expanded' ) ) !== 'true'
			) {
				await trigger.click();
			}
			const section = box.locator( '.sitechorus-menu-versions' );
			await expect( section ).toBeVisible();
			await section.scrollIntoViewIfNeeded();
		},
	},
	{
		setup: 'editor',
		lab: 'block',
		name: 'admin-bar-languages',
		path: '/tomatoes/',
		ready: '#wpadminbar',
		part: '#wp-admin-bar-sitechorus-languages',
		fullPage: false,
		prepare: async ( page ) => {
			// Under 783 px WordPress hides the node with most of the bar.
			const node = page.locator( '#wp-admin-bar-sitechorus-languages' );
			if ( await node.isVisible() ) {
				await node.hover();
				await expect(
					node.locator( '.ab-sub-wrapper' ).first()
				).toBeVisible();
			}
		},
	},
	{
		// Tools → Erase Personal Data after an erasure: SiteChorus says what it keeps and why.
		setup: 'privacy',
		lab: 'block',
		name: 'privacy-erase-personal-data',
		path: '/wp-admin/erase-personal-data.php',
		ready: '#the-list',
		part: 'tr.request-results',
		fullPage: true,
		prepare: async ( page ) => {
			const row = page.locator( '#the-list tr', {
				hasText: PRIVACY.email,
			} );
			// Under 783 px WordPress folds the row's columns behind "Show more details" (two buttons on top of each other on
			// this screen, so the keyboard opens it).
			const toggle = row
				.locator( 'button.toggle-row' )
				.filter( { visible: true } )
				.first();
			if ( await toggle.count() ) {
				await toggle.focus();
				await page.keyboard.press( 'Enter' );
			}
			// The confirmed request's "Erase personal data", then the completed request's "Force erase personal data".
			await row.hover();
			await row
				.locator( 'button.remove-personal-data-handle' )
				.filter( { visible: true } )
				.first()
				.click();
			await expect( page.locator( 'tr.request-results' ) ).toContainText(
				'This person turned on automatic updates with WordPress AI.',
				{ timeout: 30_000 }
			);
		},
	},
	{
		// Settings → Privacy → Policy Guide with SiteChorus's suggested text.
		setup: 'privacy',
		lab: 'block',
		name: 'privacy-policy-guide',
		path: '/wp-admin/options-privacy.php?tab=policyguide',
		ready: '.privacy-settings-accordion',
		part: '.privacy-settings-accordion-panel:not([hidden])',
		fullPage: false,
		prepare: async ( page ) => {
			const trigger = page.locator(
				'.privacy-settings-accordion-trigger',
				{ hasText: 'SiteChorus' }
			);
			if (
				( await trigger.getAttribute( 'aria-expanded' ) ) !== 'true'
			) {
				await trigger.click();
			}
			const panel = page.locator(
				`#${ await trigger.getAttribute( 'aria-controls' ) }`
			);
			await expect( panel ).toContainText(
				'SiteChorus can translate with outside services.'
			);
			await trigger.scrollIntoViewIfNeeded();
		},
	},
];

const EXTRA_LANGUAGES = [ 'es', 'it', 'pt', 'pl', 'sv' ];

/**
 * Puts a lab into the state the next screens need.
 *
 * @param {string} setup State.
 */
function prepareLab( setup ) {
	if ( setup === 'first-run' ) {
		resetPlainLab();
		labWp( 'plain', [ 'plugin', 'activate', 'sitechorus' ] );
		// Assign the existing content to German now instead of in the background.
		labWp( 'plain', [
			'eval',
			'$b = new SiteChorus\\Content\\Backfill(); while ( array() !== $b->pending() ) { $b->run_batch(); }',
		] );
	} else if ( setup === 'language-added' ) {
		labWp( 'plain', [
			'sitechorus',
			'editions',
			'create',
			'en',
			'--language=en',
			'--locale=en_US',
			'--name=English',
		] );
	} else if ( setup === 'seo-check-no-problems' ) {
		prepareLab( 'first-run' );
		prepareLab( 'language-added' );
		labWp( 'plain', [
			'eval',
			'( new SiteChorus\\Content\\LinkIndex() )->run_to_end(); do { ( new SiteChorus\\Sync\\WordCounts() )->run_batch(); } while ( ( new SiteChorus\\Sync\\WordCounts() )->remaining() > 0 );',
		] );
		labWp( 'plain', [ 'sitechorus', 'seo', 'check', '--again' ] );
	} else if ( setup === 'seo-check-never' ) {
		seoCheck( 'never' );
	} else if ( setup === 'seo-check-findings' ) {
		seoCheck( 'plant' );
		labWp( 'block', [ 'option', 'update', 'blog_public', '0' ] );
		labWp( 'block', [ 'sitechorus', 'seo', 'check', '--again' ] );
	} else if ( setup === 'seo-check-running' ) {
		// The open screen asks for the check, which would finish it.
		holdRuns( 'block', true );
		labWp( 'block', [ 'sitechorus', 'seo', 'check', '--again' ] );
		seoCheck( 'halfway' );
	} else if ( setup === 'seo-check-failed' ) {
		labWp( 'block', [ 'sitechorus', 'seo', 'check', '--again' ] );
		seoCheck( 'stopped' );
	} else if ( setup === 'activity-none' ) {
		// The plain lab is reset before its next use: its activity can go.
		labWp( 'plain', [
			'eval',
			'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}sitechorus_activity" );',
		] );
	} else if ( setup === 'wpml' ) {
		// A plugin written for WPML, whose wpml-config.xml supplies rules.
		labWp( 'block', [
			'eval-file',
			SETTINGS_SCENARIO,
			'wpml-plugin',
			'on',
		] );
	} else if ( setup === 'translate-again' ) {
		// German versions that are up to date, which a person can translate again.
		againPosts();
	} else if ( setup === 'translate-again-offer' ) {
		// German's notes changed: the Overview and German's page offer to translate it again.
		againPosts();
		labWp( 'block', [
			'eval',
			'\\SiteChorus\\Jobs\\TranslateAgainOffers::record( "de", 1, array( "notes" ) );',
		] );
	} else if ( setup === 'french-kept' ) {
		labWp( 'block', [ 'eval', FRENCH_KEPT.on ] );
	} else if ( setup === 'indexnow' ) {
		labWp( 'block', [ 'eval-file', SETTINGS_SCENARIO, 'indexnow', 'on' ] );
	} else if ( setup === 'address-front' ) {
		// Fixed words at the start of post addresses, translated into German.
		labWp( 'block', [ 'rewrite', 'structure', '/thema/%postname%/' ] );
		labWp( 'block', [
			'eval',
			"$b = ( new SiteChorus\\Settings\\SettingsStore() )->get()->bases_of( 'de' ); $b['front'] = 'artikel'; ( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::command_line(), array( 'bases' => array( 'de' => $b ) ) );",
		] );
	} else if ( setup === 'ai-unavailable' ) {
		labWp( 'block', [
			'option',
			'update',
			'sitechorus_lab_fake_ai_unavailable',
			'1',
		] );
	} else if ( setup === 'cap-reached' ) {
		labWp( 'block', [
			'option',
			'delete',
			'sitechorus_lab_fake_ai_unavailable',
		] );
		setCap( 1 );
	} else if ( setup === 'runs' ) {
		setCap( null );
	} else if ( setup === 'runs-done' ) {
		runQueue( 'block' );
	} else if ( setup === 'runs-failed-part' ) {
		// Two posts into French, the first losing the link markers of one part.
		[ FAILED_PART.linked, FAILED_PART.plain ] = failedPartPosts();
		queueAiAnswers( 'block', [ 'drop_placeholders' ] );
		labWp( 'block', [
			'sitechorus',
			'translate',
			FAILED_PART.linked,
			FAILED_PART.plain,
			'--edition=fr',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] );
	} else if ( setup === 'runs-update' ) {
		// A fresh post into French, then changed and updated with WordPress AI.
		const sowing = failedPartPosts()[ 1 ];
		const translate = () =>
			labWp( 'block', [
				'sitechorus',
				'translate',
				sowing,
				'--edition=fr',
				'--source=wordpress-ai',
				'--yes',
				'--wait',
			] );
		translate();
		labWp( 'block', [
			'post',
			'update',
			sowing,
			'--post_content=<!-- wp:paragraph --><p>Sow the beans in late May.</p><!-- /wp:paragraph -->',
		] );
		translate();
	} else if ( setup === 'runs-failed' ) {
		queueAiAnswers( 'block', [ 'http_error' ] );
		const missing = labWp( 'block', [
			'eval',
			'$r = ( new SiteChorus\\Content\\ContentCatalog() )->list( SiteChorus\\Security\\Actor::system(), array( "edition" => "fr", "status" => "missing", "kind" => "post", "post_type" => "post" ), 2 ); echo implode( " ", array_column( $r["items"], "id" ) );',
		] )
			.trim()
			.split( ' ' );
		labWp( 'block', [
			'sitechorus',
			'translate',
			...missing,
			'--edition=fr',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] );
	} else if ( setup === 'images' ) {
		// A new post whose featured image has texts only in English.
		imagePost( 'block', 'Herb spiral' );
	} else if ( setup === 'images-run' ) {
		// A new post into German with WordPress AI: its featured image comes along.
		const { post } = imagePost( 'block', 'Bean trellis' );
		labWp( 'block', [
			'sitechorus',
			'translate',
			String( post ),
			'--edition=de',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] );
	} else if ( setup === 'runs-settled' ) {
		// Two posts into French, the first losing a part's link markers; its draft is then marked as up to date.
		const [ linked, plain ] = failedPartPosts();
		queueAiAnswers( 'block', [ 'drop_placeholders' ] );
		labWp( 'block', [
			'sitechorus',
			'translate',
			linked,
			plain,
			'--edition=fr',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] );
		labWp( 'block', [
			'sitechorus',
			'mark-up-to-date',
			linked,
			'--edition=fr',
		] );
	} else if ( setup === 'runs-trashed' ) {
		// Two posts into French, the first losing a part's link markers; its original then goes to the trash.
		const [ linked, plain ] = failedPartPosts();
		queueAiAnswers( 'block', [ 'drop_placeholders' ] );
		labWp( 'block', [
			'sitechorus',
			'translate',
			linked,
			plain,
			'--edition=fr',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] );
		labWp( 'block', [ 'post', 'delete', linked ] );
		TRASHED.post = linked;
	} else if ( setup === 'parts' ) {
		const step = ( ...args ) =>
			labWp( 'block', [ 'eval-file', SCENARIO, ...args ] ).trim();
		const translated = ( ...more ) =>
			String( JSON.parse( step( 'translated', ...more ) ).post );

		PARTS.up = translated( 'de' );
		PARTS.outdated = translated( 'de' );
		step( 'change', PARTS.outdated, '1' );
		PARTS.structure = translated( 'de' );
		step( 'change', PARTS.structure, 'structure' );
		PARTS.decision = translated( 'de' );
		step(
			'hand',
			PARTS.decision,
			'de',
			'Wurzelbereich',
			'Gießen Sie nur an die Wurzeln, nie über die Blätter.'
		);
		step( 'change', PARTS.decision, '1' );
		step( 'change', PARTS.decision, '2' );
		PARTS.unchecked = translated( 'de' );
		step( 'unchecked', PARTS.unchecked, 'de' );
		PARTS.waiting = translated( 'de' );
		step( 'change', PARTS.waiting, '1' );
		step( 'waiting', PARTS.waiting, 'de' );
		PARTS.draft = translated( 'de', 'draft' );
		PARTS.rtl = translated( 'ar' );
		step( 'change', PARTS.rtl, '1' );
		// Two parts put back in English by hand: the mark confirm warns.
		PARTS.same = translated( 'de' );
		step(
			'hand',
			PARTS.same,
			'de',
			'Prüfen Sie Kübel',
			'Check pots every day.'
		);
		step(
			'hand',
			PARTS.same,
			'de',
			'Gießen Sie direkt',
			'Water the root area directly, never over the leaves.'
		);
	} else if ( setup === 'editor' ) {
		const step = ( ...args ) =>
			labWp( 'block', [ 'eval-file', SCENARIO, ...args ] ).trim();
		const translated = ( ...more ) =>
			String( JSON.parse( step( 'translated', ...more ) ).post );

		quietBlockEditor( 'block' );
		EDITOR.missing = step( 'post' );
		EDITOR.draft = translated( 'de', 'draft' );
		EDITOR.up = translated( 'de' );
		EDITOR.outdated = translated( 'de' );
		step( 'change', EDITOR.outdated, '1' );
		EDITOR.decision = translated( 'de' );
		step(
			'hand',
			EDITOR.decision,
			'de',
			'Wurzelbereich',
			'Gießen Sie nur an die Wurzeln, nie über die Blätter.'
		);
		step( 'change', EDITOR.decision, '1' );
		step( 'change', EDITOR.decision, '2' );
		EDITOR.unchecked = translated( 'de' );
		step( 'unchecked', EDITOR.unchecked, 'de' );
		// An update run that waits until the test ends: German reads Translating.
		holdRuns( 'block', true );
		EDITOR.translating = translated( 'de' );
		step( 'change', EDITOR.translating, '1' );
		labWp( 'block', [
			'sitechorus',
			'sync',
			EDITOR.translating,
			'--edition=de',
			'--update',
			'--source=wordpress-ai',
			'--yes',
		] );
		// A draft original with a German version: the pre-publish check.
		EDITOR.prepublish = translated( 'de' );
		labWp( 'block', [
			'post',
			'update',
			EDITOR.prepublish,
			'--post_status=draft',
		] );
		EDITOR.classic = translated( 'de' );
		step( 'change', EDITOR.classic, '1' );
		editorScenario( 'block', 'classic', EDITOR.classic );
		Object.assign( EDITOR, JSON.parse( editorScenario( 'block', 'ids' ) ), {
			menu: JSON.parse( editorScenario( 'classic', 'ids' ) ).menu,
		} );
	} else if ( setup.startsWith( 'strings-' ) ) {
		const strings = ( ...args ) =>
			labWp( 'block', [ 'eval-file', STRINGS_SCENARIO, ...args ] );
		strings( 'reset' );
		if ( setup === 'strings-scanning' ) {
			strings( 'scanning' );
		} else if ( setup === 'strings-list' ) {
			strings( 'scan' );
			strings( 'translate', 'Designed with %s', 'Gestaltet mit %s' );
			strings( 'translate', 'Shop', 'Laden' );
		} else if ( setup === 'strings-packs' ) {
			strings( 'pack' );
		}
	} else if ( setup === 'activity' ) {
		ACTIVITY_ROWS.push(
			JSON.parse(
				labWp( 'block', [ 'eval-file', ACTIVITY_SCENARIO, 'story' ] )
			)
		);
	} else if ( setup === 'scheduled-tasks-off' ) {
		// WordPress's scheduled tasks off, and a core event two hours overdue.
		fs.mkdirSync( path.dirname( CRON_OFF ), { recursive: true } );
		fs.writeFileSync(
			CRON_OFF,
			"<?php\n// Lab only: the screenshot of WordPress's scheduled tasks turned off.\nif ( ! defined( 'DISABLE_WP_CRON' ) ) {\n\tdefine( 'DISABLE_WP_CRON', true );\n}\n"
		);
		labWp( 'block', [
			'eval',
			"wp_clear_scheduled_hook( 'wp_version_check' ); wp_schedule_event( time() - 2 * HOUR_IN_SECONDS, 'twicedaily', 'wp_version_check' );",
		] );
	} else if ( setup === 'live' ) {
		labWp( 'block', [ 'sitechorus', 'editions', 'launch', 'fr' ] );
		labWp( 'block', [
			'eval',
			'( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), array( "setup" => array( "translate_by_hand" => true, "switcher_placed" => true ) ) );',
		] );
	} else if ( setup === 'three-hidden' ) {
		// French and two more hidden languages next to live German.
		for ( const id of EXTRA_LANGUAGES.slice( 0, 2 ) ) {
			labWp( 'block', [
				'eval',
				`( new SiteChorus\\Editions\\EditionService() )->create( SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ), array( 'id' => '${ id }', 'language' => '${ id }', 'locale' => '${ id }_${ id.toUpperCase() }', 'name' => SiteChorus\\Switcher\\Languages::all()['${ id }']['name'], 'native_name' => SiteChorus\\Switcher\\Languages::all()['${ id }']['native_name'] ) );`,
			] );
		}
	} else if ( setup === 'left-untranslated' ) {
		// Two posts stay English in French on purpose, and pages stay English everywhere.
		labWp( 'block', [
			'eval',
			"$a = SiteChorus\\Security\\Actor::command_line(); foreach ( ( new SiteChorus\\Content\\ContentCatalog() )->list( $a, array( 'edition' => 'fr', 'status' => 'missing', 'kind' => 'post', 'post_type' => 'post' ), 2 )['items'] as $item ) { ( new SiteChorus\\Content\\LeftUntranslated() )->set( $a, SiteChorus\\Content\\ObjectRef::post( (int) $item['id'] ), 'fr', true ); } ( new SiteChorus\\Settings\\SettingsService() )->update( $a, array( 'untranslated_post_types' => array( 'page' ) ) );",
		] );
	} else if ( setup === 'many-languages' ) {
		for ( const id of EXTRA_LANGUAGES ) {
			labWp( 'block', [
				'eval',
				`if ( ! ( new SiteChorus\\Editions\\EditionRegistry() )->has( '${ id }' ) ) ( new SiteChorus\\Editions\\EditionService() )->create( SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ), array( 'id' => '${ id }', 'language' => '${ id }', 'locale' => '${ id }_${ id.toUpperCase() }', 'name' => SiteChorus\\Switcher\\Languages::all()['${ id }']['name'], 'native_name' => SiteChorus\\Switcher\\Languages::all()['${ id }']['native_name'] ) );`,
			] );
		}
	} else if ( setup === 'attention-order' ) {
		ATTENTION.undo = attentionScenario( 1 );
	} else if ( setup === 'attention-many' ) {
		// Six decisions next to the other rows: more than the card's eight.
		ATTENTION.undo = attentionScenario( 6 );
	} else if ( setup === 'auto-updates-on' ) {
		autoUpdatesOn( [ 'wordpress-ai' ] );
	} else if ( setup === 'auto-updates-two' ) {
		connectUnSpar();
		autoUpdatesOn( [ 'wordpress-ai', 'unspar' ] );
	} else if ( setup === 'auto-updates-cannot-run' ) {
		// WordPress without the AI client: WordPress AI's switch stays on, but it cannot run.
		connectUnSpar();
		labWp( 'block', [
			'option',
			'update',
			'sitechorus_lab_fake_ai_unavailable',
			'1',
		] );
		autoUpdatesOn( [ 'wordpress-ai', 'unspar' ] );
	} else if ( setup === 'flag-only' ) {
		UPDATE_RULE.before = labWp( 'block', [
			'eval',
			'echo ( new SiteChorus\\Editions\\EditionRegistry() )->get( "de" )->update_rule;',
		] ).trim();
		labWp( 'block', [
			'eval',
			'( new SiteChorus\\Editions\\EditionService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), "de", array( "update_rule" => "flag_only" ) );',
		] );
	} else if ( setup === 'agent-connected' ) {
		labWp( 'block', [
			'eval',
			'( new SiteChorus\\Auth\\Connections() )->create_personal( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), "Coding agent", array( "read", "translate" ), 30 );',
		] );
	} else if ( setup === 'privacy' ) {
		// Robin Weber, an editor who turned automatic updates of WordPress AI on, asked for their personal data to be erased.
		const request = labWp( 'block', [
			'eval',
			`${ PRIVACY_FORGET } $user = get_user_by( 'id', wp_insert_user( array( 'user_login' => 'robin-weber', 'user_email' => '${ PRIVACY.email }', 'user_pass' => wp_generate_password(), 'display_name' => 'Robin Weber', 'role' => 'editor' ) ) ); $store = new SiteChorus\\Settings\\SettingsStore(); $store->save( $store->get()->with_auto_update( 'wordpress-ai', array( 'on' => true, 'by' => (int) $user->ID, 'since' => gmdate( 'Y-m-d\\TH:i:s\\Z' ) ) ) ); echo (int) wp_create_user_request( '${ PRIVACY.email }', 'remove_personal_data', array(), 'confirmed' );`,
		] ).trim();
		expect( Number( request ) ).toBeGreaterThan( 0 );
	}
}

/**
 * A step of the SEO check's scenario on the block lab, which has no SEO
 * plugin.
 *
 * @param {string} step `plant`, `remove`, `never` or `halfway`.
 */
function seoCheck( step ) {
	labWp( 'block', [ 'eval-file', SEO_CHECK_SCENARIO, 'none', step ] );
}

/**
 * Sets WordPress AI's monthly cap on the block lab, in words; null for none.
 *
 * @param {number|null} cap Cap.
 */
function setCap( cap ) {
	labWp( 'block', [
		'eval',
		`( new SiteChorus\\Sources\\SourceService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ), 'wordpress-ai', array( 'monthly_cap' => ${
			cap === null ? 'null' : Number( cap )
		} ), false );`,
	] );
}

/**
 * Puts the block lab back as seeded: French hidden, no setup answers, no
 * extra languages.
 */
function restoreBlockLab() {
	labWp( 'block', [ 'sitechorus', 'editions', 'hide', 'fr' ] );
	labWp( 'block', [
		'eval',
		'( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), array( "setup" => array( "translate_by_hand" => false, "switcher_placed" => false ) ) );',
	] );
	removeExtraLanguages();
}

/**
 * Takes back a setup whose changes later shots must not see: what
 * `left-untranslated` left untranslated, the scheduled tasks
 * `scheduled-tasks-off` turned off, the structure and German word of
 * `address-front`, the offer of `translate-again-offer`, and the planted
 * pages and stored checks of `seo-check-findings`, `seo-check-running` and
 * `seo-check-failed`.
 *
 * @param {string} setup The setup the labs are in.
 */
function undoSetup( setup ) {
	if ( setup === 'attention-order' || setup === 'attention-many' ) {
		ATTENTION.undo();
		ATTENTION.undo = null;
		return;
	}
	if ( setup === 'auto-updates-on' ) {
		autoUpdatesOff();
		return;
	}
	if ( setup === 'auto-updates-two' || setup === 'auto-updates-cannot-run' ) {
		autoUpdatesOff();
		labWp( 'block', [
			'eval',
			'delete_option( "sitechorus_unspar" ); delete_option( "sitechorus_lab_fake_ai_unavailable" );',
		] );
		return;
	}
	if ( setup === 'flag-only' ) {
		labWp( 'block', [
			'eval',
			`( new SiteChorus\\Editions\\EditionService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), "de", array( "update_rule" => "${ UPDATE_RULE.before }" ) );`,
		] );
		return;
	}
	if ( setup === 'agent-connected' ) {
		labWp( 'block', [
			'eval-file',
			SETTINGS_SCENARIO,
			'end-tokens',
			'admin',
		] );
		return;
	}
	if ( setup === 'runs-trashed' ) {
		labWp( 'block', [ 'post', 'delete', TRASHED.post, '--force' ] );
		return;
	}
	if ( setup === 'privacy' ) {
		labWp( 'block', [ 'eval', PRIVACY_FORGET ] );
		autoUpdatesOff();
		return;
	}
	if ( setup === 'french-kept' ) {
		labWp( 'block', [ 'eval', FRENCH_KEPT.off ] );
		return;
	}
	if ( setup === 'indexnow' ) {
		labWp( 'block', [ 'eval-file', SETTINGS_SCENARIO, 'indexnow', 'off' ] );
		return;
	}
	if ( setup === 'translate-again-offer' ) {
		labWp( 'block', [
			'eval',
			'\\SiteChorus\\Jobs\\TranslateAgainOffers::forget( "de" );',
		] );
		return;
	}
	if ( setup === 'seo-check-findings' ) {
		labWp( 'block', [ 'option', 'update', 'blog_public', '1' ] );
		seoCheck( 'remove' );
		seoCheck( 'never' );
		return;
	}
	if ( setup === 'seo-check-running' ) {
		seoCheck( 'never' );
		holdRuns( 'block', false );
		return;
	}
	if ( setup === 'seo-check-failed' ) {
		seoCheck( 'never' );
		return;
	}
	if ( setup === 'address-front' ) {
		labWp( 'block', [ 'rewrite', 'structure', '/%postname%/' ] );
		labWp( 'block', [
			'eval',
			"$b = ( new SiteChorus\\Settings\\SettingsStore() )->get()->bases_of( 'de' ); unset( $b['front'] ); ( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::command_line(), array( 'bases' => array( 'de' => $b ) ) );",
		] );
		return;
	}
	if ( setup === 'scheduled-tasks-off' ) {
		fs.rmSync( CRON_OFF, { force: true } );
		labWp( 'block', [
			'eval',
			"wp_clear_scheduled_hook( 'wp_version_check' ); wp_schedule_event( time() + 12 * HOUR_IN_SECONDS, 'twicedaily', 'wp_version_check' );",
		] );
		return;
	}
	if ( setup !== 'left-untranslated' ) {
		return;
	}
	labWp( 'block', [
		'eval',
		"delete_metadata( 'post', 0, '_sitechorus_left_untranslated', '', true ); ( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::command_line(), array( 'untranslated_post_types' => array() ) );",
	] );
}

/**
 * Removes what `many-languages` added.
 */
function removeExtraLanguages() {
	for ( const id of EXTRA_LANGUAGES ) {
		labWp( 'block', [
			'eval',
			`$s = new SiteChorus\\Editions\\EditionService(); if ( ( new SiteChorus\\Editions\\EditionRegistry() )->has( '${ id }' ) ) { $s->delete( SiteChorus\\Security\\Actor::user( get_user_by( 'login', 'admin' )->ID ), '${ id }', null, true ); }`,
		] );
	}
}

test.describe.configure( { timeout: 1_800_000 } );

/**
 * Runs a check and reports its failure without stopping the set.
 *
 * @param {Function} check An async check that throws when it fails.
 * @param {string}   what  What is checked, with the file's name.
 */
async function softly( check, what ) {
	try {
		await check();
	} catch ( error ) {
		expect.soft( error.message, what ).toBe( '' );
	}
}

/**
 * Shoots each screen at every width as both administrators, putting the
 * labs into each entry's setup first.
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 * @param {Object[]}                           screens Entries.
 * @param {{setup: string}}                    state   Keeps the setup the labs are in, for the clean-up.
 */
async function shoot( browser, screens, state ) {
	for ( const screen of screens ) {
		if ( ONLY && ! ONLY.test( screen.name ) ) {
			continue;
		}
		if ( screen.setup !== state.setup ) {
			undoSetup( state.setup );
			prepareLab( screen.setup );
			state.setup = screen.setup;
		}

		for ( const who of screen.accounts || [ 'default', 'dark' ] ) {
			if ( screen.unlock ) {
				screen.unlock();
			}
			const context = await browser.newContext();
			// A step that cannot happen fails the shot instead of waiting for the test's end.
			context.setDefaultTimeout( 60_000 );
			const page = await context.newPage();
			await page.emulateMedia( { reducedMotion: 'reduce' } );
			await logIn( page, screen.lab, who );

			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto(
					site( screen.lab ).at(
						typeof screen.path === 'function'
							? screen.path()
							: screen.path
					)
				);
				await expect(
					page
						.locator( screen.ready || '.wrap.sitechorus-admin' )
						.first()
				).toBeVisible( { timeout: 30_000 } );
				if ( screen.prepare ) {
					await screen.prepare( page );
				}
				const file = `admin-${ screen.name }-${ who }-${ width }.png`;
				await expectNoLayoutOverflow( page, { name: file } );
				// axe once per state and colour scheme, at the widest width:
				// SiteChorus's own screens with their one primary button,
				// WordPress's screens on SiteChorus's part of them, without
				// WordPress's own buttons in Midnight (their red is
				// WordPress's palette). A failure is reported with the file's
				// name and the set goes on, so one run shows every state's
				// problems; the test still fails.
				if ( width === WIDTHS[ WIDTHS.length - 1 ] ) {
					const except = leftOutForAxe( who );
					await softly(
						() =>
							screen.part
								? expectAccessible( page, screen.part, except )
								: expectAccessibleAdmin( page, except ),
						`axe on ${ file }`
					);
					if ( screen.calm ) {
						await softly(
							() => expectCalm( page ),
							`calm on ${ file }`
						);
					}
				}
				await page.screenshot( {
					path: path.join( SCREENSHOTS, file ),
					animations: 'disabled',
					fullPage: screen.fullPage ?? ! screen.prepare,
				} );
			}

			await context.close();
		}
	}
}

const SHOTS_WANTED =
	'Set SITECHORUS_BROWSER_SCREENSHOTS to a directory to take screenshots (composer run ux:screens).';

test( 'every screen and the Translate dialog load files from the site and WordPress only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );

	for ( const address of [
		OVERVIEW,
		LANGUAGES,
		`${ LANGUAGES }&view=edit&edition=de`,
		TRANSLATIONS,
		JOBS,
		...[
			'general',
			'addresses',
			'content',
			'sources',
			'tools',
			'privacy',
		].map( ( tab ) => `${ SETTINGS }&tab=${ tab }` ),
	] ) {
		await page.goto( site( 'block' ).at( address ) );
		await expect(
			page.locator( '.sitechorus-admin' ).first()
		).toBeVisible();
	}

	// The dialog loads its estimate when it opens.
	await page.goto( site( 'block' ).at( FRENCH_MISSING ) );
	await openTranslate( page );
} );

test( 'admin screens at every width in both colour schemes', async ( {
	browser,
} ) => {
	test.skip( ! screenshotsWanted(), SHOTS_WANTED );
	const state = { setup: '' };

	try {
		await shoot( browser, SCREENS, state );
	} finally {
		labWp( 'block', [
			'option',
			'delete',
			'sitechorus_lab_fake_ai_unavailable',
		] );
		queueAiAnswers( 'block', [] );
		setCap( null );
		labWp( 'block', [ 'eval-file', STRINGS_SCENARIO, 'reset' ] );
		// The tokens the Connected tools shots created.
		for ( const login of [ 'admin', 'night', 'translator' ] ) {
			labWp( 'block', [
				'eval-file',
				SETTINGS_SCENARIO,
				'end-tokens',
				login,
			] );
		}
		for ( const rows of ACTIVITY_ROWS.splice( 0 ) ) {
			labWp( 'block', [
				'eval-file',
				ACTIVITY_SCENARIO,
				'remove',
				String( rows.first ),
				String( rows.last ),
			] );
		}
		labWp( 'block', [
			'eval-file',
			SETTINGS_SCENARIO,
			'wpml-plugin',
			'off',
		] );
		if (
			[ 'live', 'many-languages', 'three-hidden' ].includes( state.setup )
		) {
			restoreBlockLab();
		}
		undoSetup( state.setup );
	}
} );

test( 'WordPress screens at every width in both colour schemes', async ( {
	browser,
} ) => {
	test.skip( ! screenshotsWanted(), SHOTS_WANTED );
	const state = { setup: '' };

	try {
		await shoot( browser, WORDPRESS_SCREENS, state );
	} finally {
		// The held update run finishes; runs go on in web requests again.
		runQueue( 'block' );
		holdRuns( 'block', false );
		undoSetup( state.setup );
	}
} );
