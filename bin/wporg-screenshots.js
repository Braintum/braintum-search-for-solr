/**
 * Take the WordPress.org directory screenshots from a running site.
 *
 *     BRAINTUM_SEARCH_SHOTS_URL=http://example.test \
 *     BRAINTUM_SEARCH_SHOTS_USER=admin BRAINTUM_SEARCH_SHOTS_PASS=… \
 *     node bin/wporg-screenshots.js
 *
 * The site needs Braintum Search connected and indexed, search replacement and
 * the search popup switched on, WooCommerce with products that match the query,
 * and the "Search filters" block on its search results template. Writes
 * .wordpress-org/screenshot-1.png onwards, in the order the readme's
 * == Screenshots == section captions them; keep the two in step.
 *
 * Optional environment:
 *
 * - BRAINTUM_SEARCH_SHOTS_QUERY    text typed into the popup (default "hoo")
 * - BRAINTUM_SEARCH_SHOTS_SEARCH   text for the results page (default "hoodie")
 * - BRAINTUM_SEARCH_SHOTS_SUGGEST_PATH  page whose search field shows the
 *                                  suggestion list (default "/"); pick one with
 *                                  the field near the top, so the list has room
 * - BRAINTUM_SEARCH_CHANNEL        browser channel (default "chrome"; "" for
 *                                  Playwright's own Chromium)
 *
 * The suggestion-list screenshot switches instant search to that mode through
 * the Settings screen and switches it back afterwards.
 */

/* eslint-env node */
/* eslint-disable no-console */

const path = require( 'path' );
const { chromium } = require( 'playwright' );

const BASE = ( process.env.BRAINTUM_SEARCH_SHOTS_URL || '' ).replace( /\/$/, '' );
const USER = process.env.BRAINTUM_SEARCH_SHOTS_USER || '';
const PASS = process.env.BRAINTUM_SEARCH_SHOTS_PASS || '';
const QUERY = process.env.BRAINTUM_SEARCH_SHOTS_QUERY || 'hoo';
const SEARCH = process.env.BRAINTUM_SEARCH_SHOTS_SEARCH || 'hoodie';
const SUGGEST_PATH = process.env.BRAINTUM_SEARCH_SHOTS_SUGGEST_PATH || '/';
const CHANNEL = process.env.BRAINTUM_SEARCH_CHANNEL ?? 'chrome';
const OUT = path.resolve( __dirname, '..', '.wordpress-org' );

const FRONT = { width: 1280, height: 800 };
const ADMIN = { width: 1280, height: 900 };

if ( ! BASE || ! USER || ! PASS ) {
	console.error( 'Set BRAINTUM_SEARCH_SHOTS_URL, BRAINTUM_SEARCH_SHOTS_USER and BRAINTUM_SEARCH_SHOTS_PASS.' );
	process.exit( 1 );
}

let count = 0;

/**
 * Save the next screenshot.
 *
 * @param {import('playwright').Page|import('playwright').Locator} target  What to capture.
 * @param {Object}                                                 options Screenshot options.
 */
async function save( target, options = {} ) {
	count++;
	const file = path.join( OUT, `screenshot-${ count }.png` );
	await target.screenshot( { path: file, animations: 'disabled', ...options } );
	console.log( `Wrote .wordpress-org/screenshot-${ count }.png` );
}

/**
 * The area around some elements, with a margin, inside the page.
 *
 * @param {import('playwright').Page}      page     Page.
 * @param {import('playwright').Locator[]} elements What must be inside.
 * @param {number}                         margin   Space around them, in pixels.
 */
async function around( page, elements, margin ) {
	const boxes = [];

	for ( const element of elements ) {
		boxes.push( await element.boundingBox() );
	}

	const size = await page.evaluate( () => ( { width: document.documentElement.scrollWidth, height: document.documentElement.scrollHeight } ) );
	const left = Math.max( 0, Math.min( ...boxes.map( ( b ) => b.x ) ) - margin );
	const top = Math.max( 0, Math.min( ...boxes.map( ( b ) => b.y ) ) - margin );
	const right = Math.min( size.width, Math.max( ...boxes.map( ( b ) => b.x + b.width ) ) + margin );
	const bottom = Math.min( size.height, Math.max( ...boxes.map( ( b ) => b.y + b.height ) ) + margin );

	return { x: left, y: top, width: right - left, height: bottom - top };
}

/**
 * An admin screen, cropped to the plugin's own content.
 *
 * @param {import('playwright').Page} page Signed-in page.
 * @param {string}                    slug The screen's page slug.
 */
