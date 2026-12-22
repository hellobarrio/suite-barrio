// banner.js e banner.css nel browser, con Chrome installato e senza WordPress: la scritta scorre solo se non ci sta, e
// il bottone di pausa la ferma davvero (WCAG 2.2.2). L'HTML è quello di Module::html().
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { after, before, test } from 'node:test';

// eslint-disable-next-line import/no-extraneous-dependencies -- lo installa @wordpress/scripts.
import { chromium } from 'playwright';

const SITE = 'http://banner.test';
const asset = ( name ) =>
	readFile(
		new URL(
			`../../modules/banners/assets/frontend/${ name }`,
			import.meta.url
		),
		'utf8'
	);
const LONG = 'Saldi estivi fino al 50% su tutta la collezione. '.repeat( 3 );
const html = ( text ) => `<!doctype html>
<html lang="it"><head><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/banner.css"></head>
<body><section id="barrio-banner" class="barrio-banner" aria-label="Announcement"><div class="barrio-banner__body"><span class="barrio-banner__track"><span class="barrio-banner__text">${ text }</span></span></div><button type="button" class="barrio-banner__pause" aria-label="Pause" data-resume="Resume" hidden><svg viewBox="0 0 24 24" width="16" height="16"><path d="M7 5h3v14H7z"/><path d="M8 5v14l11-7z"/></svg></button></section>
<a id="skip" href="#main">Vai al contenuto</a><main id="main">Pagina</main>
<script type="module" src="/banner.js"></script></body></html>`;

let browser;
before( async () => {
	browser = await chromium.launch( { channel: 'chrome' } );
} );
after( () => browser.close() );

async function visit( text, options = {} ) {
	const context = await browser.newContext( {
		viewport: { width: 360, height: 640 },
		...options,
	} );
	const page = await context.newPage();
	const files = {
		'/': [ 'text/html', html( text ) ],
		'/banner.js': [ 'text/javascript', await asset( 'banner.js' ) ],
		'/banner.css': [ 'text/css', await asset( 'banner.css' ) ],
	};
	await page.route( `${ SITE }/**`, ( route ) => {
		const [ contentType, body ] =
			files[ new URL( route.request().url() ).pathname ];
		return route.fulfill( { contentType, body } );
	} );
	await page.goto( SITE );
	return page;
}

const moves = async ( page ) => {
	const left = () =>
		page
			.locator( '.barrio-banner__text' )
			.first()
			.evaluate( ( text ) => text.getBoundingClientRect().left );
	const start = await left();
	await page.waitForTimeout( 200 );
	return start !== ( await left() );
};
// La scritta rallenta fino a fermarsi: circa mezzo secondo.
const settles = ( page ) =>
	page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( { playbackRate } ) => 0 === playbackRate )
	);

test( 'the button stops the text until it is pressed again, also with the keyboard only', async () => {
	const page = await visit( LONG );
	const pause = page.locator( '.barrio-banner__pause' );
	await pause.waitFor();
	assert.equal( await moves( page ), true );
	assert.equal( await pause.getAttribute( 'aria-label' ), 'Pause' );

	await page.keyboard.press( 'Tab' );
	assert.equal(
		await pause.evaluate(
			( button ) => button === button.ownerDocument.activeElement
		),
		true,
		'The text without a link takes no focus.'
	);
	await page.keyboard.press( 'Space' );
	await settles( page );
	assert.equal( await pause.getAttribute( 'aria-label' ), 'Resume' );
	await page.keyboard.press( 'Tab' );
	assert.equal(
		await moves( page ),
		false,
		'Also with the focus elsewhere.'
	);

	await page.keyboard.press( 'Shift+Tab' );
	await page.keyboard.press( 'Space' );
	assert.equal( await moves( page ), true, 'At once, with the focus on it.' );
	assert.equal( await pause.getAttribute( 'aria-label' ), 'Pause' );
} );

test( 'a text that fits stays still, without the button', async () => {
	const page = await visit( 'Saldi' );
	await page.waitForTimeout( 200 );
	assert.equal( await moves( page ), false );
	assert.equal( await page.locator( '.barrio-banner__text' ).count(), 1 );
	assert.equal(
		await page.locator( '.barrio-banner__pause' ).isVisible(),
		false
	);

	await page.setViewportSize( { width: 60, height: 640 } );
	await page.locator( '.barrio-banner__pause' ).waitFor();
	assert.equal( await moves( page ), true, 'It no longer fits.' );
	await page.setViewportSize( { width: 360, height: 640 } );
	await page
		.locator( '.barrio-banner__pause' )
		.waitFor( { state: 'hidden' } );
	assert.equal( await page.locator( '.barrio-banner__text' ).count(), 1 );
} );

for ( const [ name, options ] of [
	[ 'without JavaScript', { javaScriptEnabled: false } ],
	[ 'with reduced motion', { reducedMotion: 'reduce' } ],
] ) {
	test( `${ name } a long text wraps and stays still`, async () => {
		const page = await visit( LONG, options );
		const text = await page.locator( '.barrio-banner__text' ).boundingBox();
		assert.ok( text.x >= 0 && text.x + text.width <= 360 );
		assert.ok( text.height > 40 );
		assert.equal(
			await page.locator( '.barrio-banner__pause' ).isVisible(),
			false
		);
	} );
}
