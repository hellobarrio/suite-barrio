<?php
/**
 * Plugin Name:       Barrio Suite Mailchimp
 * Description:       Adds who fills in a Barrio Suite form to a Mailchimp audience.
 * Version:           0.1.7
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-mailchimp
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// Le impostazioni del prototipo: audience (anche per lingua), campo email, merge field, tag e tag di
// consenso. Usa solo l'API di Barrio Suite (docs/hooks.md): senza Barrio Suite non fa niente.

use BarrioSuite\Forms\MergeTags;
use BarrioSuite\Forms\Model\Entry;
use BarrioSuite\Forms\Model\Form;

defined( 'ABSPATH' ) || exit;

load_plugin_textdomain( 'barrio-suite-mailchimp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_MAILCHIMP_CORE = '0.1.7';

function barrio_mailchimp_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_MAILCHIMP_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_mailchimp_core_notice' );
	return false;
}

function barrio_mailchimp_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-mailchimp' ), 'Barrio Suite Mailchimp', BARRIO_MAILCHIMP_CORE ) ), [ 'type' => 'error' ] );
	}
}

// Impostazioni → Privacy: il testo suggerito per l'informativa del sito.
add_action(
	'admin_init',
	static fn() => wp_add_privacy_policy_content(
		'Barrio Suite Mailchimp',
		'<p>' . esc_html(
			sprintf(
				/* translators: %s: address of the privacy policy of Mailchimp. */
				__( 'For the forms where the Mailchimp integration is turned on, after each entry the email address, the fields chosen and the tags go to Mailchimp (Intuit Mailchimp), into the audience chosen. Privacy policy of Mailchimp: %s', 'barrio-suite-mailchimp' ),
				'https://www.intuit.com/privacy/statement/'
			)
		) . '</p>'
	)
);

