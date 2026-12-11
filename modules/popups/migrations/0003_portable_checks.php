<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I CHECK con REGEXP rifatti con REGEXP_INSTR: MySQL salva REGEXP come regexp_like(), che MariaDB non ha, e il dump di
// un sito su MySQL (un backup, Duplicator) non si importava su MariaDB. REGEXP_INSTR c'è in tutti e due.
return static function (): void {
	Db::recheck(
		'popups_i18n',
		[
			'bpi_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0",
			'bpi_url_chk'  => "REGEXP_INSTR(link_url, '^(/|https?://)') > 0",
		]
	);
};
