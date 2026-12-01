import assert from 'node:assert/strict';
// eslint-disable-next-line vitest/no-import-node-test -- node --test, senza dipendenze.
import { test } from 'node:test';

import { curve, scale } from '../../modules/analytics/assets/src/scale.js';

test( 'without data the axis goes from 0 to 4', () =>
	assert.deepEqual( scale( 0 ), [ 0, 1, 2, 3, 4 ] ) );

test( 'small numbers keep whole steps', () => {
	assert.deepEqual( scale( 3 ), [ 0, 1, 2, 3, 4 ] );
	assert.deepEqual( scale( 7 ), [ 0, 2, 4, 6, 8 ] );
	assert.deepEqual( scale( 8 ), [ 0, 2, 4, 6, 8 ] );
	assert.deepEqual( scale( 9 ), [ 0, 5, 10, 15, 20 ] );
} );

test( 'the step is 1, 2 or 5 times a power of 10 and the top is never below the maximum', () => {
	for ( const max of [ 1, 12, 99, 100, 101, 1234, 5000, 98765, 1e6 + 1 ] ) {
		const ticks = scale( max );
		const step = ticks[ 1 ];
		const power = 10 ** Math.floor( Math.log10( step ) );
		assert.ok(
			[ 1, 2, 5 ].includes( step / power ),
			`${ max }: ${ step }`
		);
		assert.ok( ticks[ 4 ] >= max, `${ max }: ${ ticks }` );
	}
	assert.deepEqual( scale( 12 ), [ 0, 5, 10, 15, 20 ] );
	assert.deepEqual( scale( 800 ), [ 0, 200, 400, 600, 800 ] );
	assert.deepEqual( scale( 1234 ), [ 0, 500, 1000, 1500, 2000 ] );
} );

// I numeri di un comando del path, in coppie [ x, y ].
const pairs = ( path ) =>
	path
		.split( /[MC]/ )
		.filter( Boolean )
		.map( ( part ) =>
			part.split( ' ' ).map( ( pair ) => pair.split( ',' ).map( Number ) )
		);

test( 'the curve passes through the points and never goes beyond them', () => {
	const points = [
		[ 0, 100 ],
		[ 10, 0 ],
		[ 20, 0 ],
		[ 30, 50 ],
		[ 40, 40 ],
		[ 50, 100 ],
	];
	const segments = pairs( curve( points ) );
	assert.deepEqual( segments[ 0 ], [ points[ 0 ] ] );
	segments.slice( 1 ).forEach( ( segment, index ) => {
		const [ [ , from ], [ , to ] ] = [
			points[ index ],
			points[ index + 1 ],
		];
		assert.deepEqual( segment[ 2 ], points[ index + 1 ] );
		for ( const [ , y ] of segment ) {
			assert.ok(
				y >= Math.min( from, to ) && y <= Math.max( from, to ),
				`${ index }: ${ y }`
			);
		}
	} );
} );

test( 'two points are a straight line, one point is just a move', () => {
	assert.equal(
		curve( [
			[ 0, 0 ],
			[ 30, 30 ],
		] ),
		'M0,0C10,10 20,20 30,30'
	);
	assert.equal( curve( [ [ 5, 5 ] ] ), 'M5,5' );
} );
