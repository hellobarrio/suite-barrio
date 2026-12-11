<?php

namespace BarrioSuite\Agents;

use WP_Ability;

// Lo schema di input si legge dalle rotte REST quando serve, non alla registrazione: le abilità possono nascere dentro
// rest_api_init, prima che ci siano tutte le rotte (quelle di wp/v2 arrivano con la priorità 99).
final class Ability extends WP_Ability {

	/** @var array<string, mixed> La riga di Abilities::rows(). */
	protected $row = [];

	/** @return array<string, mixed> */
	public function get_input_schema(): array {
		if ( $this->input_schema ) {
			return $this->input_schema;
		}
		/** @phpstan-ignore argument.type (la riga arriva da Abilities::rows()) */
		$schema = Abilities::input( $this->row );
		if ( ! doing_action( 'rest_api_init' ) && ! doing_action( 'init' ) ) {
			$this->input_schema = $schema;
		}
		return $schema;
	}
}
