<?php

defined( 'ABSPATH' ) || exit;

// barrio_generate_alt a chi poteva già generare: chi carica i media, anche nei ruoli di altri plugin.
return static function (): void {
	foreach ( wp_roles()->role_objects as $role ) {
		if ( $role->has_cap( 'upload_files' ) ) {
			$role->add_cap( 'barrio_generate_alt' );
		}
	}
	// Dalla 1.0.0, per la 0002: qui il modulo è nuovo (anche su chi viene dalla 0.1.0, che non lo aveva), e le immagini
	// dei contenuti restano come sono. In autoload: la legge il sito.
	add_option( 'barrio_alt', [ 'in_content' => false ], '', true );
};
