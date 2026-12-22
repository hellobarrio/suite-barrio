// form.js in un browser vero, sull'HTML che stampa Render (tests/fixtures/form.html, lo tiene uguale RenderTest).
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { after, before, test } from 'node:test';

// eslint-disable-next-line import/no-extraneous-dependencies -- arriva con @wordpress/scripts.
import { chromium } from 'playwright';

const read = ( path ) =>
	readFile( new URL( `../../${ path }`, import.meta.url ), 'utf8' );
const SCRIPTS = {
	'/form.js': 'modules/forms/assets/frontend/form.js',
	'/conditions.js': 'modules/forms/assets/frontend/conditions.js',
	'/recaptcha.js': 'extensions/barrio-suite-recaptcha/recaptcha.js',
};
const IMPORTS = JSON.stringify( {
	imports: {
		'@barrio/forms': '/form.js',
		'@barrio/forms-conditions': '/conditions.js',
	},
} );
const SENT = { status: 201, json: { message: 'Thanks!', redirect: null } };

let browser, form;
before( async () => {
	form = await read( 'tests/fixtures/form.html' );
	browser = await chromium.launch( { channel: 'chrome' } );
} );
after( () => browser.close() );

/**
 * La pagina con il form. Ogni invio finisce in sent, e riceve la risposta successiva; poi sempre l'ultima.
 *
 * @param {Object[]} answers Per route.fulfill(), o una funzione che decide cosa farne.
 * @param {string}   script  In più nella pagina, dopo il form.
 */
async function open( answers = [ SENT ], script = '' ) {
	const page = await browser.newPage();
	const sent = [];
	await page.route( 'http://form.test/**', async ( route ) => {
		const { pathname } = new URL( route.request().url() );
		if ( pathname === '/send' ) {
			const fields = {};
			for ( const [ , name, value ] of route
				.request()
				.postData()
				.matchAll( /name="([^"]+)"\r\n\r\n(.*)\r\n/g ) ) {
				fields[ name ] = value;
			}
			sent.push( fields );
			const answer =
				answers[ Math.min( sent.length, answers.length ) - 1 ];
			return typeof answer === 'function'
				? answer( route )
				: route.fulfill( answer );
		}
		if ( SCRIPTS[ pathname ] ) {
			return route.fulfill( {
				contentType: 'text/javascript',
				body: await read( SCRIPTS[ pathname ] ),
			} );
		}
		return route.fulfill( {
			contentType: 'text/html',
			body: `<!doctype html><script type="importmap">${ IMPORTS }</script>${ form }<script type="module" src="/form.js"></script>${ script }`,
		} );
	} );
	await page.goto( 'http://form.test/contact/?utm=1' );
	return {
		page,
		sent,
		button: ( name ) => page.getByRole( 'button', { name } ),
		status: ( text ) =>
			page.locator( 'div.barrio-form__message', { hasText: text } ),
		focused: () =>
			page.evaluate( () => {
				const { name, textContent } = document.activeElement;
				return name || textContent;
			} ),
	};
}

async function fill( { page, button }, type = 'person' ) {
	await page.getByLabel( type ).check();
	await button( 'Next' ).click();
	if ( type === 'company' ) {
		await page.getByLabel( 'VAT number' ).fill( '123' );
		await button( 'Next' ).click();
	}
	await page.getByLabel( 'Name' ).fill( 'Ada' );
	await page.getByLabel( 'Email' ).fill( 'ada@example.com' );
}

test( 'the steps are checked one at a time, then everything is sent once', async () => {
	const { page, sent, button, status, focused } = await open();

	await button( 'Next' ).click();
	assert.equal( await focused(), 'type' );
	await page.getByText( 'This field is required.' ).waitFor();

	await fill( { page, button }, 'company' );
	await button( 'Send it' ).dblclick();
	await status( 'Thanks!' ).waitFor();

	assert.equal( sent.length, 1 );
	const { _barrio_id: id, ...fields } = sent[ 0 ];
	assert.ok( id );
	assert.deepEqual( fields, {
		_barrio_lang: 'en',
		_barrio_version: '1',
		_barrio_js: '1',
		_barrio_url: 'http://form.test/contact/',
		_barrio_hp: '',
		type: 'company',
		vat: '123',
		name: 'Ada',
		email: 'ada@example.com',
	} );
} );

test( 'a step left without fields by the conditions is skipped both ways', async () => {
	const { page, button, focused } = await open();

	await page.getByLabel( 'person' ).check();
	await button( 'Next' ).click();
	assert.equal( await focused(), 'name' );
	assert.equal(
		await page.locator( '.barrio-form__progress' ).textContent(),
		'Step 3 of 3'
	);

	await button( 'Back' ).click();
	assert.equal( await focused(), 'type' );
	await page.getByLabel( 'company' ).check();
	await button( 'Next' ).click();
	assert.equal( await focused(), 'vat' );
} );

test( 'an error of the server shows next to its field, in its step', async () => {
	const opened = await open( [
		{
			status: 422,
			json: {
				code: 'barrio_invalid',
				message: 'Please correct the highlighted fields.',
				data: { status: 422, fields: { vat: 'Not a VAT number.' } },
			},
		},
		SENT,
	] );
	const { page, sent, button, status, focused } = opened;
	await fill( opened, 'company' );
	await button( 'Send it' ).click();

	await page.getByText( 'Not a VAT number.' ).waitFor();
	await status( 'Please correct the highlighted fields.' ).waitFor();
	assert.equal( await focused(), 'vat' );

	await page.getByLabel( 'VAT number' ).fill( '456' );
	await button( 'Next' ).click();
	await button( 'Send it' ).click();
	await status( 'Thanks!' ).waitFor();
	assert.equal( sent[ 1 ].vat, '456' );
} );

