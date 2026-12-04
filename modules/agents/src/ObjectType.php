<?php

namespace BarrioSuite\Agents;

// Stessi valori del CHECK bal_type_chk: lo verifica SchemaTest. Post vale per contenuti, media e voci dei menu, che in
// WordPress sono tutti post.
enum ObjectType: string {
	case Post     = 'post';
	case Redirect = 'redirect';
	case Form     = 'form';
	case Popup    = 'popup';
	case Banner   = 'banner';

	public function label(): string {
		return match ( $this ) {
			self::Post     => __( 'Content', 'barrio-suite' ),
			self::Redirect => __( 'Redirect', 'barrio-suite' ),
			self::Form     => __( 'Form', 'barrio-suite' ),
			self::Popup    => __( 'Popup', 'barrio-suite' ),
			self::Banner   => __( 'Banner', 'barrio-suite' ),
		};
	}
}
