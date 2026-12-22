# Barrio Suite: cosa resta aperto

Aggiornato il 22 dicembre 2026, con la 1.0.0. Tutte le fasi dei piani (Forms, SEO, gli otto moduli, lo schema GraphQL e
Dati aziendali, le aggiunte dal primo sito, il modulo Colonne) sono nel codice, e gli audit sono chiusi con le loro
scelte. Qui resta solo ciò che chiede un sito o un servizio vero, o un lavoro nuovo. Le regole del progetto sono in
[docs/development.md](docs/development.md).

## Da provare su un sito o un servizio vero

Mai provati: i servizi veri, WPML e ACF PRO attivi, un frontend headless reale, Nginx, PHP-FPM, LiteSpeed e un proxy
https veri, Firefox, Safari e gli screen reader veri. WooCommerce, Gutenberg, ACF gratuito, WPGraphQL, MCP Adapter e i
plugin SEO più usati sì.

- **Google**, con un service account vero:
  - Vertex AI: API attiva e ruolo Vertex AI User, l'endpoint `global`, la lista dei modelli, i tempi dei modelli che
    ragionano (timeout di 60 secondi, a volte oltre il `max_execution_time` di PHP), quali Gemini accettano immagini,
    i tempi per 500 immagini in massa;
  - Places: un Place ID vero, con l'API abilitata nel progetto, e lo schema degli orari al Rich Results Test. I termini
    di Google limitano la copia dei dati di Places: gli orari si riscrivono ogni notte e nel sito hanno accanto "Google
    Maps", ma restano salvati; chi non lo vuole li scrive a mano;
  - GA4: il ruolo Visualizzatore deve bastare per la Data API e per `accountSummaries`; i token di una pagina
    (`returnPropertyQuota`; quota di 200.000 al giorno e 40.000 l'ora per proprietà); con fusi diversi tra proprietà
    e sito il limite "ieri" di Personalizzato può spostarsi di un giorno; con Google Signals le righe nascoste;
    `url_to_postid()` con i percorsi di WPML e del frontend headless;
  - reCAPTCHA Enterprise: una chiave del dominio e i punteggi. Se Google non risponde l'invio non passa (503).
- **Mailchimp**, con un'audience di prova: iscrizione con il double opt-in, tag di consenso, e i merge field di tipo
  data, che potrebbero rifiutare le date nel formato del sito.
- **HubSpot**, con un form di prova: un invio vero su `api.hsforms.com` anche da un account EU, il consenso e
  l'iscrizione registrati sul contatto, `hutk` che lega l'invio alle visite (anche da un frontend headless).
- **WhatsApp**, con l'instradatore su un hosting vero e un numero di prova: il modello di utilità approvato da Meta,
  con i due pulsanti nell'ordine (Collega, Non sono io); pulsanti, liste, carosello e `typing_indicator` accettati da
  Meta; la versione `v27.0` della Graph API (`whatsapp-router/src/Meta.php`); la richiesta a sé stesso
  (`Queue::kick()`) e WP-Cron sull'hosting dell'instradatore; `is_ssl()` dietro un proxy (`Signature.php`), che
  altrimenti rifiuta le richieste (un avviso lo dice, nella pagina dell'instradatore e nella card del sito); un
  messaggio senza numero di telefono, di chi ha uno username (`from_user_id`); un passo lungo della chat entro i 120
  secondi (`Sites.php`); i messaggi che WhatsApp non consegna (stato `failed`) nel log degli errori dell'instradatore; i
  limiti dei messaggi di collegamento.
- **Updater da GitHub** (`main`): la prima release vera su un sito di prova, anche il giro notturno.
- **Migrazione su un sito reale**: con WPML le lingue delle registrazioni e le etichette delle checkbox;
  con un frontend headless le chiavi dei campi rinominate (un nome scritto a mano nel codice va aggiornato); gli
  shortcode nei file del tema, che la migrazione non tocca; `<head>` e GraphQL di cinque pagine uguali prima e dopo,
  tranne le correzioni previste. Di un prototipo modificato sul server sono ipotesi le chiavi dei contatti per sede
  (`sede_telefoni`, `sede_email`, `sede_op_telefoni`, `sede_op_email`), `multiple` nei campi e i valori della select
  multipla uniti da `|`: se sono diverse, gli avvisi della prova a vuoto le nominano. Se il frontend chiama GraphQL
  dal browser, il prototipo gli dava gli header CORS (`SUITE_BARRIO_GRAPHQL_ALLOWED_ORIGINS`), che Barrio Suite non
  ha. Le tabelle `wpb_*` del prototipo hanno le registrazioni vecchie con IP e user agent: si eliminano a mano, a
  verifica fatta. Un form interrotto dal tempo massimo (si prova con `set_time_limit( 1 )`) non deve lasciare copie
  dei file nella cartella protetta, e al rilancio deve passare.
- **Frontend headless**: su PHP-FPM o LiteSpeed chi salva un contenuto non deve aspettare la risposta del frontend
  (`fastcgi_finish_request()`, `litespeed_finish_request()`), e gli altri plugin collegati a `shutdown` devono
  continuare a funzionare; con un token sbagliato la card deve mostrare l'errore 401 finché una chiamata non riesce.
- **WPML vero**: Ordinamento (la modale elenca le voci di tutte le lingue; decidere se copiare l'ordine alle
  traduzioni); l'alt per lingua con la traduzione dei media; `seo` e `hbSeoSchema` usano i testi predefiniti nella
  lingua della richiesta, non del contenuto. Per gli ultimi due il filtro della lingua di un contenuto c'è
  (`barrio_post_language`, `I18n::post()`): resta da usarlo. Duplica: una copia in una lingua diversa da quella
  dell'admin, anche di un duplicato sincronizzato e di una traduzione indipendente, deve avere la lingua
  dell'originale e un gruppo di traduzione suo (`wpml_set_element_language_details`), senza il meta
  `_icl_lang_duplicate_of` e senza toccare lingua, meta o legami dell'originale; solo se non è così, un aggancio
  nell'estensione WPML.
- **Hosting dei clienti**: versione di MySQL o MariaDB e InnoDB all'attivazione; dietro un proxy che non riscrive
  `REMOTE_ADDR` il limite dei messaggi del chatbot (`visitor_messages`) vale per tutto il sito. Quello dei form non c'è
  se l'indirizzo è privato; con Cloudflare senza `mod_remoteip` vale ancora per tutti, e un avviso in Barrio lo dice con
  il rimedio; su Nginx la cartella
  protetta dei file senza `.htaccess`; `llms-full.txt` deve stare in `max_allowed_packet`, altrimenti si rigenera a
  ogni richiesta. Lo staging di SiteGround: se imposta `WP_ENVIRONMENT_TYPE` (altrimenti va scritto in `wp-config.php`
  della copia) e se il push verso la produzione porta con sé `wp-config.php`: in quel caso la produzione smetterebbe
  di mandare email, con l'avviso "test copy" in Barrio. Per Codice del tema degli agenti AI: il sito deve poter
  chiamare se stesso (Salute del sito), altrimenti i file PHP non si scrivono; "Disabilita l'editor di temi e plugin"
  di SiteGround Security accende `DISALLOW_FILE_EDIT` e il gruppo sparisce, con l'avviso nella card Strumenti.
- **Temi dei clienti**: un tema senza `title-tag` stampa il suo `<title>`; nei temi classici senza `wp_body_open` il
  banner arriva da `wp_footer` e non deve coprire l'header; con la cache di pagina un popup o un banner nuovo si vede
  quando la cache scade.
- **Blocchi**: prima di usare il modulo su un sito, contare i blocchi registrati solo in JavaScript
  (`wp.blocks.getBlockTypes()` meno `GET /wp/v2/block-types`): con un solo blocco spento un ruolo li perde tutti.
  Sul prototipo, prima di migrare: con la lista di default un elenco non dovrebbe poter avere voci, e un paragrafo
  colorato da un amministratore dovrebbe essere "contenuto inatteso" per un editor.
- **Ordinamento**: nel Query Loop, negli ordini diversi da quello manuale resta la scelta del blocco; WPGraphQL chiede
  `name` di default per i termini; la lista gerarchica di `edit-tags.php` resta giusta.
- **Colonne**: le chiavi delle colonne di WooCommerce, WPML e dei plugin più comuni contro il pattern di `column_key`
  (lettere, cifre e `_.:-`, [database.md](docs/database.md#modulo-colonne)): una chiave diversa fa rifiutare il
  salvataggio della lista; i tempi dell'elenco dei meta su un sito con molti contenuti, e di una lista da 100 righe con
  colonne ACF di relazioni e gallerie; la migrazione dal prototipo di una lista con un'altra colonna principale (i
  prodotti di WooCommerce hanno `name`: il `title` migrato lì non c'è, e `name` finirebbe in fondo).
- **Agenti AI**: un'immagine con un indirizzo esterno in una bozza (`<img src="https://…">`) non chiede Conferma nella
  chat: chi apre la bozza chiama quell'indirizzo. Con Secure Custom Fields il valore di un campo immagine torna agli
  strumenti come oggetto invece che come ID.
- **Contenuti riservati**: SEO e Chatbot usano solo ciò che vede un visitatore anonimo, provato con sette plugin di
  iscrizioni. Una pagina protetta solo da un reindirizzamento (`template_redirect`) non la riconoscono: lì si
  spegne "Mostra nei risultati di ricerca" nel pannello SEO, e per il chatbot si usa il filtro `barrio_chatbot_source`.
- **Browser e accessibilità**: il `<dialog>` del popup su Safari e con VoiceOver; Firefox; il builder dei form dal
  telefono (sotto i 1100 px ogni tocco su un campo porta al pannello delle proprietà); a 360px, con una chiave Google
  collegata, "Sostituisci chiave" e "Rimuovi chiave" uno sotto l'altro dentro la card.
- **Estensioni su WordPress.org**: si mandano dopo l'approvazione del core, con i nomi di oggi, tutte tranne la
  migrazione e WhatsApp, che restano zip da caricare a mano: per questo tengono `load_plugin_textdomain()`, le loro
  traduzioni e `set_time_limit()`, e il termine "whatsapp" che Plugin Check segnala in `barrio-suite-whatsapp` non
  conta. Nelle altre segnala il termine "wp" negli slug `barrio-suite-wpml` e `barrio-suite-wpgraphql` e
  `$barrio_module` nell'estensione WPGraphQL, e la revisione può fermarsi sul marchio ACF di `barrio-suite-acf`: si
  rinominano solo se lo chiede.
- **Altro**: PageSpeed Insights su un sito pubblico con Prestazioni acceso; il CSV delle registrazioni con l'Excel dei
  clienti; `legalName` e `taxID` al validatore di schema.org e al Rich Results Test; le tre proprietà sperimentali di
  `FormTokenField` nel blocco Dati aziendali, a ogni versione di WordPress, e `__experimentalShowHowTo` nel pannello SEO
  (`modules/seo/assets/src/editor/Panel.js`), deprecata dalla 7.1: diventa `help=""` quando il minimo sarà 7.1.

## Da scrivere

- Le estensioni MailUp (la migrazione salva già le impostazioni per form) e Turnstile, con gli hook di reCAPTCHA.

## Funzionalità suggerite

Proposte, non difetti: funzioni piccole dei plugin che Barrio Suite sostituisce. L'ultima colonna dice dove si scrivono
e quanto costano.

| Id | Funzione | Da | Perché serve | Dove e quanto |
|---|---|---|---|---|
| F-1 | URL canonico per contenuto | Yoast SEO, Rank Math | Per i contenuti doppi o ripubblicati; senza, la migrazione da Yoast perde quei valori | Un meta, `Meta`, il filtro `get_canonical_url` e un campo nel pannello: circa 25 righe. Da decidere se un contenuto con il canonico altrove esce dalla sitemap |
| F-6 | Precompilare un campo visibile da un parametro dell'URL | Gravity Forms, WPForms | Link da newsletter o pagine prodotto che aprono il form già compilato | `param`, oggi solo del tipo `hidden`, nello schema di `text`, `email`, `tel` e `number`: circa 8 righe |
| F-7 | Dati `Article` per gli articoli | Yoast SEO | Data e autore degli articoli per Google | 2 righe in `Head.php` e circa 12 in `Schema::graph()` |
| F-8 | I file nell'esportazione dei dati personali | WordPress | Oggi l'esportazione ha solo il nome del file, che si scarica dal dettaglio della registrazione | Nello ZIP con l'azione `wp_privacy_personal_data_export_file_created`, se un cliente lo chiede |
| GF-1 | Tipografia, colore, allineamento e classe del blocco Dati aziendali | WordPress (block supports) | La riga legale del footer è quasi sempre piccola e centrata: oggi serve un Gruppo intorno | `supports` in `block.json` e `get_block_wrapper_attributes()` solo per il blocco: circa 10 righe. Il test "blocco e shortcode danno lo stesso HTML" va riscritto |
| GF-2 | Fascia di prezzo (`priceRange`) nello schema dell'attività | Yoast Local SEO, Rank Math Local SEO | Chi migra da quei plugin la perde | Un campo in SEO → Organizzazione e una riga in `Schema::organization()`: circa 12 righe |
| GF-3 | `breadcrumbs { text url }` nel campo `seo` di GraphQL | WPGraphQL Yoast SEO Addon | Un frontend headless mostra il percorso senza ricostruire la gerarchia | Rendere riusabile l'elenco di `Schema::breadcrumb()`: circa 20 righe. Solo se un frontend lo usa |
| GF-4 | Reindirizzare le pagine pubbliche di WordPress al frontend | FaustWP ("Enable public route redirects") | Su un sito headless il dominio di WordPress mostra lo stesso contenuto del frontend | Un interruttore nella card Frontend headless e un `template_redirect` nell'estensione, con `barrio_frontend.url`: circa 15 righe |
| GF-5 | "Genera" accanto al token di revalidation | FaustWP (la Secret Key si genera e si rigenera) | Evita token deboli scritti a mano | `crypto.getRandomValues` in `Frontend.js`: circa 8 righe |
| GF-6 | Numero massimo di scelte per checkbox e select multipla | WPForms ("Choice Limit") | "Scegli al massimo 3" è una richiesta comune nei form di iscrizione | Un intero `max_choices` nello schema, un controllo in `FieldTypes::validate()` e in `form.js`: circa 15 righe e una stringa |
| GF-7 | `contactPoint` nello schema dell'organizzazione, dai contatti per sede | Rank Math (Local SEO, "Phone Numbers" con il tipo) | Oggi i contatti per sede non arrivano al JSON-LD: `Schema::organization()` usa solo il telefono dell'azienda | Circa 8 righe in `Schema::organization()` e un test; da provare al Rich Results Test |
| CF-1 | Colonne nella lista dei commenti | Admin Columns Pro | Chi modera molti commenti vuole vedere e filtrare il contenuto, l'autore o un meta | Una lista `comments`: il CHECK di `list_key` (una migrazione), gli hook dei commenti (`manage_edit-comments_columns`, `manage_comments_custom_column`, `comments_clauses`) e le colonne nostre; formati, filtri ed estensioni restano quelli |
| CF-2 | Filtri salvati | Admin Columns Pro ("Segments") | Le stesse viste filtrate di una lista grande, ogni giorno | I filtri sono già nell'indirizzo: oggi si salva il link. Una tabella di filtri con nome per lista e un menu nel pannello Filters |
| CF-3 | Larghezza delle colonne | Admin Columns Pro | In una lista con molte colonne le più strette si leggono male (una lista salvata ha `table-layout: auto`) | Una colonna `width` in `barrio_columns` (migrazione e CHECK), un campo nella riga della modale, una regola CSS per colonna nella lista |
| CF-4 | Esportare la lista in CSV | Admin Columns Pro | Un elenco filtrato da mandare o da aprire in Excel | Una rotta che rifà la query della lista con le colonne scelte e i filtri, e le celle in testo con i formati di `Cells` |
| CF-5 | Altre colonne di WordPress (parole, tempo di lettura, permalink…) | Admin Columns Pro | Su richiesta di un sito | Una sorgente in `Sources` ciascuna: poche righe l'una |

Valutate e non proposte: i merge tag nel messaggio di conferma (i frontend headless li mostrerebbero grezzi), precedente
e successivo nell'ordine manuale, "una volta per visita" per i popup, `fullHead` in GraphQL, i block bindings per i dati
aziendali. Da Admin Columns Pro: la modifica in linea e di massa (WordPress ha Modifica rapida e Modifica di massa), le
viste per ruolo o per utente (ognuno nasconde ciò che non vuole da Impostazioni schermata), l'ordine predefinito della
lista (si scontrerebbe con Ordinamento), lo scorrimento orizzontale, importare ed esportare le impostazioni, le
integrazioni oltre ACF (i meta di WooCommerce sono campi personalizzati, le sue colonne colonne della lista). Dal
prototipo non si portano Accessibilità, il generatore di campi ACF (i campi li crea la chat degli agenti AI) e quello
di Privacy e Cookie Policy.
