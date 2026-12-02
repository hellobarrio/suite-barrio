<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Columns\ColumnRepository;
use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Format;
use BarrioSuite\Columns\Module;
use RuntimeException;
use WP_Error;
use WP_UnitTestCase;

// Le regole delle colonne che il database non sa dire, garantite da ColumnRepository. I vincoli sono in SchemaTest.
final class ColumnsTest extends WP_UnitTestCase {

	public function test_a_list_is_saved_in_order_with_its_removed_columns(): void {
		$this->assertTrue(
			ColumnRepository::save(
				'post/post',
				[
					[
						'key'   => 'barrio_id',
						'label' => ' # ',
					],
					[
						'key'   => 'title',
						'label' => '',
					],
					[
						'meta'   => '_price',
						'format' => Format::Number,
						'label'  => '<b>Prezzo</b>',
					],
					[
						'meta'    => 'data_dell’evento',
						'format'  => Format::Date,
						'storage' => DateStorage::Compact,
					],
				],
				[ 'comments', 'author' ]
			)
		);

		$this->assertSame(
			[
				'shown'   => [
					$this->column( 'barrio_id', '#' ),
					$this->column( 'title' ),
					$this->column( 'barrio_meta_' . md5( '_price' ), 'Prezzo', '_price', Format::Number ),
					// La chiave di PHP è quella del CHECK, MD5 di MySQL, anche fuori dall'ASCII.
					$this->column( 'barrio_meta_' . md5( 'data_dell’evento' ), null, 'data_dell’evento', Format::Date, DateStorage::Compact ),
				],
				'removed' => [ 'author', 'comments' ],
			],
			ColumnRepository::get( 'post/post' )
		);
	}

	public function test_saving_replaces_the_whole_list_and_only_that(): void {
		ColumnRepository::save( 'post/post', [ [ 'key' => 'title' ], [ 'key' => 'date' ] ], [ 'author' ] );
		ColumnRepository::save( 'post/page', [ [ 'key' => 'title' ] ], [] );

		ColumnRepository::save( 'post/post', [ [ 'key' => 'author' ], [ 'key' => 'title' ] ], [] );

		$this->assertSame(
			[
				'shown'   => [ $this->column( 'author' ), $this->column( 'title' ) ],
				'removed' => [],
			],
			ColumnRepository::get( 'post/post' )
		);
		$this->assertCount( 1, ColumnRepository::get( 'post/page' )['shown'] );
	}

	public function test_a_list_never_saved_is_the_one_of_wordpress(): void {
		ColumnRepository::save( 'post/post', [ [ 'key' => 'title' ] ], [] );

		ColumnRepository::delete( 'post/post' );

		$this->assertSame(
			[
				'shown'   => [],
				'removed' => [],
			],
			ColumnRepository::get( 'post/post' )
		);
	}

	public function test_the_main_column_is_always_there(): void {
		// La principale è title, o quella che dice la lista (name nei prodotti di WooCommerce).
		$lists = [
			'post/page'    => 'title',
			'post/product' => 'name',
		];
		foreach ( $lists as $list => $main ) {
			ColumnRepository::save( $list, [ [ 'key' => $main ] ], [], $main );

			$missing = ColumnRepository::save( $list, [ [ 'key' => 'date' ] ], [], $main );
			$removed = ColumnRepository::save( $list, [ [ 'key' => 'date' ] ], [ $main ], $main );

			$this->assertInstanceOf( WP_Error::class, $missing );
			$this->assertSame( 'barrio_columns_main', $missing->get_error_code() );
			$this->assertInstanceOf( WP_Error::class, $removed );
			$this->assertSame( [ $this->column( $main ) ], ColumnRepository::get( $list )['shown'], $list );
		}
	}

	public function test_a_save_the_database_refuses_leaves_the_list_as_it_was(): void {
		global $wpdb;
		$wpdb->suppress_errors();
		ColumnRepository::save( 'post/post', [ [ 'key' => 'title' ] ], [ 'author' ] );
		$too_many  = array_map( static fn( int $i ): array => [ 'key' => "column_{$i}" ], range( 1, 30 ) );
		$same_meta = [
			'meta'   => '_price',
			'format' => Format::Number,
		];

		foreach ( [ [ [ 'key' => 'title' ], ...$too_many ], [ [ 'key' => 'title' ], $same_meta, $same_meta ] ] as $shown ) {
			try {
				ColumnRepository::save( 'post/post', $shown, [] );
				$this->fail( 'The database accepted the list.' );
			} catch ( RuntimeException ) {
				$this->assertSame(
					[
						'shown'   => [ $this->column( 'title' ) ],
						'removed' => [ 'author' ],
					],
					ColumnRepository::get( 'post/post' )
				);
			}
		}
	}

	public function test_counts_the_shown_columns_of_every_saved_list(): void {
		ColumnRepository::save( 'post/post', [ [ 'key' => 'title' ], [ 'key' => 'date' ] ], [ 'author' ] );
		ColumnRepository::save( 'post/page', [ [ 'key' => 'title' ] ], [] );

		$this->assertSame(
			[
				'post/page' => 1,
				'post/post' => 2,
			],
			ColumnRepository::counts()
		);
	}

	public function test_editors_choose_the_columns(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( Module::CAP ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( Module::CAP ) );
		$this->assertFalse( get_role( 'author' )->has_cap( Module::CAP ) );
	}

	/** @return array{key: string, label: string|null, meta: string|null, format: Format|null, storage: DateStorage|null} */
	private function column( string $key, ?string $label = null, ?string $meta = null, ?Format $format = null, ?DateStorage $storage = null ): array {
		return [
			'key'     => $key,
			'label'   => $label,
			'meta'    => $meta,
			'format'  => $format,
			'storage' => $storage,
		];
	}
}
