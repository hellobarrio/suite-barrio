<?php

namespace BarrioSuite\Chatbot;

// Stessi valori del CHECK bcs_type_chk: lo verifica SchemaTest.
enum SourceType: string {
	case Post = 'post';
	case File = 'file';
	case Text = 'text';
	case Link = 'link';
}
