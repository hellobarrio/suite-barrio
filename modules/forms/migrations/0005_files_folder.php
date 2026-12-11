<?php

use BarrioSuite\Database\Db;
use BarrioSuite\Folder;
use BarrioSuite\Forms\Submission\FileStore;

defined( 'ABSPATH' ) || exit;

// I file inviati passano da uploads/barrio-forms-private alla cartella con lo slug del plugin (FileStore::dir()), uno
// per uno: archivi e codice, ammessi dalle versioni prima, si eliminano con il resto della cartella vecchia. Le loro
// righe restano, e scaricarli dà File non trovato. Si guarda la lista dei rifiutati, non quella degli ammessi: qui il
// tema non è ancora caricato, e un tipo aggiunto da lui (upload_mimes) sembrerebbe non ammesso.
return static function (): void {
	global $wpdb;
	$old = wp_upload_dir( null, false )['basedir'] . '/barrio-forms-private';
	if ( ! is_dir( $old ) ) {
		return;
	}
	Folder::protect( FileStore::dir() );
	$refused = array_merge( wp_get_ext_types()['archive'], wp_get_ext_types()['code'] );
	foreach ( Db::rows( $wpdb->prepare( 'SELECT stored_path, original_name FROM %i', Db::table( 'entry_files' ) ) ) as $file ) {
		$from = "{$old}/{$file['stored_path']}";
		$to   = FileStore::dir() . "/{$file['stored_path']}";
		if ( ! is_file( $from ) || in_array( strtolower( pathinfo( (string) $file['original_name'], PATHINFO_EXTENSION ) ), $refused, true ) ) {
			continue;
		}
		if ( ! wp_mkdir_p( dirname( $to ) ) || ! rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- nella stessa cartella uploads, senza credenziali FTP.
			throw new RuntimeException( 'Could not move the uploaded files to ' . esc_html( FileStore::dir() ) . '.' );
		}
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $old, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cartelle vuote, come sopra.
		} else {
			wp_delete_file( $item->getPathname() );
		}
	}
	rmdir( $old ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
};
