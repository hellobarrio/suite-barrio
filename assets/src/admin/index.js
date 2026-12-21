// Le pagine Barrio (src/Admin.php): l'intestazione e la pagina scelta da ?page=. Bacheca, Estensioni e
// Impostazioni sono della suite; ogni modulo acceso ha la sua pagina, con le sue schede. Ogni vista è
// un URL: link normali, niente router.
import { createRoot, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import {
	AGENTS,
	AgentsChat,
	AgentsLog,
	agentsData,
	agentsSection,
} from '../../../modules/agents/assets/src/Agents.js';
import { whatsappSection } from '../../../modules/agents/assets/src/Whatsapp.js';
import {
	ALT,
	AltText,
	altSection,
} from '../../../modules/alt/assets/src/Alt.js';
import {
	ANALYTICS,
	Overview,
	analyticsSection,
} from '../../../modules/analytics/assets/src/Analytics.js';
import {
	CHATBOT,
	ChatbotConversations,
	chatbotSection,
	usageSection,
} from '../../../modules/chatbot/assets/src/Chatbot.js';
import { ChatbotKnowledge } from '../../../modules/chatbot/assets/src/Knowledge.js';
import {
	BANNERS,
	BannersTab,
} from '../../../modules/banners/assets/src/Banners.js';
import {
	COMPANY,
	companySection,
} from '../../../modules/company/assets/src/Company.js';
import { formsPage } from '../../../modules/forms/assets/src/forms/Forms.js';
import {
	HOURS,
	hoursSection,
	hoursSettingsSection,
} from '../../../modules/hours/assets/src/Hours.js';
import {
	PERFORMANCE,
	performanceSection,
} from '../../../modules/performance/assets/src/Performance.js';
import {
	POPUPS,
	PopupsTab,
} from '../../../modules/popups/assets/src/Popups.js';
import { seoPage } from '../../../modules/seo/assets/src/seo/Seo.js';
import { contentsPage } from '../contents/Contents.js';
import { Dashboard } from '../dashboard/Dashboard.js';
import { Extensions } from '../extensions/Extensions.js';
import { General } from '../general/General.js';
import { Roles } from '../general/Roles.js';
import { Launch } from '../launch/Launch.js';
import { Migration } from '../migration/Migration.js';
import { crumbs } from './trail.js';
import { Tabs, TrailProvider } from './ui.js';
import './admin.css';

const params = new URLSearchParams( window.location.search );

// Costante: General ricarica le sezioni quando cambia l'array.
const HOURS_SECTIONS = [ hoursSection ];
const COMPANY_SECTIONS = [ companySection ];
const PERFORMANCE_SECTIONS = [ performanceSection ];
const CHATBOT_SECTIONS = [ chatbotSection ];
const USAGE_SECTIONS = [ usageSection ];
const AGENTS_SECTIONS = [
	agentsSection,
	...( window.barrioAdmin.whatsapp ? [ whatsappSection ] : [] ),
];

// La scheda Impostazioni di un modulo. Si chiama una volta per pagina, qui sotto: le sezioni restano lo stesso array.
const settingsTab = ( ...sections ) =>
	window.barrioAdmin.canManageOptions && [
		'settings',
		__( 'Settings', 'barrio-suite' ),
		() => <General sections={ sections } />,
	];

// Il nome della pagina dopo "Barrio Suite" (senza, la Bacheca mostra la versione), la descrizione e
// il contenuto.
const PAGES = {
	barrio: {
		description: __(
			'Forms and site tools by Hellobarrio.',
			'barrio-suite'
		),
		page: <Dashboard />,
	},
	'barrio-analytics': {
		title: ANALYTICS.title,
		description: __(
			'The visits of the site, read from Google Analytics when you open this page.',
			'barrio-suite'
		),
		page: (
			<Tabs
				page="barrio-analytics"
				tabs={ [
					[ '', __( 'Overview', 'barrio-suite' ), Overview ],
					settingsTab( analyticsSection ),
				].filter( Boolean ) }
			/>
		),
	},
	'barrio-forms': formsPage,
	'barrio-seo': seoPage,
	'barrio-contents': contentsPage,
	'barrio-performance': {
		title: PERFORMANCE.title,
		description: __(
			'Everything happens on this server, without external services. Changes apply from the next page load.',
			'barrio-suite'
		),
		page: (
			<General
				title={ PERFORMANCE.title }
				sections={ PERFORMANCE_SECTIONS }
			/>
		),
	},
	'barrio-migration': {
		title: __( 'Migration', 'barrio-suite' ),
		description: __(
			'The data of another plugin, moved to Barrio Suite in this order, one step at a time. Dry run saves nothing, and each step can be run again: what Barrio Suite already has stays as it is.',
			'barrio-suite'
		),
		page: <Migration />,
	},
	'barrio-extensions': {
		title: __( 'Extensions', 'barrio-suite' ),
		description: __(
			'Plugins that connect Barrio Suite to other services: each can also be deactivated or deleted from Plugins.',
			'barrio-suite'
		),
		page: <Extensions />,
	},
	'barrio-settings': {
		title: __( 'Settings', 'barrio-suite' ),
		description: __(
			'Modules, email, roles and the other settings of the whole plugin.',
			'barrio-suite'
		),
		page: (
			<Tabs
				page="barrio-settings"
				tabs={ [
					[ '', __( 'General', 'barrio-suite' ), General ],
					[ 'roles', __( 'Roles', 'barrio-suite' ), Roles ],
				] }
			/>
		),
	},
	'barrio-alt': {
		title: ALT.title,
		description: __(
			'The alternative text of the images, written by Google AI looking at each image: from the image details, in bulk or after the upload.',
			'barrio-suite'
		),
		page: (
			<Tabs
				page="barrio-alt"
				tabs={ [
					[ '', __( 'Images', 'barrio-suite' ), AltText ],
					settingsTab( altSection ),
				].filter( Boolean ) }
			/>
		),
	},
	'barrio-popups': {
		title: POPUPS.title,
		description: __(
			'A window in the middle of every page, each with its opening and its period. With more popups on, the most recent one opens.',
			'barrio-suite'
		),
		page: <PopupsTab />,
	},
	'barrio-banners': {
		title: BANNERS.title,
		description: __(
			'Announcements in a scrolling line at the top of every page, each with its period.',
			'barrio-suite'
		),
		page: <BannersTab />,
	},
	'barrio-hours': {
		title: HOURS.title,
		description: __(
			'The opening hours of the business and its special days, for the site, the schema of the organization and the headless frontend.',
			'barrio-suite'
		),
		page: (
			<Tabs
				page="barrio-hours"
				tabs={ [
					[
						'',
						HOURS.title,
						() => (
							<General
								title={ HOURS.title }
								sections={ HOURS_SECTIONS }
							/>
						),
					],
					settingsTab( hoursSettingsSection ),
				].filter( Boolean ) }
			/>
		),
	},
	'barrio-company': {
		title: COMPANY.title,
		description: __(
			'Name, contacts, legal details, offices and profiles of the company, for the footer of the site, the schema of the organization and the headless frontend.',
			'barrio-suite'
		),
		page: <General title={ COMPANY.title } sections={ COMPANY_SECTIONS } />,
	},
	'barrio-agents': {
		title: AGENTS.title,
		description: __(
			'An AI client through MCP, such as Claude Code, or Gemini in the chat, reads and changes the site with the permissions of its user and only with the tools turned on.',
			'barrio-suite'
		),
		// Chi ha solo la chat non ha schede.
		page: agentsData?.manage ? (
			<Tabs
				page="barrio-agents"
				tabs={ [
					[
						'',
						AGENTS.title,
						() => (
							<General
								title={ AGENTS.title }
								sections={ AGENTS_SECTIONS }
							/>
						),
					],
					agentsData.chat && [
						'chat',
						__( 'Chat', 'barrio-suite' ),
						AgentsChat,
					],
					[ 'log', __( 'Log', 'barrio-suite' ), AgentsLog ],
				].filter( Boolean ) }
			/>
		) : (
			<AgentsChat />
		),
	},
	'barrio-chatbot': {
		title: CHATBOT.title,
		description: __(
			'Answers the visitors of the site only with its contents, the documents and the texts you give it; when it does not know, it says so and gives your contact. The questions of the visitors go to Google AI.',
			'barrio-suite'
		),
		page: (
			<Tabs
				page="barrio-chatbot"
				tabs={ [
					[
						'',
						CHATBOT.title,
						() => (
							<General
								title={ CHATBOT.title }
								sections={ CHATBOT_SECTIONS }
							/>
						),
					],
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
					// Costi e privacy: come le Impostazioni degli altri moduli.
					window.barrioAdmin.canManageOptions && [
						'usage',
						__( 'Limits and usage', 'barrio-suite' ),
						() => (
							<General
								title={ __(
									'Limits and usage',
									'barrio-suite'
								) }
								sections={ USAGE_SECTIONS }
							/>
						),
					],
				].filter( Boolean ) }
			/>
		),
	},
};
// La messa online è una vista della Bacheca: niente voce di menu.
if ( params.has( 'launch' ) ) {
	PAGES.barrio = {
		title: __( 'Site launch', 'barrio-suite' ),
		description: __(
			'Check that the site is ready to go online and configure what is missing.',
			'barrio-suite'
		),
		page: <Launch />,
	};
}
// La Bacheca di WordPress, se le Statistiche la sostituiscono (Module::replace_dashboard() in modules/analytics):
// solo la Panoramica, senza le Impostazioni.
PAGES[ 'barrio-overview' ] = {
	title: ANALYTICS.title,
	description: PAGES[ 'barrio-analytics' ].description,
	page: <Overview />,
};
const slug = params.get( 'page' );
const { title, description, page } = PAGES[ slug ];
// Il titolo che WordPress dà alla pagina: quello della scheda del browser lo completa.
const base = document.title;

// Le briciole seguono chi entra in una scheda o in un elemento (useTrail in ui.js). Una sola h1: il posto in cui si
// è, o Barrio Suite nella Bacheca, con la versione. Anche la scheda del browser dice la scheda o l'elemento aperto.
function Admin() {
	const [ trail, setTrail ] = useState( {} );
	const last = ( trail.item ?? trail.tab )?.label;
	useEffect( () => {
		document.title = last ? `${ last } ‹ ${ base }` : base;
	}, [ last ] );
	return (
		<div className="barrio-admin">
			<header className="barrio-header">
				{ /* L'icona del prototipo, come nel menu di WordPress. */ }
				<span className="barrio-header__logo">
					<svg
						width="26"
						height="26"
						viewBox="0 0 20 20"
						fill="currentColor"
						aria-hidden="true"
					>
						<path d="M5,5h2.5v2.5H5ZM0,8.75h2.5v2.5H0ZM2.5,11.25h2.5v2.5H2.5ZM5,13.75h10v2.5H5ZM17.5,8.75h2.5v2.5H17.5ZM15,11.25h2.5v2.5H15ZM12.5,5h2.5v2.5H12.5Z" />
					</svg>
				</span>
				<div>
					{ title ? (
						<nav
							className="barrio-crumbs"
							aria-label={ __( 'Breadcrumb', 'barrio-suite' ) }
						>
							<ol>
								{ crumbs( slug, title, trail ).map(
									( crumb, index ) => (
										<li key={ index }>
											{ crumb.href ? (
												<a href={ crumb.href }>
													{ crumb.label }
												</a>
											) : (
												<h1 aria-current="page">
													{ crumb.label }
												</h1>
											) }
										</li>
									)
								) }
							</ol>
						</nav>
					) : (
						<h1>
							Barrio Suite{ ' ' }
							<span className="barrio-badge">
								v{ window.barrioAdmin.version }
							</span>
						</h1>
					) }
					<p>{ description }</p>
				</div>
			</header>
			<TrailProvider value={ setTrail }>{ page }</TrailProvider>
		</div>
	);
}

createRoot( document.getElementById( 'barrio-admin' ) ).render( <Admin /> );
