<?php

defined( 'ABSPATH' ) || exit;

// Ai soli amministratori. La scheda Ruoli li dà ad altri ruoli.
return static function (): void {
	$role = get_role( 'administrator' );
	$role?->add_cap( 'barrio_manage_agents' );
	$role?->add_cap( 'barrio_use_chat' );
};
