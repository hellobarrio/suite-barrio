<?php

namespace BarrioSuite\Columns;

// Come è salvata una data nel meta, nel formato di date(). Stessi valori del CHECK bcol_storage_chk: lo verifica
// SchemaTest.
enum DateStorage: string {
	case Compact   = 'Ymd';
	case Date      = 'Y-m-d';
	case DateTime  = 'Y-m-d H:i:s';
	case Timestamp = 'U';
}
