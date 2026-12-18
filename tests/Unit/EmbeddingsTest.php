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
}
