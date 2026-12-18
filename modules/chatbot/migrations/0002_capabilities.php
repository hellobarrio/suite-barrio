<?php

defined( 'ABSPATH' ) || exit;

// Ai soli amministratori: legge anche le conversazioni salvate. La scheda Ruoli la dà ad altri ruoli.
return static function (): void {
	get_role( 'administrator' )?->add_cap( 'barrio_manage_chatbot' );
};
