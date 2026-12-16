import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { crumbs } from '../../assets/src/admin/trail.js';

const home = { label: 'Barrio Suite', href: 'admin.php?page=barrio' };

test( 'a page is the last crumb, without a link', () => {
	assert.deepEqual( crumbs( 'barrio-forms', 'Form' ), [
		home,
		{ label: 'Form' },
	] );
} );

test( 'every level before the last one links to its place', () => {
	const tab = { label: 'Ruoli', href: '?page=barrio-settings&tab=roles' };
	assert.deepEqual(
		crumbs( 'barrio-settings', 'Impostazioni', {
			tab,
			item: { label: 'Editore' },
		} ),
		[
			home,
			{ label: 'Impostazioni', href: 'admin.php?page=barrio-settings' },
			tab,
			{ label: 'Editore' },
		]
	);
	assert.deepEqual(
		crumbs( 'barrio-settings', 'Impostazioni', { tab } ).at( -1 ),
		{ label: 'Ruoli' }
	);
} );

test( 'an item in the first tab follows the page', () => {
	assert.deepEqual(
		crumbs( 'barrio-forms', 'Form', {
			item: { label: 'Contatti', href: 'ignored' },
		} ).map( ( crumb ) => crumb.label ),
		[ 'Barrio Suite', 'Form', 'Contatti' ]
	);
} );
