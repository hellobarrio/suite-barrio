<?php

use BarrioSuite\Roles;

defined( 'ABSPATH' ) || exit;

// Le capability di tutti i moduli agli amministratori: fino alla 0.1.7 due richieste insieme durante le migrazioni ne
// perdevano alcune per sempre, e la scheda Ruoli non cambia il loro ruolo.
return static function (): void {
	$role = get_role( 'administrator' );
	foreach ( array_merge( ...array_values( Roles::modules( true ) ) ) as $cap ) {
		$role?->add_cap( $cap );
	}
};
