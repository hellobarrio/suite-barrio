// I dati, i link della pagina Form e lo shortcode, usati dalle sue schede e dalla Bacheca.

// Forms\Admin::data(). Tutte le pagine sono in un solo bundle: con il modulo spento manca, le sue
// pagine non si aprono e i valori vuoti bastano al codice che li legge mentre il bundle si carica.
export const formsData = window.barrioAdmin.forms ?? {
	types: {},
	presets: {},
	integrations: {},
};

export const pageUrl = ( params = {} ) =>
	'?' + new URLSearchParams( { page: 'barrio-forms', ...params } );

export const entriesUrl = ( params ) =>
	pageUrl( { tab: 'entries', ...params } );

export const shortcode = ( id ) => `[barrio_form id="${ id }"]`;