add_action(
	'barrio_forms_loaded',
	static function (): void {
		if ( ! barrio_mailchimp_core() ) {
			return;
		}
		barrio_forms_register_integration(
			'mailchimp',
			[
				'label'           => 'Mailchimp',
				// Il logo di Simple Icons (CC0).
				'icon'            => 'M11.267 0C6.791-.015-1.82 10.246 1.397 12.964l.79.669a3.88 3.88 0 0 0-.22 1.792c.084.84.518 1.644 1.22 2.266.666.59 1.542.964 2.392.964 1.406 3.24 4.62 5.228 8.386 5.34 4.04.12 7.433-1.776 8.854-5.182.093-.24.488-1.316.488-2.267 0-.956-.54-1.352-.885-1.352-.01-.037-.078-.286-.172-.586-.093-.3-.19-.51-.19-.51.375-.563.382-1.065.332-1.35-.053-.353-.2-.653-.496-.964-.296-.311-.902-.63-1.753-.868l-.446-.124c-.002-.019-.024-1.053-.043-1.497-.014-.32-.042-.822-.197-1.315-.186-.668-.508-1.253-.911-1.627 1.112-1.152 1.806-2.422 1.804-3.511-.003-2.095-2.576-2.729-5.746-1.416l-.672.285A678.22 678.22 0 0 0 12.7.504C12.304.159 11.817.002 11.267 0zm.073.873c.166 0 .322.019.465.058.297.084 1.28 1.224 1.28 1.224s-1.826 1.013-3.52 2.426c-2.28 1.757-4.005 4.311-5.037 7.082-.811.158-1.526.618-1.963 1.253-.261-.218-.748-.64-.834-.804-.698-1.326.761-3.902 1.781-5.357C5.834 3.44 9.37.867 11.34.873zm3.286 3.273c.04-.002.06.05.028.074-.143.11-.299.26-.413.414a.04.04 0 0 0 .031.064c.659.004 1.587.235 2.192.574.041.023.012.103-.034.092-.915-.21-2.414-.369-3.97.01-1.39.34-2.45.863-3.224 1.426-.04.028-.086-.023-.055-.06.896-1.035 1.999-1.935 2.987-2.44.034-.018.07.019.052.052-.079.143-.23.447-.278.678-.007.035.032.063.062.042.615-.42 1.684-.868 2.622-.926zm3.023 3.205l.056.001a.896.896 0 0 1 .456.146c.534.355.61 1.216.638 1.845.015.36.059 1.229.074 1.478.034.571.184.651.487.751.17.057.33.098.563.164.706.198 1.125.4 1.39.658.157.162.23.333.253.497.083.608-.472 1.36-1.942 2.041-1.607.746-3.557.935-4.904.785l-.471-.053c-1.078-.145-1.693 1.247-1.046 2.201.417.615 1.552 1.015 2.688 1.015 2.604 0 4.605-1.111 5.35-2.072a.987.987 0 0 0 .06-.085c.036-.055.006-.085-.04-.054-.608.416-3.31 2.069-6.2 1.571 0 0-.351-.057-.672-.182-.255-.1-.788-.344-.853-.891 2.333.72 3.801.039 3.801.039a.072.072 0 0 0 .042-.072.067.067 0 0 0-.074-.06s-1.911.283-3.718-.378c.197-.64.72-.408 1.51-.345a11.045 11.045 0 0 0 3.647-.394c.818-.234 1.892-.697 2.727-1.356.281.618.38 1.299.38 1.299s.219-.04.4.073c.173.106.299.326.213.895-.176 1.063-.628 1.926-1.387 2.72a5.714 5.714 0 0 1-1.666 1.244c-.34.18-.704.334-1.087.46-2.863.935-5.794-.093-6.739-2.3a3.545 3.545 0 0 1-.189-.522c-.403-1.455-.06-3.2 1.008-4.299.065-.07.132-.153.132-.256 0-.087-.055-.179-.102-.243-.374-.543-1.669-1.466-1.409-3.254.187-1.284 1.31-2.189 2.357-2.135.089.004.177.01.266.015.453.027.85.085 1.223.1.625.028 1.187-.063 1.853-.618.225-.187.405-.35.71-.401.028-.005.092-.028.215-.028zm.022 2.18a.42.42 0 0 0-.06.005c-.335.054-.347.468-.228 1.04.068.32.187.595.32.765.175-.02.343-.022.498 0 .089-.205.104-.557.024-.942-.112-.535-.261-.872-.554-.868zm-3.66 1.546a1.724 1.724 0 0 0-1.016.326c-.16.117-.311.28-.29.378.008.032.031.056.088.063.131.015.592-.217 1.122-.25.374-.023.684.094.923.2.239.104.386.173.443.113.037-.038.026-.11-.031-.204-.118-.192-.36-.387-.618-.497a1.601 1.601 0 0 0-.621-.129zm4.082.81c-.171-.003-.313.186-.317.42-.004.236.131.43.303.432.172.003.314-.185.318-.42.004-.236-.132-.429-.304-.432zm-3.58.172c-.05 0-.102.002-.155.008-.311.05-.483.152-.593.247-.094.082-.152.173-.152.237a.075.075 0 0 0 .075.076c.07 0 .228-.063.228-.063a1.98 1.98 0 0 1 1.001-.104c.157.018.23.027.265-.026.01-.016.022-.049-.01-.1-.063-.103-.311-.269-.66-.275zm2.26.4c-.127 0-.235.051-.283.148-.075.154.035.363.246.466.21.104.443.063.52-.09.075-.155-.035-.364-.246-.467a.542.542 0 0 0-.237-.058zm-11.635.024c.048 0 .098 0 .149.003.73.04 1.806.6 2.052 2.19.217 1.41-.128 2.843-1.449 3.069-.123.02-.248.029-.374.026-1.22-.033-2.539-1.132-2.67-2.435-.145-1.44.591-2.548 1.894-2.811.117-.024.252-.04.398-.042zm-.07.927a1.144 1.144 0 0 0-.847.364c-.38.418-.439.988-.366 1.19.027.073.07.094.1.098.064.008.16-.039.22-.2a1.2 1.2 0 0 0 .017-.052 1.58 1.58 0 0 1 .157-.37.689.689 0 0 1 .955-.199c.266.174.369.5.255.81-.058.161-.154.469-.133.721.043.511.357.717.64.738.274.01.466-.143.515-.256.029-.067.005-.107-.011-.125-.043-.053-.113-.037-.18-.021a.638.638 0 0 1-.16.022.347.347 0 0 1-.294-.148c-.078-.12-.073-.3.013-.504.011-.028.025-.058.04-.092.138-.308.368-.825.11-1.317-.195-.37-.513-.602-.894-.65a1.135 1.135 0 0 0-.138-.01z',
				'description'     => __( 'Adds who fills in the form to a Mailchimp audience, or updates the contact if it is already there.', 'barrio-suite-mailchimp' ),
				'global_settings' => [
					'api_key' => [
						'format'      => 'password',
						'title'       => __( 'API key', 'barrio-suite-mailchimp' ),
						'description' => __( 'From Profile → Extras → API keys in Mailchimp. It ends with the data center, like -us21.', 'barrio-suite-mailchimp' ),
					],
				],
				'form_settings'   => [
					'list_id'       => [
						'type'         => 'string',
						'translatable' => true,
						'title'        => __( 'Audience ID', 'barrio-suite-mailchimp' ),
						'description'  => __( 'From Audience → Settings → Audience name and defaults. It can be different in every language.', 'barrio-suite-mailchimp' ),
					],
					'email_field'   => [
						'format' => 'field:email',
						'title'  => __( 'Email field', 'barrio-suite-mailchimp' ),
					],
					'status'        => [
						'type'        => 'string',
						'enum'        => [ 'pending', 'subscribed' ],
						'labels'      => [
							'pending'    => __( 'Ask to confirm by email (double opt-in)', 'barrio-suite-mailchimp' ),
							'subscribed' => __( 'Subscribe without confirmation', 'barrio-suite-mailchimp' ),
						],
						'title'       => __( 'New contacts', 'barrio-suite-mailchimp' ),
						'description' => __( 'Without a choice, Mailchimp emails new contacts a link to confirm. Subscribe without confirmation only if the form collects an explicit consent.', 'barrio-suite-mailchimp' ),
					],
					'merge_fields'  => [
						'format'      => 'field_map',
						'title'       => __( 'Merge fields', 'barrio-suite-mailchimp' ),
						'description' => __( 'The Mailchimp merge tag, like FNAME or PHONE, and the field that fills it. Choices are sent with their label.', 'barrio-suite-mailchimp' ),
					],
					'tags'          => [
						'type'         => 'string',
						'translatable' => true,
						'title'        => __( 'Tags', 'barrio-suite-mailchimp' ),
						'description'  => __( 'Added to every contact; separated by commas.', 'barrio-suite-mailchimp' ),
					],
					'consent_field' => [
						'format'      => 'field:consent,checkbox',
						'title'       => __( 'Marketing consent field', 'barrio-suite-mailchimp' ),
						'description' => __( 'The contact is added anyway; the consent tags only when this field is checked. To add only who consents, use the conditional logic.', 'barrio-suite-mailchimp' ),
					],
					'consent_tags'  => [
						'type'         => 'string',
						'translatable' => true,
						'title'        => __( 'Consent tags', 'barrio-suite-mailchimp' ),
						'description'  => __( 'Added only when the marketing consent field is checked; separated by commas.', 'barrio-suite-mailchimp' ),
					],
				],
				'process'         => 'barrio_mailchimp_subscribe',
			]
		);
	}
);