test( 'trying again sends the same key, until something changes', async () => {
	const lost = ( route ) => route.abort();
	const opened = await open( [ lost, lost, SENT ] );
	const { page, sent, button, status } = opened;
	await fill( opened );
	for ( const attempt of [ 1, 2 ] ) {
		await button( 'Send it' ).click();
		await status( 'could not be sent' ).waitFor();
		await page.waitForFunction(
			() => ! document.querySelector( '[aria-busy]' )
		);
		assert.equal( sent.length, attempt );
	}
	assert.equal( sent[ 0 ]._barrio_id, sent[ 1 ]._barrio_id );

	await page.getByLabel( 'Name' ).fill( 'Ada L.' );
	await button( 'Send it' ).click();
	await status( 'Thanks!' ).waitFor();
	assert.notEqual( sent[ 1 ]._barrio_id, sent[ 2 ]._barrio_id );
} );

test( 'a form changed in the meantime offers a page that is not in the cache', async () => {
	const opened = await open( [
		{
			status: 409,
			json: {
				code: 'barrio_form_outdated',
				message: 'This form has changed.',
			},
		},
	] );
	await fill( opened );
	await opened.button( 'Send it' ).click();

	const link = opened.page.getByRole( 'link', { name: 'Reload the page' } );
	assert.match(
		await link.getAttribute( 'href' ),
		/^http:\/\/form\.test\/contact\/\?utm=1&barrio=\d+$/
	);
} );

test( 'an answer that is not JSON still explains itself', async () => {
	const html = ( status ) => ( {
		status,
		contentType: 'text/html',
		body: '<h1>nginx</h1>',
	} );
	const opened = await open( [ html( 413 ), html( 502 ), html( 200 ) ] );
	await fill( opened );
	for ( const message of [
		'The file is too large.',
		'could not be sent',
		'could not be sent',
	] ) {
		await opened.button( 'Send it' ).click();
		await opened.status( message ).waitFor();
	}
	assert.equal( opened.sent.length, 3 );
} );

test( 'an extension can say why the form cannot be sent', async () => {
	const opened = await open(
		[ SENT ],
		`<script type="module">
			let blocked = true;
			window.barrioForms.beforeSubmit( async () => {
				if ( blocked ) {
					blocked = false;
					throw Object.assign( new Error( 'x' ), { barrioMessage: 'Accept the cookies.' } );
				}
				throw new Error( 'Internal detail' );
			} );
		</script>`
	);
	await fill( opened );
	await opened.button( 'Send it' ).click();
	await opened.status( 'Accept the cookies.' ).waitFor();
	await opened.button( 'Send it' ).click();
	await opened.status( 'could not be sent' ).waitFor();
	assert.equal( opened.sent.length, 0 );
} );

// Bloccato da un banner dei cookie, o a metà: enterprise.js c'è, ma non ciò che carica da gstatic.com.
test( 'a blocked reCAPTCHA says what to do', async () => {
	const recaptcha = ( google ) => `<script>
		window.barrioRecaptcha = { siteKey: 'key', action: 'form', blocked: 'Accept the cookies.' };
		${ google }
	</script><script type="module" src="/recaptcha.js"></script>`;
	const half = 'window.grecaptcha = { enterprise: { ready() {} } };';
	for ( const google of [ '', half ] ) {
		const opened = await open( [ SENT ], recaptcha( google ) );
		await opened.page.clock.install();
		await fill( opened );
		await opened.button( 'Send it' ).click();
		if ( google ) {
			await opened.status( 'Sending' ).waitFor();
			await opened.page.clock.fastForward( 10000 );
		}
		await opened.status( 'Accept the cookies.' ).waitFor();
		assert.equal( opened.sent.length, 0 );
	}

	const opened = await open(
		[ SENT ],
		recaptcha(
			"window.grecaptcha = { enterprise: { ready: ( fn ) => fn(), execute: async () => 'token' } };"
		)
	);
	await fill( opened );
	await opened.button( 'Send it' ).click();
	await opened.status( 'Thanks!' ).waitFor();
	assert.equal( opened.sent[ 0 ]._barrio_recaptcha, 'token' );
} );

// L'invio vero aprirebbe la risposta JSON della REST al posto della pagina.
test( 'until the script runs the form cannot be sent', async () => {
	const page = await browser.newPage();
	await page.route( 'http://form.test/**', ( route ) =>
		route.request().url().endsWith( '.js' )
			? route.abort()
			: route.fulfill( { contentType: 'text/html', body: form } )
	);
	await page.goto( 'http://form.test/contact/' );
	await page.evaluate( () => {
		document
			.querySelectorAll( '[data-barrio-step]' )
			.forEach( ( step ) => ( step.hidden = false ) );
	} );
	await page.getByLabel( 'person' ).check();
	await page.getByLabel( 'Name' ).fill( 'Ada' );
	await page.getByLabel( 'Email' ).fill( 'ada@example.com' );
	await page.getByLabel( 'Email' ).press( 'Enter' );
	assert.ok(
		await page.getByRole( 'button', { name: 'Send it' } ).isDisabled()
	);
	assert.equal( page.url(), 'http://form.test/contact/' );
	assert.equal( await page.getByLabel( 'Name' ).inputValue(), 'Ada' );
} );
