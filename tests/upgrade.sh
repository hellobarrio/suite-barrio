#!/usr/bin/env bash
# Installa la versione pubblicata su un WordPress pulito, mette dati in ogni modulo, aggiorna allo zip di adesso ed esce
# con un errore se un dato, un'opzione, un permesso o un file non è più come prima (tests/upgrade.php).
#
#     npm run zip && tests/upgrade.sh 0.1.0 barrio-suite.zip
#
# Il primo argomento è il tag di una release o uno zip già scaricato. Servono WP-CLI (il comando wp, o WP_CLI) e un
# database: WORDPRESS_DB_HOST, _USER e _PASSWORD, come per PHPUnit. Il database barrio_upgrade si elimina e si ricrea.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
new=$(realpath "$2")
export WORDPRESS_DB_HOST=${WORDPRESS_DB_HOST:-tests-mysql} WORDPRESS_DB_USER=${WORDPRESS_DB_USER:-root}
export WORDPRESS_DB_PASSWORD=${WORDPRESS_DB_PASSWORD:-password}
site=$(mktemp -d)
trap 'rm -rf "$site"' EXIT
wp() {
	${WP_CLI:-command wp} --path="$site/wp" "$@"
}

if [[ -f $1 ]]; then
	cp "$1" "$site/old.zip"
else
	curl -sSfL -o "$site/old.zip" "https://github.com/hellobarrio/suite-barrio/releases/download/$1/barrio-suite.zip"
fi

php -r '
	[ $host, $port ] = explode( ":", getenv( "WORDPRESS_DB_HOST" ) ) + [ 1 => null ];
	$db = new mysqli( $host, getenv( "WORDPRESS_DB_USER" ), getenv( "WORDPRESS_DB_PASSWORD" ), null, $port ? (int) $port : null );
	$db->query( "DROP DATABASE IF EXISTS barrio_upgrade" );
	$db->query( "CREATE DATABASE barrio_upgrade" );
'
if [[ -n ${WP_CORE_DIR:-} ]]; then
	mkdir -p "$site/wp/wp-content/plugins"
	cp -R "$WP_CORE_DIR"/{wp-admin,wp-includes,*.php} "$site/wp"
	cp -R "$WP_CORE_DIR/wp-content/themes" "$site/wp/wp-content"
	rm -f "$site/wp/wp-config.php"
else
	wp core download --quiet
fi
wp config create --quiet --dbname=barrio_upgrade --dbhost="$WORDPRESS_DB_HOST" --dbuser="$WORDPRESS_DB_USER" --dbpass="$WORDPRESS_DB_PASSWORD" --skip-check --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
PHP
wp core install --quiet --url=http://upgrade.test --title=Upgrade --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email

version() {
	wp plugin get barrio-suite --field=version --skip-plugins
}
wp plugin install "$site/old.zip" --activate --quiet
old=$(version)
wp eval-file "$here/upgrade.php" seed --user=admin
wp eval-file "$here/upgrade.php" save "$site/before.json" --user=admin

wp plugin install "$new" --force --quiet
echo "Barrio Suite $old → $(version)"
# La prima richiesta migra.
wp eval-file "$here/upgrade.php" compare "$site/before.json" --user=admin
if [[ -s $site/wp/wp-content/debug.log ]]; then
	cat "$site/wp/wp-content/debug.log"
	exit 1
fi
