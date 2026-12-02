<?php

use BarrioSuite\Forms\Submission\FileStore;

defined( 'ABSPATH' ) || exit;

// I file inviati passano da uploads/barrio-forms-private alla cartella con lo slug del plugin (FileStore::dir()).
return static function (): void {
	$old = wp_upload_dir( null, false )['basedir'] . '/barrio-forms-private';
	if ( ! is_dir( $old ) || file_exists( FileStore::dir() ) ) {
		return;
	}
	if ( ! wp_mkdir_p( dirname( FileStore::dir() ) ) || ! rename( $old, FileStore::dir() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- nella stessa cartella uploads, senza credenziali FTP.
		throw new RuntimeException( 'Could not move the uploaded files to ' . esc_html( FileStore::dir() ) . '.' );
	}
};
