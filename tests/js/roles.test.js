import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { levelOf, withLevel } from '../../assets/src/general/levels.js';

// Come Roles::levels() per un tipo con i permessi propri, libro.
const levels = {
	write: [ 'edit_libros', 'delete_libros' ],
	own: [
		'edit_libros',
		'delete_libros',
		'publish_libros',
		'edit_published_libros',
		'delete_published_libros',
	],
	all: [
		'edit_libros',
		'delete_libros',
		'publish_libros',
		'edit_published_libros',
		'delete_published_libros',
		'edit_others_libros',
		'delete_others_libros',
		'read_private_libros',
		'edit_private_libros',
		'delete_private_libros',
	],
};

test( 'the level of a role, custom when it matches none', () => {
	assert.equal( levelOf( levels, [ 'upload_files' ] ), 'none' );
	assert.equal(
		levelOf( levels, [ 'delete_libros', 'edit_libros' ] ),
		'write'
	);
	assert.equal( levelOf( levels, [ ...levels.own, 'edit_posts' ] ), 'own' );
	assert.equal( levelOf( levels, levels.all ), 'all' );
	assert.equal( levelOf( levels, [ 'edit_libros' ] ), 'custom' );
	assert.equal(
		levelOf( levels, [ ...levels.write, 'edit_others_libros' ] ),
		'custom'
	);
} );

test( 'a level replaces only the caps of its type', () => {
	const caps = [ 'edit_posts', 'edit_libros', 'edit_others_libros' ];
	assert.deepEqual( withLevel( levels, caps, 'own' ), [
		'delete_libros',
		'delete_published_libros',
		'edit_libros',
		'edit_posts',
		'edit_published_libros',
		'publish_libros',
	] );
	assert.deepEqual( withLevel( levels, caps, 'none' ), [ 'edit_posts' ] );
} );
