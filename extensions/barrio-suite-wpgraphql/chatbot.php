<?php
// Il chatbot in GraphQL: hbChatbot, i testi del widget del sito, e hbAskChatbot, la domanda, con la pipeline della
// rotta REST (Chatbot\Answer::ask()). I link delle risposte sono sull'indirizzo del frontend.

use BarrioSuite\Chatbot\Answer;
use BarrioSuite\Chatbot\Module;
use BarrioSuite\Chatbot\Widget;
use BarrioSuite\I18n;
use BarrioSuite\Visitor;
use GraphQL\Error\UserError;

defined( 'ABSPATH' ) || exit;

function barrio_wpgraphql_chatbot_boot(): void {
	// Priorità 9, come negli altri file.
	add_action( 'graphql_register_types', 'barrio_wpgraphql_register_chatbot', 9 );
}

function barrio_wpgraphql_register_chatbot(): void {
	register_graphql_enum_type(
		'HbChatbotRoleEnum',
		[
			'description' => 'Who wrote a message: the visitor or the chatbot.',
			'values'      => [
				'USER'  => [ 'value' => 'user' ],
				'MODEL' => [ 'value' => 'model' ],
			],
		]
	);
	register_graphql_enum_type(
		'HbChatbotAnswerTypeEnum',
		[
			'description' => 'An answer from the knowledge of the site, a short greeting or refusal, or the message of the settings for when the chatbot does not know, translated for who writes in another language; UNKNOWN also carries the message for when the service is not available, for a limit or an error of Google.',
			'values'      => [
				'ANSWER'  => [ 'value' => 'answer' ],
				'CHAT'    => [ 'value' => 'chat' ],
				'UNKNOWN' => [ 'value' => 'unknown' ],
			],
		]
	);
	register_graphql_object_type(
		'HbChatbot',
		[
			'description' => 'The chatbot of the site, with the texts of Barrio → AI → Chatbot in the requested language or the main one.',
			'fields'      => [
				'name'       => barrio_wpgraphql_required( 'String', 'The title of the chat and the label of its button.' ),
				'welcome'    => barrio_wpgraphql_required( 'String', 'The first message of the chat.' ),
				'notice'     => barrio_wpgraphql_required( 'String', 'The note under the field: "An AI answers." and the note of the settings. Always show it: visitors must know that an AI answers.' ),
				'isFloating' => barrio_wpgraphql_required( 'Boolean', 'A floating button on every page; false: only where the site puts the chat.' ),
			],
		]
	);
	register_graphql_object_type(
		'HbChatbotLink',
		[
			'description' => 'A content of the site the answer comes from.',
			'fields'      => [
				'title' => barrio_wpgraphql_required( 'String' ),
				'url'   => barrio_wpgraphql_required( 'String', 'On the address of the frontend, when it is set.' ),
			],
		]
	);
	register_graphql_object_type(
		'HbChatbotContact',
		[
			'description' => 'The button under the answer when the chatbot does not know.',
			'fields'      => [
				'label'  => barrio_wpgraphql_required( 'String' ),
				'url'    => barrio_wpgraphql_required( 'String', 'A page, also relative, an email (mailto:) or a phone number (tel:).' ),
				'target' => barrio_wpgraphql_required( 'String', '_self or _blank.' ),
			],
		]
	);
	register_graphql_input_type(
		'HbChatbotMessageInput',
		[
			'description' => 'A message of the conversation so far.',
			'fields'      => [
				'role' => barrio_wpgraphql_required( 'HbChatbotRoleEnum' ),
				'text' => barrio_wpgraphql_required( 'String', 'The text the visitor read or wrote.' ),
			],
		]
	);

	register_graphql_field(
		'RootQuery',
		'hbChatbot',
		[
			'type'        => 'HbChatbot',
			'description' => 'The chatbot, the same as on WordPress: null when it is off or the AI of Google is not ready.',
			'args'        => [
				'language' => barrio_wpgraphql_string( 'A language code, like en. Without it, or if it is not active, the main language.' ),
			],
			'resolve'     => static fn( mixed $root, array $args ): ?array => barrio_wpgraphql_chatbot( $args['language'] ?? null ),
		]
	);
	register_graphql_mutation(
		'hbAskChatbot',
		[
			'description'         => 'A question of a visitor, answered only from the knowledge of the site, with the limits of the chatbot. Each one is a request to Google, billed: send only the questions of visitors.',
			'inputFields'         => [
				'question' => barrio_wpgraphql_required( 'String', 'From 1 to 500 characters, or a GraphQL error.' ),
				'language' => barrio_wpgraphql_string( 'The language of the page: the texts of the settings are in this one, the answer in that of the visitor.' ),
				'history'  => [
					'type'        => [ 'list_of' => [ 'non_null' => 'HbChatbotMessageInput' ] ],
					'description' => 'The conversation so far, oldest first: the chatbot reads the last 6 messages.',
				],
				'token'    => barrio_wpgraphql_string( 'The token of the previous answer.' ),
			],
			'outputFields'        => [
				'type'    => barrio_wpgraphql_required( 'HbChatbotAnswerTypeEnum' ),
				'text'    => barrio_wpgraphql_required( 'String', 'Plain text, without Markdown.' ),
				'links'   => barrio_wpgraphql_list( 'HbChatbotLink', 'The contents and linked documents of the site the answer cites; uploaded documents and texts have no address.' ),
				'contact' => [
					'type'        => 'HbChatbotContact',
					'description' => 'Only with UNKNOWN, when the settings have a link.',
				],
				'token'   => barrio_wpgraphql_string( 'With Save conversations on: send it with the next question, to keep the conversation together.' ),
			],
			'mutateAndGetPayload' => 'barrio_wpgraphql_ask_chatbot',
		]
	);
}

