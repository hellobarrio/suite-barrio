<?php

namespace BarrioSuite\Columns;

// Come si disegna, si ordina e si filtra una colonna che non è della lista. Gli stessi valori del CHECK
// bcol_format_chk tranne Choices, che un campo personalizzato non può avere: lo verifica SchemaTest.
enum Format: string {
	case Text    = 'text';
	case Number  = 'number';
	case Date    = 'date';
	case Boolean = 'boolean';
	case Choices = 'choices';
	case Link    = 'link';
	case Color   = 'color';
	case Image   = 'image';
	case File    = 'file';
	case Posts   = 'posts';
	case Terms   = 'terms';
	case Users   = 'users';
	case Count   = 'count';

	/** @return array<string, string> I formati di un campo personalizzato, il nome per valore: tutti tranne Choices. */
	public static function custom(): array {
		return [
			self::Text->value    => __( 'Text', 'barrio-suite' ),
			self::Number->value  => __( 'Number', 'barrio-suite' ),
			self::Date->value    => __( 'Date', 'barrio-suite' ),
			self::Boolean->value => __( 'Yes / No', 'barrio-suite' ),
			self::Link->value    => __( 'Link', 'barrio-suite' ),
			self::Color->value   => __( 'Color', 'barrio-suite' ),
			self::Image->value   => __( 'Image', 'barrio-suite' ),
			self::File->value    => __( 'File', 'barrio-suite' ),
			self::Posts->value   => __( 'Contents', 'barrio-suite' ),
			self::Terms->value   => __( 'Terms', 'barrio-suite' ),
			self::Users->value   => __( 'Users', 'barrio-suite' ),
			self::Count->value   => __( 'Number of rows', 'barrio-suite' ),
		];
	}
}