/**
 * Aggiunge o aggiorna il contatto (PUT sull'hash dell'email), poi i tag.
 *
 * @param array<string, mixed> $settings Del form, nella lingua della registrazione.
 * @param array<string, mixed> $account  Le impostazioni globali: la chiave API.
 */
function barrio_mailchimp_subscribe( Entry $entry, Form $form, array $settings, array $account ): true|WP_Error {
	$key  = trim( (string) ( $account['api_key'] ?? '' ) );
	$list = trim( (string) ( $settings['list_id'] ?? '' ) );
	// Il data center è dopo l'ultimo trattino della chiave: …-us21 → us21.api.mailchimp.com.
	$dc = substr( (string) strrchr( $key, '-' ), 1 );
	if ( ! preg_match( '/^[a-z]+[0-9]+$/', $dc ) ) {
		return new WP_Error( 'barrio_mailchimp_key', __( 'the API key is missing or not valid (Settings).', 'barrio-suite-mailchimp' ) );
	}
	if ( '' === $list ) {
		return new WP_Error( 'barrio_mailchimp_list', __( 'the audience ID is missing.', 'barrio-suite-mailchimp' ) );
	}
	$tags  = MergeTags::of( $entry, $form );
	$email = $tags->values[ (string) ( $settings['email_field'] ?? '' ) ][0] ?? '';
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'barrio_mailchimp_email', __( 'no email address: the email field is empty or not chosen.', 'barrio-suite-mailchimp' ), [ 'entry_only' => true ] );
	}

	// I valori come nelle email: per le scelte l'etichetta, nella lingua di chi ha compilato.
	$merge = [];
	foreach ( (array) ( $settings['merge_fields'] ?? [] ) as [ $name, $field ] ) {
		if ( '' !== $name && isset( $tags->fields[ $field ] ) ) {
			$merge[ $name ] = $tags->fields[ $field ]['value'];
		}
	}
	$labels  = barrio_mailchimp_tags( $settings['tags'] ?? '' );
	$consent = (string) ( $settings['consent_field'] ?? '' );
	if ( '' !== $consent && ! empty( $tags->values[ $consent ] ) ) {
		$labels = [ ...$labels, ...barrio_mailchimp_tags( $settings['consent_tags'] ?? '' ) ];
	}

	$url     = "https://{$dc}.api.mailchimp.com/3.0/lists/" . rawurlencode( $list ) . '/members/' . md5( strtolower( $email ) );
	$member  = [
		'email_address' => $email,
		// Solo per i contatti nuovi: chi si era disiscritto non torna iscritto.
		'status_if_new' => 'subscribed' === ( $settings['status'] ?? '' ) ? 'subscribed' : 'pending',
	];
	$contact = barrio_mailchimp_request( 'PUT', $url, $key, $merge ? $member + [ 'merge_fields' => $merge ] : $member );
	if ( is_wp_error( $contact ) ) {
		return $contact;
	}
	if ( $labels ) {
		$tagged = barrio_mailchimp_request(
			'POST',
			"{$url}/tags",
			$key,
			[
				'tags' => array_map(
					static fn( string $name ): array => [
						'name'   => $name,
						'status' => 'active',
					],
					array_values( array_unique( $labels ) )
				),
			]
		);
		if ( is_wp_error( $tagged ) ) {
			/* translators: %s: error from Mailchimp. */
			return new WP_Error( 'barrio_mailchimp_tags', sprintf( __( 'the contact was added, but not the tags: %s', 'barrio-suite-mailchimp' ), $tagged->get_error_message() ) );
		}
	}
	$status = (string) ( $contact['status'] ?? 'subscribed' );
	return in_array( $status, [ 'subscribed', 'pending' ], true )
		? true
		/* translators: %s: status of the contact in Mailchimp, for example "unsubscribed" or "cleaned". */
		: new WP_Error( 'barrio_mailchimp_status', sprintf( __( 'the contact is in the audience but does not receive emails (%s).', 'barrio-suite-mailchimp' ), $status ), [ 'entry_only' => true ] );
}

