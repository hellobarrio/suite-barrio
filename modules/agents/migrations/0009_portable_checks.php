<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I CHECK con REGEXP rifatti con REGEXP_INSTR: MySQL salva REGEXP come regexp_like(), che MariaDB non ha, e il dump di
// un sito su MySQL (un backup, Duplicator) non si importava su MariaDB. REGEXP_INSTR c'è in tutti e due.
return static function (): void {
	foreach ( [
		'agents_log'        => [ 'bal_ability_chk' => "REGEXP_INSTR(ability, '^[a-z0-9-]+/[a-z0-9-]+$') > 0" ],
		'agents_embeddings' => [ 'bae_model_chk' => "REGEXP_INSTR(model, '^[a-z0-9][a-z0-9.-]*$') > 0" ],
	] as $table => $checks ) {
		Db::recheck( $table, $checks );
	}
};
