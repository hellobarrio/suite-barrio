<?php

namespace BarrioSuite\Agents;

// Da dove arriva una chiamata, ognuno con la sua capability e i suoi interruttori. Stessi valori del CHECK
// bal_channel_chk, e senza mcp di bac_channel_chk (le conversazioni): lo verifica SchemaTest.
enum Channel: string {
	case Mcp      = 'mcp';
	case Chat     = 'chat';
	case Whatsapp = 'whatsapp';

	public function cap(): string {
		return self::Mcp === $this ? 'read' : Module::CHAT_CAP;
	}

	// WhatsApp è la chat da un altro client: ha gli interruttori della chat, non dei suoi.
	public function switches(): self {
		return self::Whatsapp === $this ? self::Chat : $this;
	}
}
