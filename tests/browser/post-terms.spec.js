/**
 * Categories and tags of a post's own language in WordPress's own screens,
 * on the bilingual block lab: a German post is offered German categories
 * and tags in the block editor and gets German ones when new ones are typed,
 * also under a name English has already; the lists follow the post when the
 * panel changes its language. The classic editor's boxes, quick edit and
 * bulk edit show and make the terms of the post's language too.
 */
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	editorScenario,
	expectOnlyOwnHosts,
	holdRuns,
	labWp,
	logIn,
	quietBlockEditor,
	site,
} = require( './support' );

expectOnlyOwnHosts( test );

test.describe.configure( { timeout: 120_000 } );

// The labs' PHP server answers one request at a time.
const expect = baseExpect.configure( { timeout: 30_000 } );

// What these tests add to the lab, which they take away again.
const added = [];
let lastTerm = '';

test.beforeAll( () => {
	holdRuns( 'block', true );
	quietBlockEditor( 'block' );
	lastTerm = labWp( 'block', [
		'eval',
		`echo max( get_terms( array( 'taxonomy' => array( 'category', 'post_tag' ), 'hide_empty' => false, 'fields' => 'ids' ) ) );`,
	] ).trim();
} );
test.afterAll( () => {
	labWp( 'block', [
		'eval',
		`foreach ( array( ${ added.join( ', ' ) } ) as $id ) { wp_delete_post( $id, true ); }
		foreach ( get_terms( array( 'taxonomy' => array( 'category', 'post_tag' ), 'hide_empty' => false ) ) as $term ) {
			if ( $term->term_id > ${ lastTerm } ) { wp_delete_term( $term->term_id, $term->taxonomy ); }
		}`,
	] );
	holdRuns( 'block', false );
} );

/**
 * A published post in a language.
 *
 * @param {string} edition Language ID.
 * @param {string} title   Title.
 * @return {string} Post ID.
 */
function newPost( edition, title ) {
	const post = editorScenario( 'block', 'post', edition, title );
	added.push( post );
	return post;
}

/**
 * The terms a post has.
 *
 * @param {string} post     Post ID.
 * @param {string} taxonomy Taxonomy.
 * @return {string} `Name (language)`, in alphabetical order, separated by commas.
 */
function termsOf( post, taxonomy ) {
	return labWp( 'block', [
		'eval',
		`$names = array();
		foreach ( wp_get_object_terms( ${ post }, '${ taxonomy }' ) as $term ) {
			$names[] = $term->name . ' (' . ( new SiteChorus\\Content\\ObjectEditions() )->of_term( $term ) . ')';
		}
		sort( $names );
		echo implode( ', ', $names );`,
	] ).trim();
}

/**
 * The names next to a list's checkboxes, as shown.
 *
 * @param {import('@playwright/test').Locator} list The list.
 * @return {Promise<string[]>} Names.
 */
async function shownNames( list ) {
	const names = await list.locator( 'label:visible' ).allInnerTexts();
	return names.map( ( name ) => name.trim() ).sort();
}

/**
 * Expects a list for a German post: the seed's German categories, the
 * English "Uncategorized" WordPress gave the post, and no other English one.
 *
 * @param {import('@playwright/test').Locator} list The list.
 */
async function expectGermanCategories( list ) {
	await expect( list.getByLabel( 'Garten' ) ).toBeVisible();
	const names = await shownNames( list );
	expect( names ).toEqual(
		expect.arrayContaining( [
			'Backen',
			'Bokashi',
			'Einmachen',
			'Garten',
			'Uncategorized',
		] )
	);
	expect( names ).not.toContain( 'Garden' );
	// English and German each have one of this name.
	expect( names.filter( ( name ) => name === 'Bokashi' ) ).toHaveLength( 1 );
}

