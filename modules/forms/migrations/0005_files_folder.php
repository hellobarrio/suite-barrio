<?php

use BarrioSuite\Database\Db;
use BarrioSuite\Folder;
use BarrioSuite\Forms\Submission\FileStore;

defined( 'ABSPATH' ) || exit;

// I file inviati passano da uploads/barrio-forms-private alla cartella con lo slug del plugin (FileStore::dir()), uno
// per uno, anche archivi e codice che le versioni prima ammettevano: hanno un nome casuale senza estensione, in una
// cartella protetta. Con la cartella vecchia va via solo ciò che non è di nessuna registrazione.
return static function (): void {
	global $wpdb;
	$old = wp_upload_dir( null, false )['basedir'] . '/barrio-forms-private';
	if ( ! is_dir( $old ) ) {
		return;
	}
	Folder::protect( FileStore::dir() );
	foreach ( Db::col( $wpdb->prepare( 'SELECT stored_path FROM %i', Db::table( 'entry_files' ) ) ) as $file ) {
		$from = "{$old}/{$file}";
		$to   = FileStore::dir() . "/{$file}";
		if ( ! is_file( $from ) ) {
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
