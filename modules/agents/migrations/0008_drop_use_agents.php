<?php

use BarrioSuite\Roles;

defined( 'ABSPATH' ) || exit;

// La 0002 della 0.1.3 la dava agli amministratori, e la card Permessi ad altri ruoli: al server MCP ora si collega ogni
// utente con i suoi permessi, e nessuno la legge più.
return static function (): void {
	Roles::remove( [ 'barrio_use_agents' ] );
};