/**
 * A panel of the block editor's document sidebar, open.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          title Its title.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function openPanel( page, title ) {
	const toggle = page.getByRole( 'button', { name: title, exact: true } );
	const panel = page.locator( '.components-panel__body', { has: toggle } );
	await expect( panel ).toBeVisible( { timeout: 60_000 } );
	if (
		( await panel
			.getByRole( 'button', { name: title, exact: true } )
			.getAttribute( 'aria-expanded' ) ) !== 'true'
	) {
		await panel.getByRole( 'button', { name: title, exact: true } ).click();
	}
	return panel;
}

/**
 * Saves the post in the block editor.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function save( page ) {
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect(
		page.locator( '.components-snackbar', { hasText: 'updated' } ).first()
	).toBeVisible( { timeout: 60_000 } );
}

test( 'a German post is offered and given German categories and tags in the block editor', async ( {
	page,
} ) => {
	const post = newPost( 'de', 'Tomaten giessen' );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);

	const categories = await openPanel( page, 'Categories' );
	await expectGermanCategories( categories.getByRole( 'group' ) );
	await expect( categories.getByLabel( 'Uncategorized' ) ).toBeChecked();
	await categories.getByLabel( 'Uncategorized' ).uncheck();
	await categories.getByLabel( 'Garten' ).check();

	// "Preserving" is an English category; a German one of that name is made.
	await categories.getByRole( 'button', { name: 'Add Category' } ).click();
	await categories.getByLabel( 'New Category Name' ).fill( 'Preserving' );
	await categories
		.getByRole( 'button', { name: 'Add Category' } )
		.last()
		.click();
	await expect( categories.getByLabel( 'Preserving' ) ).toBeChecked();

	// Tags: suggestions are German, and "Beds", an English tag, is made in German.
	const tags = await openPanel( page, 'Tags' );
	const field = tags.getByRole( 'combobox' );
	await field.fill( 'Bee' );
	await expect( tags.getByRole( 'option', { name: 'Beete' } ) ).toBeVisible();
	await field.fill( 'Bed' );
	await page.waitForTimeout( 2_000 );
	await expect( tags.getByRole( 'option' ) ).toHaveCount( 0 );
	const made = page.waitForResponse(
		( response ) =>
			response.request().method() === 'POST' &&
			response.url().includes( '/wp/v2/tags' )
	);
	await field.fill( 'Beds' );
	await field.press( 'Enter' );
	expect( ( await made ).status() ).toBe( 201 );
	await expect(
		tags.locator( '.components-form-token-field__token', {
			hasText: 'Beds',
		} )
	).toBeVisible();
	await save( page );

	expect( termsOf( post, 'category' ) ).toBe(
		'Garten (de), Preserving (de)'
	);
	expect( termsOf( post, 'post_tag' ) ).toBe( 'Beds (de)' );
} );

test( 'the lists follow the post to another language', async ( { page } ) => {
	const post = newPost( 'en', 'Mulching the beds' );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);
	const categories = await openPanel( page, 'Categories' );
	await expect( categories.getByLabel( 'Garden' ) ).toBeVisible();
	await expect( categories.getByLabel( 'Garten' ) ).toHaveCount( 0 );

	const panel = page.locator( '.sitechorus-editor-panel' );
	await panel.getByRole( 'button', { name: /^Change/ } ).click();
	await panel.getByLabel( 'Language', { exact: true } ).selectOption( 'de' );
	await panel.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( categories.getByLabel( 'Garten' ) ).toBeVisible();
	await expect( categories.getByLabel( 'Garden' ) ).toHaveCount( 0 );

	// WordPress's default category gives way to the first German one.
	await expect( categories.getByLabel( 'Uncategorized' ) ).toBeChecked();
	await categories.getByLabel( 'Garten' ).check();
	await save( page );
	await expect( categories.getByLabel( 'Uncategorized' ) ).toHaveCount( 0 );
	await expect( categories.getByLabel( 'Garten' ) ).toBeChecked();
	expect( termsOf( post, 'category' ) ).toBe( 'Garten (de)' );
} );

test( "the classic editor's boxes are in the post's language", async ( {
	page,
} ) => {
	const post = newPost( 'de', 'Kompost ansetzen' );
	editorScenario( 'block', 'classic', post );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);

	const list = page.locator( '#categorychecklist' );
	await expectGermanCategories( list );
	await list.getByLabel( 'Uncategorized' ).uncheck();
	await list.getByLabel( 'Garten' ).check();

	await page.locator( '#category-add-toggle' ).click();
	await page.locator( '#newcategory' ).fill( 'Baking' );
	await page.locator( '#category-add-submit' ).click();
	await expect( list.getByLabel( 'Baking' ) ).toBeChecked();
	const parents = page.locator( '#newcategory_parent' );
	await expect( parents ).toContainText( 'Baking' );
	await expect( parents ).toContainText( 'Garten' );
	await expect( parents ).not.toContainText( 'Garden' );

	const field = page.locator( '#new-tag-post_tag' );
	await field.pressSequentially( 'Bee' );
	await expect( page.locator( '.ui-autocomplete li' ) ).toHaveText( [
		'Beete',
	] );
	await field.press( 'Escape' );
	await field.fill( 'Beete, Beds, Kompost' );
	await page.locator( '#post_tag .tagadd' ).click();
	await Promise.all( [
		page.waitForURL( /message=1/, { timeout: 60_000 } ),
		page.locator( '#publish' ).click(),
	] );

	expect( termsOf( post, 'category' ) ).toBe( 'Baking (de), Garten (de)' );
	expect( termsOf( post, 'post_tag' ) ).toBe(
		'Beds (de), Beete (de), Kompost (de)'
	);
} );

test( "quick edit and bulk edit show and make terms of the posts' language", async ( {
	page,
} ) => {
	const german = newPost( 'de', 'Harken und jaeten' );
	const other = newPost( 'de', 'Harken im Herbst' );
	const english = newPost( 'en', 'Harken' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( '/wp-admin/edit.php?s=Harken' ) );

	const quickEdit = async ( post ) => {
		await page.locator( `#post-${ post } .row-title` ).hover();
		await page.locator( `#post-${ post } .editinline` ).click();
		return page.locator( `#edit-${ post }` );
	};

	const row = await quickEdit( german );
	await expectGermanCategories( row.locator( '.category-checklist' ) );
	await row.getByLabel( 'Uncategorized' ).uncheck();
	await row.getByLabel( 'Garten' ).check();
	const tags = row.locator( 'textarea.tax_input_post_tag' );
	await tags.pressSequentially( 'Bee' );
	await expect( page.locator( '.ui-autocomplete li:visible' ) ).toHaveText( [
		'Beete',
	] );
	await tags.fill( 'Beds, Harken' );
	await row.locator( '.ptitle' ).click();
	await row.getByRole( 'button', { name: 'Update' } ).click();
	await expect( row ).toHaveCount( 0 );
	// The row WordPress answers with has every cell and action of the list's rows.
	const saved = page.locator( `#post-${ german }` );
	await expect( saved.locator( '.column-tags' ) ).toContainText( 'Harken' );
	await expect(
		saved.locator( '[data-sitechorus-language="de"]' )
	).toBeVisible();
	await expect(
		saved.locator( '.row-actions .sitechorus_translate' )
	).toHaveCount( 1 );
	expect( await saved.locator( ':scope > *' ).count() ).toBe(
		await page.locator( `#post-${ other } > *` ).count()
	);
	expect( termsOf( german, 'category' ) ).toBe( 'Garten (de)' );
	expect( termsOf( german, 'post_tag' ) ).toBe( 'Beds (de), Harken (de)' );

	// Bulk edit: German posts only, then with the English one.
	const bulkEdit = async ( ...posts ) => {
		for ( const post of posts ) {
			await page.locator( `#cb-select-${ post }` ).check();
		}
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		return page.locator( '#bulk-edit' );
	};
	const bulk = await bulkEdit( german, other );
	await expectGermanCategories( bulk.locator( '.category-checklist' ) );
	await bulk.getByRole( 'button', { name: 'Cancel' } ).click();
	await bulkEdit( english );
	expect(
		await shownNames( bulk.locator( '.category-checklist' ) )
	).toContain( 'Garden' );
	await bulk.locator( 'textarea.tax_input_post_tag' ).fill( 'Beds, Herbst' );
	await Promise.all( [
		page.waitForURL( /updated=3/, { timeout: 60_000 } ),
		bulk.getByRole( 'button', { name: 'Update' } ).click(),
	] );
	expect( termsOf( other, 'post_tag' ) ).toBe( 'Beds (de), Herbst (de)' );
	expect( termsOf( english, 'post_tag' ) ).toBe( 'Beds (en), Herbst (en)' );
} );
