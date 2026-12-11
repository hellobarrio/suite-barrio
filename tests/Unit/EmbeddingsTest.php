<?php

namespace BarrioSuite\Tests\Unit;

use BarrioSuite\Agents\Embeddings;
use PHPUnit\Framework\TestCase;

final class EmbeddingsTest extends TestCase {

	/** @return array<string, array{string, bool}> */
	public static function messages(): array {
		return [
			'three words'                 => [ 'come mi chiamo?', false ],
			'digits are words'            => [ 'Ho 3 gatti', false ],
			'one word'                    => [ 'pubblicalo', true ],
			'two words'                   => [ 'va bene', true ],
			'a photo without its caption' => [ 'File allegati', true ],
			'emoji are not words'         => [ 'Ok 👍 🙂', true ],
			'nothing'                     => [ '', true ],
		];
	}

	/** @dataProvider messages */
	public function test_a_message_under_3_words_is_short( string $text, bool $short ): void {
		$this->assertSame( $short, Embeddings::short( $text ) );
	}

	public function test_a_vector_is_768_bytes_of_int8_normalized_times_127(): void {
		$values = self::random( 1 );
		$norm   = sqrt( array_sum( array_map( static fn( float $value ): float => $value * $value, $values ) ) );

		$vector = Embeddings::int8( array_map( static fn( float $value ): float => $value * 3, $values ) );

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
		$int8  = array_map( static fn( array $document ): float => self::dot( (array) unpack( 'c*', Embeddings::int8( $query ) ), (array) unpack( 'c*', Embeddings::int8( $document ) ) ) / 127 ** 2, $documents );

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
