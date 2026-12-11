<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I CHECK con REGEXP rifatti con REGEXP_INSTR: MySQL salva REGEXP come regexp_like(), che MariaDB non ha, e il dump di
// un sito su MySQL (un backup, Duplicator) non si importava su MariaDB. REGEXP_INSTR c'è in tutti e due.
return static function (): void {
	Db::recheck(
		'redirects',
		[
			'br_source_chk' => "source LIKE '/%' AND REGEXP_INSTR(source, '^/[^?]*/([?]|$)') = 0",
			'br_url_chk'    => "REGEXP_INSTR(target, '^(/|https?://)') > 0",
		]
	);
};
