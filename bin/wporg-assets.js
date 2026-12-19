/**
 * Render the WordPress.org directory artwork from the sources in
 * .wordpress-org/src, so the PNGs can be rebuilt rather than edited by hand.
 *
 *     node bin/wporg-assets.js
 *
 * Writes icon-128x128.png, icon-256x256.png, banner-772x250.png and
 * banner-1544x500.png into .wordpress-org. Uses the installed Chrome through the
 * Playwright that comes with @wordpress/scripts; set BRAINTUM_SEARCH_CHANNEL=""
 * to use Playwright's own Chromium instead.
 */

/* eslint-env node */
/* eslint-disable no-console */

const path = require( 'path' );
const { pathToFileURL } = require( 'url' );
const { chromium } = require( 'playwright' );

const DIR = path.resolve( __dirname, '..', '.wordpress-org' );
const CHANNEL = process.env.BRAINTUM_SEARCH_CHANNEL ?? 'chrome';

// Source page, its size in CSS pixels, and each PNG made from it. A scale of 2
// is the retina file, rendered at twice the density rather than resized.
const JOBS = [
	{ src: 'icon.html', width: 256, height: 256, out: [ [ 'icon-128x128.png', 0.5 ], [ 'icon-256x256.png', 1 ] ] },
	{ src: 'banner.html', width: 1544, height: 500, out: [ [ 'banner-772x250.png', 0.5 ], [ 'banner-1544x500.png', 1 ] ] },
];

( async () => {
	const browser = await chromium.launch( CHANNEL ? { channel: CHANNEL } : {} );

	for ( const job of JOBS ) {
		for ( const [ file, scale ] of job.out ) {
			const page = await browser.newPage( {
				viewport: { width: job.width, height: job.height },
				deviceScaleFactor: scale,
			} );

			await page.goto( pathToFileURL( path.join( DIR, 'src', job.src ) ).href );
			await page.evaluate( () => document.fonts.ready );
			await page.screenshot( {
				path: path.join( DIR, file ),
				omitBackground: true,
				clip: { x: 0, y: 0, width: job.width, height: job.height },
			} );
			await page.close();

			console.log( `Wrote .wordpress-org/${ file }` );
		}
	}

	await browser.close();
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
