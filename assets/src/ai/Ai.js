// La pagina Barrio → AI (Admin::ai_tab() in src/Admin.php): una scheda per ogni modulo dell'AI acceso che chi guarda
// può aprire, più Panoramica e Impostazioni degli amministratori; e la sua card nella Bacheca.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	AgentsChat,
	AgentsLog,
	agentsData,
	agentsSection,
} from '../../../modules/agents/assets/src/Agents.js';
import { whatsappSection } from '../../../modules/agents/assets/src/Whatsapp.js';
import { formatNumber } from '../../../modules/analytics/assets/src/Analytics.js';
import {
	ALT,
	AltText,
	altSection,
} from '../../../modules/alt/assets/src/Alt.js';
import {
	CHATBOT,
	ChatbotConversations,
	chatbotSection,
	chatbotSettingsSection,
} from '../../../modules/chatbot/assets/src/Chatbot.js';
import { ChatbotKnowledge } from '../../../modules/chatbot/assets/src/Knowledge.js';
import { ModuleCard, Tabs, errorMessage } from '../admin/ui.js';
import {
	aiLimitsSection,
	aiUsageSection,
	monthTotal,
} from '../general/AiUsage.js';
import { General } from '../general/General.js';
import { aiSection } from '../general/Google.js';

// aiUsage solo con le tabelle del core aggiornate: senza, le rotte dei consumi e dei limiti non ci sono, e nessun modulo
// dell'AI è acceso.
const { aiUsage, canManageOptions, chatbot, alt, whatsapp, mcp } =
	window.barrioAdmin;

const AI = {
	icon: 'superhero-alt',
	title: __( 'AI', 'barrio-suite' ),
	description: __( 'Chat, agents, chatbot and alt text', 'barrio-suite' ),
	color: 'linear-gradient(135deg, #312e81, #6d28d9)',
};

// Una scheda con le sezioni di General. Si chiama una volta per scheda, qui sotto: le sezioni restano lo stesso array
// (General le ricarica quando cambia).
const general = ( value, label, sections ) => [
	value,
	label,
	() => <General title={ label } sections={ sections } />,
];

const SETTINGS = __( 'Settings', 'barrio-suite' );

// Le schede del secondo livello: senza quelle che chi guarda non ha.
const level = ( value, label, tabs ) => {
	const shown = tabs.filter( Boolean );
	return [
		value,
		label,
		() => (
			<Tabs
				page="barrio-ai"
				parent={ value }
				label={ label }
				tabs={ shown }
			/>
		),
	];
};

const TABS = [
	canManageOptions &&
		aiUsage &&
		general( '', __( 'Overview', 'barrio-suite' ), [ aiUsageSection ] ),
	agentsData?.chat && [ 'chat', __( 'Chat', 'barrio-suite' ), AgentsChat ],
	chatbot &&
		level( 'chatbot', CHATBOT.title, [
			general( '', CHATBOT.title, [ chatbotSection ] ),
			[
				'knowledge',
				__( 'Knowledge', 'barrio-suite' ),
				ChatbotKnowledge,
			],
			[
				'conversations',
				__( 'Conversations', 'barrio-suite' ),
				ChatbotConversations,
			],
			canManageOptions &&
				general( 'settings', SETTINGS, [ chatbotSettingsSection ] ),
		] ),
	agentsData?.manage &&
		level( 'agents', __( 'Agents', 'barrio-suite' ), [
			general( '', __( 'Tools', 'barrio-suite' ), [
				agentsSection,
				...( whatsapp ? [ whatsappSection ] : [] ),
			] ),
			[ 'log', __( 'Log', 'barrio-suite' ), AgentsLog ],
		] ),
	alt &&
		level( 'alt', ALT.title, [
			[ '', __( 'Images', 'barrio-suite' ), AltText ],
			canManageOptions && general( 'settings', SETTINGS, [ altSection ] ),
		] ),
	canManageOptions &&
		general( 'settings', SETTINGS, [
			aiSection,
			...( aiUsage ? [ aiLimitsSection ] : [] ),
		] ),
].filter( Boolean );

export const aiPage = {
	title: AI.title,
	description: AI.description,
	page: <Tabs page="barrio-ai" tabs={ TABS } />,
};

const STATUS = {
	on: __( 'On', 'barrio-suite' ),
	off: __( 'Off', 'barrio-suite' ),
	setup: __( 'To set up', 'barrio-suite' ),
	full: __( 'Stopped by a limit', 'barrio-suite' ),
};

// Nella Bacheca, una card per tutta la pagina: i numeri di ciò che chi guarda può aprire, in ordine di importanza,
// perché ModuleCard ne mostra tre.
export function AiCard() {
	const [ loaded, setLoaded ] = useState( null );
	const [ notice, setNotice ] = useState( null );

	const shown = aiUsage && TABS.length > 0;

	useEffect( () => {
		if ( shown ) {
			Promise.all( [
				canManageOptions &&
					apiFetch( { path: '/barrio/v1/ai/limits' } ),
				alt &&
					apiFetch( { path: '/barrio/v1/alt/images?alt=missing' } ),
			] )
				.then( ( [ limits, images ] ) =>
					setLoaded( { limits, images } )
				)
				.catch( ( error ) =>
					setNotice( {
						status: 'error',
						message: errorMessage( error ),
					} )
				);
		}
	}, [ shown ] );

	if ( ! shown ) {
		return null;
	}
	const { limits, images } = loaded ?? {};
	return (
		<ModuleCard
			module={ AI }
			notice={ notice }
			stats={
				loaded &&
				[
					limits && [
						__( 'Requests this month', 'barrio-suite' ),
						sprintf(
							/* translators: 1: requests to Google AI this month; 2: the general limit of the month. */
							__( '%1$s of %2$s', 'barrio-suite' ),
							formatNumber( monthTotal( limits.month ) ),
							formatNumber( limits.limits.general )
						),
					],
					chatbot && [
						__( 'Chatbot without an answer', 'barrio-suite' ),
						chatbot.unanswered,
					],
					images && [
						__( 'Without alt text', 'barrio-suite' ),
						images.counts.missing,
					],
					chatbot && [ CHATBOT.title, STATUS[ chatbot.status ] ],
					agentsData?.manage && [
						__( 'Server', 'barrio-suite' ),
						mcp?.adapter
							? __( 'Ready', 'barrio-suite' )
							: __( 'To install', 'barrio-suite' ),
					],
					agentsData?.chat && [
						__( 'Chat', 'barrio-suite' ),
						agentsData.chat.ai
							? __( 'Ready', 'barrio-suite' )
							: __( 'To set up', 'barrio-suite' ),
					],
				].filter( Boolean )
			}
			actions={ [
				[ AI.title, '?page=barrio-ai', AI.icon ],
				canManageOptions && [
					__( 'Settings', 'barrio-suite' ),
					'?page=barrio-ai&tab=settings',
					'admin-generic',
				],
			].filter( Boolean ) }
		/>
	);
}
