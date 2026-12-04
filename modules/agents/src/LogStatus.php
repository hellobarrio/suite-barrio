<?php

namespace BarrioSuite\Agents;

// Stessi valori del CHECK bal_status_chk: lo verifica SchemaTest.
enum LogStatus: string {
	case Ok     = 'ok';
	case Error  = 'error';
	case Denied = 'denied';

	// Negata se la rotta del modulo ha risposto 401 o 403.
	public static function of( mixed $result ): self {
		if ( ! is_wp_error( $result ) ) {
			return self::Ok;
		}
		return in_array( ( (array) $result->get_error_data() )['status'] ?? 0, [ 401, 403 ], true ) ? self::Denied : self::Error;
	}
}
