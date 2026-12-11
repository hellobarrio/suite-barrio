<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I CHECK con REGEXP rifatti con REGEXP_INSTR: MySQL salva REGEXP come regexp_like(), che MariaDB non ha, e il dump di
// un sito su MySQL (un backup, Duplicator) non si importava su MariaDB. REGEXP_INSTR c'è in tutti e due.
return static function (): void {
	foreach ( [
		'form_i18n'               => [
			'bfi_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0",
			'bfi_url_chk'  => "REGEXP_INSTR(success_url, '^(/|https?://)') > 0",
		],
		'form_notifications_i18n' => [ 'bfni_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0" ],
		'form_fields'             => [ 'bff_key_chk' => "REGEXP_INSTR(field_key, '^[a-z][a-z0-9_]*$') > 0" ],
		'form_fields_i18n'        => [ 'bffi_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0" ],
		'entries'                 => [
			'be_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0",
			'be_url_chk'  => "REGEXP_INSTR(source_url, '[?#]') = 0",
		],
		'form_integrations'       => [ 'bfg_slug_chk' => "REGEXP_INSTR(slug, '^[a-z][a-z0-9_-]*$') > 0" ],
		'form_integrations_i18n'  => [ 'bfgi_lang_chk' => "REGEXP_INSTR(lang, '^[a-z]{2,3}(-[a-z0-9]{2,8})*$') > 0" ],
	] as $table => $checks ) {
		Db::recheck( $table, $checks );
	}
};
