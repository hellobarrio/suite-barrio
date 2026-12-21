<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I contatori passano in ai_usage del core, con quelli delle altre funzioni dell'AI. IGNORE: se il DROP fallisce, la
// migrazione ripetuta non conta due volte; finché questa non passa il modulo è spento e non scrive in ai_usage.
return static function ( wpdb $wpdb ): void {
	$t = "{$wpdb->prefix}barrio_";
	Db::query( "INSERT IGNORE INTO {$t}ai_usage (day, feature, requests, unanswered, input_tokens, output_tokens) SELECT day, 'chatbot', messages, unanswered, input_tokens, output_tokens FROM {$t}chatbot_usage" );
	Db::query( "DROP TABLE IF EXISTS {$t}chatbot_usage" );
};
