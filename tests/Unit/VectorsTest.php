<?php

namespace BarrioSuite\Tests\Unit;

use BarrioSuite\Vectors;
use PHPUnit\Framework\TestCase;

final class VectorsTest extends TestCase {

	public function test_a_text_is_cut_in_pieces_of_1000_characters_at_a_line_break_or_a_space(): void {
		$this->assertSame( [ [ 0, 4 ] ], Vectors::chunks( 'Ciao' ) );
		$this->assertSame( [ [ 0, 601 ], [ 601, 800 ], [ 1401, 1000 ], [ 2401, 200 ] ], Vectors::chunks( str_repeat( 'a', 600 ) . "\n" . str_repeat( 'b ', 400 ) . str_repeat( 'c', 1200 ) ) );
		$this->assertSame( [ [ 0, 1000 ], [ 1000, 500 ] ], Vectors::chunks( str_repeat( 'è', 1500 ) ), 'In characters, not bytes.' );
		$this->assertSame( [], Vectors::chunks( '' ) );
	}

	public function test_a_vector_is_768_bytes_of_int8_normalized_times_127(): void {
		$values = self::random( 1 );
		$norm   = sqrt( array_sum( array_map( static fn( float $value ): float => $value * $value, $values ) ) );

		$vector = Vectors::int8( array_map( static fn( float $value ): float => $value * 3, $values ) );

		$this->assertSame( 768, strlen( $vector ) );
		foreach ( array_values( (array) unpack( 'c*', $vector ) ) as $i => $value ) {
			$this->assertEqualsWithDelta( $values[ $i ] / $norm * 127, $value, 0.5 );
		}
	}

	public function test_the_cosine_in_int8_is_the_float_one_and_ranks_the_same(): void {
		$query     = self::random( 2 );
		$documents = [];
		foreach ( range( 1, 10 ) as $i ) {
			$noise       = self::random( 2 + $i );
			$documents[] = array_map( static fn( float $value, float $other ): float => $value + $other * $i / 6, $query, $noise );
		}
		$float = array_map( static fn( array $document ): float => self::dot( self::unit( $query ), self::unit( $document ) ), $documents );
		$int8  = array_map( static fn( array $document ): float => Vectors::cosine( (array) unpack( 'c*', Vectors::int8( $query ) ), Vectors::int8( $document ) ), $documents );

		$this->assertEqualsWithDelta( $float, $int8, 0.01 );
		$this->assertGreaterThan( 0.9, $float[0] );
		$this->assertLessThan( 0.7, $float[9] );
		arsort( $float );
		arsort( $int8 );
		$this->assertSame( array_keys( $float ), array_keys( $int8 ) );
	}

	/** @return list<float> 768 numeri tra -1 e 1, sempre gli stessi per un seme. */
	private static function random( int $seed ): array {
		return array_map( static fn( int $i ): float => hexdec( substr( md5( "{$seed}.{$i}" ), 0, 8 ) ) / 0xFFFFFFFF * 2 - 1, range( 1, 768 ) );
	}

	/**
	 * @param array<float> $values
	 * @return array<float>
	 */
	private static function unit( array $values ): array {
		$norm = sqrt( self::dot( $values, $values ) );
		return array_map( static fn( float $value ): float => $value / $norm, $values );
	}

	/**
	 * @param array<int|float> $a
	 * @param array<int|float> $b
	 */
	private static function dot( array $a, array $b ): float {
		return (float) array_sum( array_map( static fn( int|float $x, int|float $y ): float => $x * $y, $a, $b ) );
	}
}
