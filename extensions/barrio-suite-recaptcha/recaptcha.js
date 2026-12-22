/**
 * reCAPTCHA Enterprise sui form di Barrio Suite: prima di ogni invio chiede a Google un token
 * invisibile e lo aggiunge ai dati come _barrio_recaptcha, che il server verifica. Ogni errore (chiave non
 * valida) fa fallire l'invio con il messaggio d'errore del form; se lo script di Google è bloccato, da un banner
 * dei cookie o da un ad blocker, il messaggio lo dice, perché riprovare non basta.
 */
// Prima il form, che definisce window.barrioForms. Lo risolve l'import map di WordPress.
// eslint-disable-next-line import/no-unresolved
import '@barrio/forms';

const { siteKey, action, blocked } = window.barrioRecaptcha;

const ready = () =>
	new Promise( ( resolve, reject ) => {
		const fail = () =>
			reject(
				Object.assign( new Error( 'reCAPTCHA is blocked.' ), {
					barrioMessage: blocked,
				} )
			);
		if ( ! window.grecaptcha?.enterprise ) {
			fail();
			return;
		}
		window.grecaptcha.enterprise.ready( resolve );
		// enterprise.js carica il resto da gstatic.com: se è bloccato solo quello, ready() non risponde mai.
		setTimeout( fail, 10000 );
	} );

// Con una chiave non valida execute() lancia l'errore invece di rifiutare la Promise: dentro una
// funzione async diventa comunque un rifiuto, e il form non resta in attesa.
window.barrioForms.beforeSubmit( async ( form, data ) => {
	await ready();
	data.set(
		'_barrio_recaptcha',
		await window.grecaptcha.enterprise.execute( siteKey, { action } )
	);
} );