/** @return array<string, mixed>|null */
function barrio_wpgraphql_chatbot( mixed $lang ): ?array {
	if ( ! Widget::on() ) {
		return null;
	}
	$lang = I18n::resolve( $lang );
	return I18n::in(
		$lang,
		static function () use ( $lang ): array {
			$texts = Module::texts( $lang );
			return [
				'name'       => $texts['name'],
				'welcome'    => $texts['welcome'],
				'notice'     => Widget::notice( $texts ),
				'isFloating' => Module::settings()['floating'],
			];
		}
	);
}

/**
 * Come POST /barrio/v1/chatbot/messages. Un frontend che chiama dal suo server con l'application password di chi scrive
 * contenuti non ha il limite per visitatore (Visitor::ip()): restano i tetti del mese.
 *
 * @param array{question: string, language?: string|null, history?: list<array{role: string, text: string}>|null, token?: string|null} $input
 * @return array<string, mixed>
 */
function barrio_wpgraphql_ask_chatbot( array $input ): array {
	$lang  = I18n::resolve( $input['language'] ?? null );
	$reply = I18n::in( $lang, static fn(): array|WP_Error => Answer::ask( $input['question'], $lang, $input['history'] ?? [], (string) ( $input['token'] ?? '' ), Visitor::ip() ) );
	if ( is_wp_error( $reply ) ) {
		throw new UserError( esc_html( $reply->get_error_message() ) );
	}
	return [
		'type'    => $reply['type'],
		'text'    => $reply['text'],
		'links'   => array_map(
			static fn( array $link ): array => [
				'title' => $link['title'],
				'url'   => barrio_wpgraphql_frontend_url( $link['url'] ),
			],
			$reply['links']
		),
		'contact' => null === $reply['contact'] ? null : [
			'label'  => $reply['contact']['label'],
			'url'    => barrio_wpgraphql_frontend_url( $reply['contact']['url'] ),
			'target' => $reply['contact']['new_tab'] ? '_blank' : '_self',
		],
		'token'   => $reply['token'],
	];
}
