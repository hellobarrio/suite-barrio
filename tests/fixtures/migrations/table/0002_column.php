<?php

use BarrioSuite\Database\Db;

return static function (): void {
	Db::query( 'ALTER TABLE ' . Db::table( 'test_repair' ) . ' ADD COLUMN name INT NULL' );
};
