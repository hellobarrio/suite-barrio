<?php

return static function (): void {
	get_role( 'editor' )?->add_cap( 'barrio_test_mine' );
};
