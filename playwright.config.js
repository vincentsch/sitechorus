/**
 * Playwright for the browser tests in tests/browser: headless Chromium only,
 * one worker (the tests share three lab sites and change them), no retries.
 * Run them with `composer run test:browser` (tools/test-browser.sh), which
 * seeds the labs and sets SITECHORUS_BROWSER_BLOCK_URL,
 * SITECHORUS_BROWSER_CLASSIC_URL and SITECHORUS_BROWSER_PLAIN_URL. The
 * `chromium-no-js` project runs the tests tagged `@no-js` with JavaScript
 * turned off: the admin flows of admin-no-js.spec.js, the classic editor
 * box of admin-editor.spec.js, the Strings page of admin-strings.spec.js,
 * the Activity screen of admin-activity.spec.js, the Settings tabs of
 * admin-settings.spec.js, device approval in admin-connect.spec.js, the
 * import from Polylang in admin-polylang.spec.js, connecting UnSpar in
 * admin-unspar.spec.js, the Translate dialog's page with UnSpar in
 * translate-unspar.spec.js, adding a DeepL key and the Translate dialog's
 * page with DeepL in admin-deepl.spec.js, the Overview's line about
 * images that need texts in admin-images.spec.js and the SEO check in
 * admin-seo-check.spec.js;
 * every other test runs in `chromium`.
 */
const path = require( 'path' );
const { defineConfig, devices } = require( '@playwright/test' );

const labDir = process.env.SITECHORUS_LAB_DIR || path.join( __dirname, '.lab' );

module.exports = defineConfig( {
	testDir: 'tests/browser',
	testMatch: '**/*.spec.js',
	outputDir: path.join( labDir, 'browser', 'results' ),
	fullyParallel: false,
	workers: 1,
	retries: 0,
	forbidOnly: true,
	reporter: 'list',
	timeout: 60_000,
	expect: { timeout: 5_000 },
	use: {
		headless: true,
		screenshot: 'only-on-failure',
		trace: 'off',
		video: 'off',
	},
	projects: [
		{
			name: 'chromium',
			testIgnore: '**/admin-no-js.spec.js',
			grepInvert: /@no-js/,
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1440, height: 900 },
			},
		},
		{
			name: 'chromium-no-js',
			testMatch: [
				'**/admin-no-js.spec.js',
				'**/admin-editor.spec.js',
				'**/admin-strings.spec.js',
				'**/admin-activity.spec.js',
				'**/admin-settings.spec.js',
				'**/admin-connect.spec.js',
				'**/admin-polylang.spec.js',
				'**/admin-unspar.spec.js',
				'**/translate-unspar.spec.js',
				'**/admin-deepl.spec.js',
				'**/auto-translations.spec.js',
				'**/admin-images.spec.js',
				'**/admin-seo-check.spec.js',
			],
			grep: /@no-js/,
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1440, height: 900 },
				javaScriptEnabled: false,
			},
		},
	],
} );
