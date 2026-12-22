import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { outside } from '../../modules/chatbot/assets/frontend/chatbot.js';

const node = ( name, children = [] ) => {
	const el = { name, children };
	children.forEach( ( child ) => ( child.parentElement = el ) );
	return el;
};

test( 'on a phone everything but the open panel and what contains it stays out of the keyboard', () => {
	const panel = node( 'panel', [ node( 'field' ) ] );
	node( 'html', [
		node( 'head' ),
		node( 'body', [
			node( 'header' ),
			node( 'main', [ node( 'link' ) ] ),
			node( 'chatbot', [ node( 'toggle' ), panel ] ),
		] ),
	] );
	assert.deepEqual(
		outside( panel ).map( ( { name } ) => name ),
		[ 'toggle', 'header', 'main', 'head' ]
	);
} );
