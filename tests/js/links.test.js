import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { claudeCode, links } from '../../modules/agents/assets/src/links.js';

const SITE = 'https://example.com';

test( 'solo gli indirizzi di questo sito diventano link, senza la punteggiatura in fondo', () => {
	assert.deepEqual(
		links(
			'Fatto: https://example.com/wp-admin/post.php?post=5&action=edit. Fonte (https://altro.example/pagina).',
			SITE
		),
		[
			'Fatto: ',
			{
				href: 'https://example.com/wp-admin/post.php?post=5&action=edit',
			},
			'.',
			' Fonte (',
			'https://altro.example/pagina).',
		]
	);
} );

test( 'un indirizzo che solo comincia come questo sito resta testo', () => {
	for ( const address of [
		'https://example.com.altro.example/',
		'https://example.com@altro.example/',
		'http://example.com/',
		'https://',
	] ) {
		assert.deepEqual( links( address, SITE ), [ address ] );
	}
} );

test( 'senza indirizzi il testo resta com è', () => {
	assert.deepEqual( links( 'Ciao.\nA dopo', SITE ), [ 'Ciao.\nA dopo' ] );
} );

test( 'il comando di Claude Code dà a ogni sito un nome del server suo', () => {
	const name = ( url ) => claudeCode( url ).split( ' ' )[ 5 ];
	assert.equal(
		name( 'https://www.example.org/wp-json/barrio/mcp' ),
		'barrio-example-org'
	);
	assert.equal(
		name( 'http://localhost:8889/wp-json/barrio/mcp' ),
		'barrio-localhost-8889'
	);
	assert.equal(
		name( 'https://example.com/sito2/wp-json/barrio/mcp' ),
		'barrio-example-com-sito2'
	);
	assert.equal(
		name( 'https://example.com/?rest_route=/barrio/mcp' ),
		'barrio-example-com'
	);
} );
