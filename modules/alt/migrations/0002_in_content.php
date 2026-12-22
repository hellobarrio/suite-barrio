<?php

defined( 'ABSPATH' ) || exit;

// Il testo della libreria nelle immagini dei contenuti senza alt è diventato una scelta: resta acceso dove il modulo
// c'era già, cioè dove la 0001 di prima della 1.0.0 non ha scritto in_content.
return static function (): void {
	update_option( 'barrio_alt', (array) get_option( 'barrio_alt', [] ) + [ 'in_content' => true ], true );
};
