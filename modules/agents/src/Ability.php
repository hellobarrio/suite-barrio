<?php

namespace BarrioSuite\Agents;

use WP_Ability;

// Lo schema di input si legge dalle rotte REST quando serve, non alla registrazione: le abilità possono nascere dentro
// rest_api_init, prima che ci siano tutte le rotte (quelle di wp/v2 arrivano con la priorità 99).
final class Ability extends WP_Ability {

	/** @var array<string, mixed> La riga di Abilities::rows(). */
	protected $row = [];

	/** @var array<int, array<string, mixed>> Per utente: i tipi di contenuto sono quelli che modifica. */
	private array $schemas = [];

	/** @return array<string, mixed> */
	public function get_input_schema(): array {
		$user = get_current_user_id();
		if ( isset( $this->schemas[ $user ] ) ) {
			return $this->schemas[ $user ];
		}
		/** @phpstan-ignore argument.type (la riga arriva da Abilities::rows()) */
		$schema = Abilities::input( $this->row );
		if ( ! doing_action( 'rest_api_init' ) && ! doing_action( 'init' ) ) {
			$this->schemas[ $user ] = $schema;
		}
		return $schema;
	}
}