/**
 * @param array<string, mixed> $body
 * @return array<mixed>|WP_Error La risposta di Mailchimp.
 */
function barrio_mailchimp_request( string $method, string $url, string $key, array $body ): array|WP_Error {
	$response = wp_remote_request(
		$url,
		[
			'method'  => $method,
			'timeout' => 10,
			'headers' => [
				'Authorization' => 'Basic ' . base64_encode( "barrio:{$key}" ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic, come vuole Mailchimp.
				'Content-Type'  => 'application/json',
			],
			'body'    => (string) wp_json_encode( $body ),
		]
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$json = (array) json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code >= 200 && $code < 300 ) {
		return $json;
	}
	// Mailchimp spiega l'errore in detail e, per i merge field, campo per campo in errors.
	$details = [ (string) ( $json['detail'] ?? $json['title'] ?? '' ) ];
	foreach ( (array) ( $json['errors'] ?? [] ) as $error ) {
		$details[] = ( $error['field'] ?? '' ) . ': ' . ( $error['message'] ?? '' );
	}
	return new WP_Error( 'barrio_mailchimp_http', trim( "HTTP {$code} " . implode( ' ', $details ) ) );
}

/** @return list<string> */
function barrio_mailchimp_tags( mixed $text ): array {
	return array_values( array_filter( array_map( 'trim', explode( ',', is_string( $text ) ? $text : '' ) ) ) );
}
