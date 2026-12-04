import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { links } from '../../modules/agents/assets/src/links.js';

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
