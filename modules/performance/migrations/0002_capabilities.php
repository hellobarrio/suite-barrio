<?php

defined( 'ABSPATH' ) || exit;

// barrio_manage_performance ai soli amministratori, che prima erano gli unici ad aprire la pagina: sono impostazioni
// tecniche di tutto il sito.
return static function (): void {
	get_role( 'administrator' )?->add_cap( 'barrio_manage_performance' );
};
