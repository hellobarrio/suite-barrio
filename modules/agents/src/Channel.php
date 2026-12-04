<?php

namespace BarrioSuite\Agents;

// Da dove arriva una chiamata, ognuno con la sua capability e i suoi interruttori. Stessi valori del CHECK
// bal_channel_chk: lo verifica SchemaTest.
enum Channel: string {
	case Mcp  = 'mcp';
	case Chat = 'chat';

	public function cap(): string {
		return self::Mcp === $this ? Module::USE_CAP : Module::CHAT_CAP;
	}
}
