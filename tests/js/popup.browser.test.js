// popup.js e popup.css nel browser: ciò che node --test non vede (focus, <dialog>, tempi). Con Chrome installato, senza
// WordPress: la pagina è finta, l'HTML del popup è quello di Module::html().
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { after, before, test } from 'node:test';

// eslint-disable-next-line import/no-extraneous-dependencies -- lo installa @wordpress/scripts.
import { chromium } from 'playwright';

const SITE = 'http://popup.test';
const asset = ( name ) =>
	readFile(
		new URL(
			`../../modules/popups/assets/frontend/${ name }`,
			import.meta.url
		),
		'utf8'
	);
const html = ( text, days = 7 ) => `<!doctype html>
<html lang="it"><head><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/popup.css"></head>
<body><a id="first" href="/altra">Primo link</a>
<form><textarea id="comment"></textarea></form><p style="height:3000px">Pagina</p><button id="last">Ultimo</button>
<dialog id="barrio-popup-1" class="barrio-popup" data-barrio-popup-rules='{"key":"barrio_popups_1","end":null,"days":${ days }}' aria-labelledby="barrio-popup-1-title"><div class="barrio-popup__box"><button type="button" class="barrio-popup__close" aria-label="Close"></button><div class="barrio-popup__body"><h2 id="barrio-popup-1-title" class="barrio-popup__title">Titolo</h2><div class="barrio-popup__content">${ text }</div></div></div></dialog>
<script type="module" src="/popup.js"></script></body></html>`;

let browser;
before( async () => {
	browser = await chromium.launch( { channel: 'chrome' } );
} );
after( () => browser.close() );

// Il tempo della pagina è fermo: lo muove page.clock.
async function visit( { text = '<p>Testo</p>', init, ...options } = {} ) {
	const context = await browser.newContext( {
		reducedMotion: 'reduce',
		...options,
	} );
	const page = await context.newPage();
	const files = {
		'/': [ 'text/html', html( text ) ],
		'/popup.js': [ 'text/javascript', await asset( 'popup.js' ) ],
		'/popup.css': [ 'text/css', await asset( 'popup.css' ) ],
	};
	await page.route( `${ SITE }/**`, ( route ) => {
		const [ contentType, body ] =
			files[ new URL( route.request().url() ).pathname ];
		return route.fulfill( { contentType, body } );
	} );
	await page.clock.install();
	if ( init ) {
		await page.addInitScript( init );
	}
	await page.goto( SITE );
	return page;
}

const isOpen = ( page ) =>
	page.evaluate( () => document.querySelector( 'dialog' ).open );
const focused = ( page ) => page.evaluate( () => document.activeElement.id );
const closedAt = ( page ) =>
	page.evaluate( () => window.localStorage.getItem( 'barrio_popups_1' ) );

test( 'it waits for who is writing in a field', async () => {
	const page = await visit();
	await page.locator( '#comment' ).focus();
	await page.clock.runFor( 1900 );
	await page.keyboard.type( 'Ciao ' );
	await page.clock.runFor( 5000 );
	assert.equal( await isOpen( page ), false );
	await page.keyboard.type( 'a tutti' );
	assert.equal(
		await page.locator( '#comment' ).inputValue(),
		'Ciao a tutti'
	);
	assert.equal( await closedAt( page ), null );

	await page.evaluate( () => document.activeElement.blur() );
	await page.clock.runFor( 2000 );
	assert.equal( await isOpen( page ), true );
} );

test( 'on a prerendered page the 2 seconds start when it is shown', async () => {
	const page = await visit( {
		init: () => {
			window.prerendering = true;
			Object.defineProperty( document, 'prerendering', {
				get: () => window.prerendering,
			} );
		},
	} );
	await page.clock.runFor( 10000 );
	assert.equal( await isOpen( page ), false );

	await page.evaluate( () => {
		window.prerendering = false;
		document.dispatchEvent( new Event( 'prerenderingchange' ) );
	} );
	await page.clock.runFor( 1900 );
	assert.equal( await isOpen( page ), false );
	await page.clock.runFor( 200 );
	assert.equal( await isOpen( page ), true );
} );

test( 'the message after a form stays until the visitor closes it', async () => {
	const page = await visit();
	await page.clock.runFor( 2000 );
	await page.evaluate( () =>
		document
			.querySelector( '.barrio-popup__content' )
			.dispatchEvent( new Event( 'barrio:success', { bubbles: true } ) )
	);
	await page.clock.runFor( 60000 );
	assert.equal( await isOpen( page ), true );
	await page.locator( '.barrio-popup__close' ).click();
	assert.equal( await isOpen( page ), false );
	assert.equal( await closedAt( page ), 'Infinity' );
} );

test( 'closed with Esc, Tab goes to the first link of the page', async () => {
	const page = await visit();
	await page.clock.runFor( 2000 );
	// Prima di Esc: dopo, la chiusura potrebbe essere già passata.
	await page.evaluate( () => {
		window.popupClosed = new Promise( ( done ) =>
			document
				.querySelector( 'dialog' )
				.addEventListener( 'close', () => done() )
		);
	} );
	await page.keyboard.press( 'Escape' );
	await page.evaluate( () => window.popupClosed );
	assert.equal( await isOpen( page ), false );
	await page.keyboard.press( 'Tab' );
	assert.equal( await focused( page ), 'first' );
	assert.equal(
		await page.evaluate( () => document.body.hasAttribute( 'tabindex' ) ),
		false
	);
} );

test( 'on a phone the close button stays in view in a long popup', async () => {
	const page = await visit( {
		text: '<p>Un testo lungo.</p>'.repeat( 60 ),
		viewport: { width: 360, height: 640 },
	} );
	await page.clock.runFor( 2000 );
	const close = page.locator( '.barrio-popup__close' );
	const start = await close.boundingBox();
	const title = await page.locator( '.barrio-popup__title' ).boundingBox();
	assert.ok( title.y < start.y + start.height, 'It takes no space.' );
	await page.evaluate( () => {
		const dialog = document.querySelector( 'dialog' );
		dialog.scrollTo( 0, dialog.scrollHeight );
	} );
	assert.deepEqual( await close.boundingBox(), start );
	await close.click();
	assert.equal( await isOpen( page ), false );
} );
