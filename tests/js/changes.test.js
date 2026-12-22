import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { changes, merge } from '../../assets/src/admin/changes.js';

test( 'only what changed is sent', () => {
	const saved = { forms: true, popups: true, banners: true };
	assert.deepEqual( changes( { ...saved, banners: false }, saved ), {
		banners: false,
	} );
	assert.deepEqual( changes( { ...saved }, saved ), {} );
	assert.deepEqual(
		changes(
			{ phone: '', offices: [ { name: 'Milan' } ] },
			{ phone: '', offices: [] }
		),
		{ offices: [ { name: 'Milan' } ] }
	);
} );

test( 'after a save the page shows what the server returned', () => {
	const sent = { name: ' Mario ', phone: '' };
	const saved = { name: 'Mario', phone: '02 123' };
	assert.equal( merge( { ...sent }, sent, saved ), saved );
	assert.equal( merge( 'key', 'key', '' ), '' );
} );

test( 'what is typed during a save stays, with the rest from the server', () => {
	const sent = { name: ' Mario ', phone: '', vat_id: '' };
	const saved = { name: 'Mario', phone: '02 123', vat_id: '' };
	assert.deepEqual( merge( { ...sent, vat_id: 'IT1' }, sent, saved ), {
		name: 'Mario',
		phone: '02 123',
		vat_id: 'IT1',
	} );
	assert.equal( merge( false, true, true ), false );
	assert.deepEqual( merge( [ 'read', 'edit' ], [ 'read' ], [ 'read' ] ), [
		'read',
		'edit',
	] );
} );

test( 'a new item takes the id of the server while it is being changed', () => {
	const sent = { title: 'Sale' };
	assert.deepEqual(
		merge( { title: 'Summer sale' }, sent, { id: 7, title: 'Sale' } ),
		{ id: 7, title: 'Summer sale' }
	);
} );
