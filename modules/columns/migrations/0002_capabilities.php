<?php

defined( 'ABSPATH' ) || exit;

// barrio_manage_columns a chi modifica i contenuti degli altri (gli editor, come Riordina), anche nei ruoli di altri
// plugin: le colonne scelte valgono per tutti.
return static function (): void {
	foreach ( wp_roles()->role_objects as $role ) {
		if ( $role->has_cap( 'edit_others_posts' ) ) {
			$role->add_cap( 'barrio_manage_columns' );
		}
	}
};
