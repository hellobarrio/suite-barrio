<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I CHECK con REGEXP rifatti con REGEXP_INSTR: MySQL salva REGEXP come regexp_like(), che MariaDB non ha, e il dump di
// un sito su MySQL (un backup, Duplicator) non si importava su MariaDB. REGEXP_INSTR c'è in tutti e due.
return static function (): void {
	Db::recheck(
		'columns',
		[
			'bcol_list_chk' => "REGEXP_INSTR(list_key, '^post/[a-z0-9_-]{1,20}$') > 0",
			'bcol_key_chk'  => "REGEXP_INSTR(column_key, '^[A-Za-z0-9_.:-]+$') > 0",
		]
	);
};