async function admin( page, slug ) {
	await page.goto( `${ BASE }/wp-admin/admin.php?page=${ slug }` );
	// The admin bar is fixed to the top and would show above the crop.
	await page.addStyleTag( { content: '#wpadminbar { display: none !important; }' } );
	const clip = await around( page, [ page.locator( '#wpbody-content .wrap' ).first() ], 20 );
	await save( page, { fullPage: true, clip } );
}

/**
 * Switch the instant-search mode through the Settings screen.
 *
 * @param {import('playwright').Page} page Signed-in page.
 * @param {string}                    mode "modal" or "suggest".
 */
async function instantMode( page, mode ) {
	await page.goto( `${ BASE }/wp-admin/admin.php?page=braintum-search` );
	await page.check( `input[type="radio"][value="${ mode }"]` );
	await Promise.all( [ page.waitForNavigation(), page.getByRole( 'button', { name: 'Save settings' } ).click() ] );
}

/**
 * Wait until the popup has finished loading what it asked for.
 *
 * @param {import('playwright').Page} page Page with the popup open.
 */
async function settled( page ) {
	await page.waitForFunction( () => {
		const dialog = document.querySelector( '[data-braintum-search-modal]' );
		return dialog && dialog.open && ! dialog.classList.contains( 'is-loading' );
	} );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
}

/**
 * The theme's search field, expanded first if the theme collapses it.
 *
 * @param {import('playwright').Page} page Front-end page.
 * @return {Promise<import('playwright').Locator>} The field.
 */
async function themeField( page ) {
	const field = page.locator( 'input[name="s"]:not([data-braintum-search-input]):visible, input[type="search"]:not([data-braintum-search-input]):visible' ).first();

	if ( ! ( await field.count() ) ) {
		// A collapsed search block: its button only expands the field.
		await page.locator( '.wp-block-search__button' ).first().click();
		await field.waitFor();
	}

	return field;
}

/**
 * Open the popup from the theme's search box and type.
 *
 * @param {import('playwright').Page} page Front-end page.
 * @return {Promise<import('playwright').Locator>} The open dialog.
 */
async function openPopup( page ) {
	await page.goto( `${ BASE }/` );

	await ( await themeField( page ) ).click();

	const dialog = page.locator( 'dialog[open]' );
	await dialog.waitFor();
	await page.keyboard.type( QUERY, { delay: 90 } );
	await dialog.locator( '[data-braintum-search-index]' ).first().waitFor();
	await settled( page );

	return dialog;
}

( async () => {
	const browser = await chromium.launch( CHANNEL ? { channel: CHANNEL } : {} );
	const visitor = await browser.newPage( { viewport: FRONT } );
	const owner = await browser.newPage( { viewport: ADMIN } );

	await owner.goto( `${ BASE }/wp-login.php`, { waitUntil: 'networkidle' } );
	// The login screen empties the password field shortly after it loads, so
	// filling it any sooner is undone.
	await owner.waitForTimeout( 500 );
	await owner.fill( '#user_login', USER );
	await owner.fill( '#user_pass', PASS );
	await Promise.all( [ owner.waitForURL( '**/wp-admin/**' ), owner.click( '#wp-submit' ) ] );
	await instantMode( owner, 'modal' );

	// 1. The popup, All tab.
	const dialog = await openPopup( visitor );
	await save( visitor );

	// 2. One type's tab.
	await dialog.getByRole( 'tab', { name: /Products/ } ).click();
	await settled( visitor );
	await save( visitor );

	// 3. The results page with the filter panel.
	await visitor.goto( `${ BASE }/?s=${ encodeURIComponent( SEARCH ) }` );
	await save( visitor, { fullPage: true, clip: { x: 0, y: 0, width: FRONT.width, height: 1080 } } );

	// 4. The suggestion list, switched on for the shot and back afterwards.
	await instantMode( owner, 'suggest' );
	try {
		await visitor.goto( BASE + SUGGEST_PATH );
		const field = await themeField( visitor );
		await field.click();
		await visitor.keyboard.type( QUERY, { delay: 90 } );
		const list = visitor.locator( '[role="listbox"]:visible' ).first();
		await list.locator( '[role="option"]' ).first().waitFor();
		await visitor.waitForLoadState( 'networkidle' );
		await visitor.waitForTimeout( 300 );

		// Wherever the theme puts its field, with some of the page around it.
		const clip = await around( visitor, [ field, list ], 48 );
		clip.x = Math.max( 0, Math.min( clip.x, FRONT.width - 720 ) );
		clip.width = Math.max( clip.width, 720 );
		await save( visitor, { clip } );
	} finally {
		await instantMode( owner, 'modal' );
	}

	// 5–9. The admin screens.
	for ( const slug of [ 'braintum-search-dashboard', 'braintum-search', 'braintum-search-content', 'braintum-search-search', 'braintum-search-tools' ] ) {
		await admin( owner, slug );
	}

	await browser.close();
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
