<?php

defined( 'ABSPATH' ) || exit;

// L'opzione vuota in autoload: la legge ogni pagina del sito per il pulsante, e una che non esiste costa una query.
return static function (): void {
	add_option( 'barrio_chatbot', [], '', true );
};
