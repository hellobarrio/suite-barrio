<?php

namespace BarrioSuite;

// Le cartelle del plugin in uploads con file che non si leggono dal web: i file dei form, le copie dei media degli
// Agenti AI, i documenti del Chatbot ancora da estrarre.
final class Folder {

	// Al primo file. .htaccess e web.config bloccano l'accesso diretto su Apache e IIS; su Nginx non contano, e protegge
	// il nome casuale.
	public static function protect( string $dir ): void {
		if ( is_file( "{$dir}/index.php" ) ) {
			return;
		}
		wp_mkdir_p( $dir );
		$files = [
			'.htaccess'  => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
			// Per ultimo: è il segno che la cartella è già protetta.
			'index.php'  => "<?php\n// Silence is golden.\n",
		];
		foreach ( $files as $name => $content ) {
			file_put_contents( "{$dir}/{$name}", $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
