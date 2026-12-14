<?php

use BarrioSuite\Database\Db;

return static function (): void {
	Db::query( 'CREATE TABLE IF NOT EXISTS ' . Db::table( 'test_repair' ) . ' (id INT NOT NULL) ENGINE=InnoDB' );
	get_role( 'editor' )?->add_cap( 'barrio_test_repair' );
};
