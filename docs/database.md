# Database di Barrio Suite

Le regole valgono per il core, ogni modulo e le estensioni. Prima il modulo Forms, che ha lo schema più grande, poi un
capitolo per ogni altro modulo e, in fondo, le opzioni del core e delle estensioni.

Lo schema dei form è in [`modules/forms/migrations/0001_initial.php`](../modules/forms/migrations/0001_initial.php), più le
impostazioni per form delle integrazioni in [`0003_integrations.php`](../modules/forms/migrations/0003_integrations.php)
(la `0004` toglie `form_versions.created_by` ed `entries.user_id`, che nessuno leggeva; la `0005` sposta i file inviati
da `uploads/barrio-forms-private` alla cartella del plugin)
(la `0002` assegna le capability): quella è la fonte di verità, qui ci sono le ragioni e le regole per usarlo.
I test che dimostrano ogni vincolo sono in [`tests/Integration/SchemaTest.php`](../tests/Integration/SchemaTest.php)
e girano in CI su MySQL 8.0 e MariaDB 10.5.

```mermaid
erDiagram
  FORMS ||--o{ FORM_I18N : "testi di invio"
  FORMS ||--o{ FORM_NOTIFICATIONS : "notifiche"
  FORM_NOTIFICATIONS ||--|{ FORM_NOTIFICATIONS_I18N : "testi"
  FORMS ||--o{ FORM_INTEGRATIONS : "integrazioni"
  FORM_INTEGRATIONS ||--o{ FORM_INTEGRATIONS_I18N : "impostazioni tradotte"
  FORMS ||--|{ FORM_VERSIONS : "versioni"
  FORM_VERSIONS ||--|{ FORM_FIELDS : "campi"
  FORM_FIELDS ||--|{ FORM_FIELDS_I18N : "testi"
  FORM_VERSIONS ||--o{ ENTRIES : "compilata come"
  ENTRIES ||--o{ ENTRY_VALUES : "valori"
  FORM_FIELDS ||--o{ ENTRY_VALUES : "di quale campo"
  ENTRIES ||--o{ ENTRY_FILES : "file"
  FORM_FIELDS ||--o{ ENTRY_FILES : "di quale campo"
  ENTRIES ||--o{ ENTRY_NOTES : "storico"
```

## Regole

- **InnoDB, charset di WordPress**, date `DATETIME` in UTC scritte da PHP (`gmdate()`), mai `DEFAULT CURRENT_TIMESTAMP`.
- **Identificatori in `utf8mb4_bin`** (`status`, `field_key`, `type`, `slug`, `lang`, `stored_path`, `source`, `level`): con la
  collation di WordPress, che ignora le maiuscole, `CHECK (status IN ('active', …))` accetterebbe `'Active'` e
  un'espressione regolare `'^[a-z]…'` accetterebbe `'Email'`. Non `ascii_bin`: con due charset nella stessa tabella `wpdb` la tratta
  come ASCII e rifiuta qualsiasi query scritta a mano che contenga testo non ASCII.
- **Una colonna per ciò che si interroga, JSON (con `CHECK JSON_TYPE = 'OBJECT'`) per la configurazione** letta e
  scritta in blocco: `config` e `conditions` dei campi, `conditions` delle notifiche, `options` dei testi, `settings`
  e `conditions` delle integrazioni. Quando il contenuto lo definisce un'estensione (il tipo di un campo, le
  impostazioni di un'integrazione) si valida in PHP con lo schema che l'estensione registra. In PHP il
  JSON vuoto si scrive come `{}`: `json_encode([])` darebbe `[]`, che il CHECK rifiuta. L'ordine delle chiavi di un
  oggetto JSON non si conserva (MySQL le riordina): ciò che ha un ordine è una lista. Per questo le etichette delle
  scelte (`options`, `{valore: etichetta}`) seguono l'ordine dei valori in `config`.
- **Testi in tabelle `_i18n`, una riga per lingua compresa la principale**: nessun testo ha una lingua implicita, e
  cambiare la lingua principale in WPML non rende sbagliato nessun dato. NULL in una colonna facoltativa vuol dire
  "valore standard" (per esempio il messaggio di errore di WordPress tradotto), mai "eredita da un'altra lingua".
  Che ogni campo e ogni notifica abbiano almeno una riga di testi lo garantisce `FormRepository`: nessun vincolo SQL
  impone l'esistenza di un figlio.
- **Privacy by default**: si salva solo ciò che serve al form. Niente IP, user agent, referrer o titolo della pagina;
  `source_url` è senza query string e frammento, che possono contenere dati personali o identificativi di
  tracciamento (`be_url_chk`). Una raccolta in più, se servirà, arriverà come opzione disattivata di default.
- **Foreign key sempre**: `CASCADE` verso i figli puri, `RESTRICT` dove c'è un file su disco o un dato storico.
  Nessuna FK verso le tabelle di WordPress, che sui siti vecchi possono essere MyISAM e non conoscono i nostri
  vincoli: `entry_notes.user_id` si azzera sull'hook `deleted_user`.
- **Insiemi chiusi due volte**: CHECK nel database ed `enum` PHP (`FormStatus`, `NoteLevel`, `RedirectCode`, `Format`, `DateStorage`, `LogStatus`, `Channel`, `ObjectType`, `SourceType`) o lista (`AiUsage::FEATURES`); un test verifica che coincidano.
- **Nei CHECK niente `REGEXP`**: si scrive `REGEXP_INSTR(colonna, '…') > 0` (`= 0` per `NOT REGEXP`). MySQL salva
  `REGEXP` come `regexp_like()`, che MariaDB non ha: il dump di un sito su MySQL (un backup, Duplicator) non si
  importava su MariaDB, e le tabelle con quei vincoli mancavano. `REGEXP_INSTR` c'è in tutti e due, come le altre
  funzioni dei CHECK (`JSON_TYPE`, `JSON_LENGTH`, `CHAR_LENGTH`, `LENGTH`, `TRIM`). Le migrazioni `portable_checks` di
  form, SEO, popup, banner, colonne e agenti AI rifanno i vincoli di prima con `Db::recheck()`, e un test rifiuta un
  CHECK con `REGEXP`.
- **Nomi dei vincoli con il prefisso delle tabelle** (`wp_bf_status_chk`), perché in MySQL sono unici per database.
  MySQL accetta nomi fino a 64 caratteri, e il più lungo è quello della tabella `{prefisso}barrio_form_notifications_i18n`:
  il prefisso può avere al massimo 34 caratteri.
- **Solo i Repository scrivono SQL**, sempre con `$wpdb->prepare()` (`%i` per i nomi), e passano da `Db`, che trasforma
  ogni errore del database in un'eccezione. Anche le clausole che un modulo aggiunge alle query di WordPress
  (`posts_clauses`, `terms_clauses`) sono SQL: stanno nel suo Repository (`OrderRepository::term_clauses()`,
  `AltRepository::sort()`, `ListRepository` di Colonne). Fuori dai Repository solo il sistema del core, che non tocca i
  dati dei moduli: il lock del `Migrator` (`GET_LOCK`), i controlli di `Requirements` (versione del database, InnoDB) e
  la disinstallazione (`Uninstall`, l'elenco e il `DROP` delle tabelle `barrio_*`), sempre con `prepare()`. `AiUsage` è
  il Repository di `ai_usage`, la tabella del core; il chatbot ci legge le sue domande senza risposta.
- **Ogni scrittura su più tabelle è in `Db::transaction()`**. Dentro un'altra transazione, o con autocommit spento
  come nei test di WordPress, usa un savepoint: `START TRANSACTION` confermerebbe la transazione già aperta.
- **Registrazioni immutabili**: dopo l'invio cambiano solo `is_read` e le note.

## Cosa si versiona

Si versiona ciò che il visitatore legge prima di inviare: i campi e i loro testi (`form_fields`, `form_fields_i18n`).
Ogni registrazione punta alla versione compilata, quindi etichette, scelte e testo del consenso restano esattamente
come erano, in tutte le lingue: vale come prova del consenso.

Il resto è configurazione corrente e si sostituisce a ogni salvataggio: i testi di invio e di conferma
(`form_i18n`), che il visitatore vede dopo l'invio, le notifiche, il cui rinvio deve usare la configurazione
corretta (un destinatario sistemato), non quella di allora, e le integrazioni (`form_integrations`): una per
estensione e per form, con le impostazioni traducibili in `form_integrations_i18n`, una riga per lingua solo se
ne ha. Lo `slug` è aperto come il tipo dei campi; le righe di un'estensione disattivata restano e tornano valide
quando la si riattiva.

`FormRepository::save()`:

1. `SELECT … FOR UPDATE` sulla riga del form: i salvataggi dello stesso form avvengono uno alla volta.
2. Se la versione corrente non è quella da cui è partito chi salva, risponde `409` senza scrivere nulla. Il numero
   di versione è il blocco ottimistico, quindi ogni salvataggio crea una versione, anche se cambiano solo testi o notifiche.
3. Sostituisce testi del form, notifiche e integrazioni (le loro traduzioni seguono in CASCADE).
4. Inserisce la versione `corrente + 1` con campi e testi.
5. `DELETE IGNORE` delle versioni sostituite da più di una settimana: quelle usate da registrazioni restano, perché
   il RESTRICT di `entries` fa fallire la loro cancellazione e `IGNORE` passa alla riga successiva. Così è il database
   a decidere quali versioni sono in uso, anche con un invio in corso nello stesso momento.

Una versione sostituita resta per una settimana anche senza registrazioni, contata da quando è nata la successiva: una
pagina in cache la mostra ancora, e l'invio la usa (`_barrio_version`, `Submission::version()`), così chi compilava
non deve ricaricare la pagina, che dalla cache tornerebbe uguale, anche dopo più salvataggi di fila. Finché non ha
registrazioni non dà colonne a Registrazioni (`FormRepository::versions()`). Un invio con una versione sostituita da
più di una settimana, o già eliminata, si rifiuta (409, `barrio_form_outdated`) e non salva niente: la registrazione
proverebbe testi che il visitatore non ha letto, come quello di un consenso. Le versioni scadute si eliminano al
salvataggio successivo del form.

`field_key` identifica lo stesso campo tra le versioni (HTML, GraphQL, merge tag, export); l'`id` cambia a ogni versione.

Form, testi, notifiche, integrazioni e versione corrente si leggono con 9 query e restano nella object cache
(gruppo `barrio_forms_{versione del plugin}`, così dopo un aggiornamento non torna un oggetto vecchio) fino al
salvataggio successivo, al massimo per un giorno.

## Catena delle cancellazioni

| Cosa | Comportamento |
|---|---|
| Form con registrazioni | Bloccato (RESTRICT di `entries` sulla versione). `FormRepository::delete()` risponde `409`: prima si cancellano le registrazioni |
| Form senza registrazioni | Testi, notifiche, integrazioni, versioni, campi e relative traduzioni seguono in CASCADE |
| Registrazione con file | Bloccata con un DELETE diretto (`befi_entry_fk`). `EntryRepository::delete()` elimina i file dal disco, poi le righe dei file, poi la registrazione; valori e note seguono in CASCADE |
| Versione usata da registrazioni | Bloccata (`be_version_fk`) |
| Campo con valori o file | Bloccato (`bev_field_fk`, `befi_field_fk`) |

Vincoli affidati al codice, perché il database non sa esprimerli:

- i valori e i file di una registrazione appartengono a campi della sua versione: lo controlla l'unico punto di
  scrittura, `EntryRepository::create()` (test in `EntryRepositoryTest`); nel database servirebbe una FK a tre
  colonne su ogni valore;
- ogni campo e ogni notifica hanno almeno una riga di testi: `FormRepository` (test in `FormRepositoryTest`);
- le impostazioni di un'integrazione rispettano lo schema della sua estensione, e ogni integrazione compare una
  volta per form (anche la UNIQUE `form_slug` lo vieta, ma con un errore del database): `FormRepository` con
  `Integrations::check()` (test in `IntegrationsTest`).

## Query e indici

Misurate con 100.000 registrazioni (5 form, 2 versioni ciascuno, testi in italiano e inglese, ~700.000 valori),
generate da `npm run seed -- --entries=100000`. `EXPLAIN` su MariaDB 12.3:

| Uso | Query | Indice usato |
|---|---|---|
| Versione corrente | `forms` JOIN `form_versions … ORDER BY version DESC LIMIT 1` | `PRIMARY` + `form_version` (coprente) |
| Testi del form | `form_i18n WHERE form_id = ?` | `PRIMARY` |
| Notifiche e testi | `WHERE form_id = ? ORDER BY position`, JOIN `form_notifications_i18n` | `form_position`, `PRIMARY` |
| Integrazioni e impostazioni tradotte | `WHERE form_id = ? ORDER BY id`, JOIN `form_integrations_i18n` | `form_slug` (poche righe per form), `PRIMARY` |
| Campi e testi | `WHERE version_id = ? ORDER BY position`, JOIN `form_fields_i18n` | `version_position`, `PRIMARY` |
| Elenco registrazioni | `WHERE form_id = ? ORDER BY created_at DESC, id DESC LIMIT 20 OFFSET ?` | `form_created`, senza filesort |
| Ricerca libera | `EXISTS (SELECT 1 FROM entry_values WHERE entry_id = e.id AND value LIKE '%…%')` | `PRIMARY` di `entry_values` per registrazione: ~100 ms a query su 20k registrazioni (il totale e la pagina sono due query) |
| Ordinamento per campo | `LEFT JOIN entry_values` sui `field_id` della chiave in tutte le versioni, `position = 0`; per un campo file `LEFT JOIN` sul primo `original_name` di `entry_files` (`GROUP BY entry_id`); `ORDER BY COALESCE(value, nome del file)` | `PRIMARY` + filesort, ~130 ms su 20k registrazioni |
| Badge "non lette" | `COUNT(*) WHERE form_id = ? AND is_read = 0` | `form_read` (coprente) |
| Dettaglio | `entry_values WHERE entry_id = ?` JOIN `form_fields` | `PRIMARY`, `PRIMARY` |
| Ricerca GDPR per email (`EntryRepository::by_email()`) | `form_fields WHERE type = 'email'` JOIN `entry_values … value = ?` | scansione di `form_fields` (poche righe) + `field_value` |
| Retention (`EntryRepository::delete_older_than()`) | `WHERE created_at < ? ORDER BY created_at LIMIT 200` | `created` (coprente). Non `ORDER BY id`: con molte righe vecchie richiede un filesort su tutte |
| Export CSV | `WHERE form_id = ? AND (created_at > ? OR (created_at = ? AND id > ?)) ORDER BY created_at, id LIMIT 500` | `form_created`; 20k righe (6 MB) in ~1 s via HTTP |
| Conteggi per form | `GROUP BY form_id` | `form_read` (coprente, il più piccolo) |
| Lingue dei form nell'elenco (`FormRepository::all()`) | `UNION` dei testi del form, delle notifiche e dei campi della versione corrente (`MAX(version)` per form) | scansione di `form_i18n` e delle notifiche (poche righe), `form_version` e `version_position` (coprenti), poi `PRIMARY` |

Spazio occupato con quei dati: `entries` 9,5 MB + 16 MB di indici, `entry_values` 52 MB + 43 MB di indici. Le
definizioni sono trascurabili: una versione con 10 campi in 2 lingue sono 31 righe, e restano solo le versioni usate e quelle sostituite da meno di una settimana.

### Perché non uno snapshot JSON per registrazione

Alternativa valutata: definizioni modificabili senza versioni e, in ogni registrazione, un JSON con tipo, etichetta,
valore ed etichette delle scelte di ogni campo. Misurata sugli stessi dati (MariaDB 12.3, buffer pool di 128 MB,
etichette italiane realistiche):

| Operazione | Versioni + `entry_values` | Snapshot JSON |
|---|---|---|
| Spazio | 124 MB | 133 MB (il 78% del JSON sono etichette e chiavi ripetute) |
| Elenco, prima pagina | 0,2 ms | 0,1 ms |
| Filtro per valore, totale per la paginazione | 1,2 ms | 240–300 ms |
| Statistiche di una checkbox | 69 ms | ~390 ms (`JSON_TABLE` non esiste su MariaDB 10.5) |
| Ricerca GDPR per email, tutti i form | 0,1 ms | ~850 ms |
| Lettura completa per l'export (20k) | 75 ms | 310 ms |

Lo storico è fedele in entrambi i modelli, ma lo snapshot lo copia in ogni riga e trasforma in scansioni complete le
query sui valori, che crescono in modo lineare (~9 s per la ricerca GDPR a 1 milione di registrazioni). Un indice sui
valori dentro il JSON esiste solo su MySQL (indici multi-valore), non su MariaDB.

## Operazioni

- **Backup e ripristino**: `mysqldump` (e `wp db export`) salva FK e CHECK; nel ripristino i controlli FK sono
  disattivati, quindi l'ordine delle tabelle non conta. Provato su MySQL 8.0 e MariaDB 10.5 ripristinando il dump di
  tutte le 27 tabelle, con i dati, con il prefisso cambiato (`wp_` → `nx_`) nello stesso database: 20 FK e 103 CHECK
  per prefisso (form 14 e 24, popup 1 e 8, banner 1 e 6, redirect 5 CHECK, colonne 9 CHECK, agenti AI 1 e 20, chatbot 3
  e 28, `ai_usage` del core 3 CHECK), senza conflitti di nomi e funzionanti, con le FK ripristinate che puntano alle
  tabelle ripristinate. I vettori di `agents_embeddings` e `chatbot_chunks`, binari, tornano uguali byte per byte.
  MariaDB conta 12 CHECK in più per prefisso: i `JSON_VALID` che aggiunge da sola alle colonne JSON, con il nome della colonna, che lì è unico
  per tabella.
- **Cambio di prefisso con `RENAME TABLE`** (lo fanno alcuni plugin): InnoDB aggiorna da solo i riferimenti delle FK,
  ma i nomi dei vincoli restano con il prefisso vecchio; copiando con `CREATE TABLE … LIKE` MySQL li rinumera
  (`wp_barrio_forms_chk_1`). Una migrazione che rifà un CHECK passa quindi sempre da `Db::recheck()`, che trova il
  vecchio dal nome senza prefisso o dalle colonne che usa, mai da un `DROP CONSTRAINT` con il nome scritto. Resta il
  conflitto dei nomi se nello stesso database si installa un altro WordPress con il prefisso vecchio.
- **Da MySQL a MariaDB e ritorno**: il dump delle 27 tabelle con i dati fatto su MySQL 8.0 si importa su MariaDB 10.5
  senza errori, e quello di MariaDB 10.5 su MySQL 8.0: 20 FK e 103 CHECK da tutte e due le parti (su MySQL, dal dump di
  MariaDB, anche i suoi 12 `JSON_VALID`), stesse righe, vincoli funzionanti. Così passano anche i plugin di migrazione
  (Duplicator, WP Migrate), che copiano lo schema com'è. Anche un modulo spento migra il suo database
  (`Plugin::boot()`): le sue tabelle restano nel dump, e con i CHECK `REGEXP` di prima il dump non si importava. Il
  sito di origine va quindi aggiornato prima di fare il dump: uno fatto prima, o da una versione con quei CHECK, su
  MariaDB perde le tabelle che li hanno.
- **Una tabella che manca**: dopo un'importazione che non l'ha creata la versione del modulo dice che c'è, e la
  migrazione dopo si ferma su `Table doesn't exist` (errore 1146). Il `Migrator` allora ripete le migrazioni già fatte,
  che la ricreano vuota (`CREATE TABLE IF NOT EXISTS`; le altre non cambiano, e i ruoli tornano com'erano, perché le
  capability tolte dal sito non si ridanno), e riprova. I dati di quella tabella non ci sono: tornano solo importando
  di nuovo il sito. Provato su MariaDB 10.5 con il dump di MySQL 8.0 di un sito con SEO e agenti AI spenti dalla 0.1.3
  (mancano `redirects` e `agents_log`) e con quello di un sito rimasto tutto alla 0.1.3 (ne mancano 12): alla prima
  richiesta le 22 tabelle ci sono, con 17 FK e 72 CHECK.
- **Multisite**: tabelle per sito con `$wpdb->prefix`; il Migrator parte su ogni sito alla prima richiesta. Dopo
  `switch_to_blog()` su un sito senza le tabelle (mai visitato, o senza il plugin) `Db` dà un risultato vuoto invece di
  un'eccezione. Eliminando un sito dalla rete vanno via anche le sue tabelle (`Uninstall`), che WordPress lascerebbe:
  solo con il plugin attivo sul sito principale o in tutta la rete, perché altrove Gestione rete non lo carica.
  L'azzeramento degli utenti cancellati riguarda solo il sito corrente.
- **Ogni migrazione è compatibile con la versione precedente del plugin**: i file possono tornare indietro, il database
  no. Dopo un aggiornamento automatico WordPress apre la home, che fa partire le migrazioni, e se dà un errore fatale o
  non risponde entro 50 secondi rimette la versione di prima, che trova lo schema nuovo. Quindi una colonna nuova ha un
  default o accetta NULL, e ciò che la versione precedente legge o scrive (colonne, opzioni, valori di un CHECK) si
  toglie, si rinomina o si restringe solo in una versione dopo. Un lavoro che può superare i 50 secondi su un sito
  grande, come riscrivere tutte le righe, non sta nella migrazione: si fa a blocchi con WP-Cron.
- **Migrazioni che non toccano lo schema**: la `0002` assegna le capability ai ruoli (anche i ruoli sono dati del
  sito, nell'opzione `{prefisso}user_roles`). Passa dal Migrator per lo stesso motivo delle tabelle: arriva una
  volta sola su ogni sito, anche sui siti di un multisite con il plugin attivato in rete, dove l'hook di
  attivazione parte una volta sola. `add_cap()` riscrive i ruoli da ciò che la richiesta ha letto all'inizio: per
  questo il lock del Migrator è uno per sito, non per modulo, e chi lo ottiene rilegge opzioni e ruoli.
- **Utenti cancellati**: `deleted_user` azzera `entry_notes.user_id` ed elimina le conversazioni della chat
  (`agents_chats`, con i loro pezzi in `agents_embeddings`).

## Opzioni del modulo Forms

Le impostazioni di Form → Impostazioni sono tre opzioni, non in autoload (si leggono nell'admin, all'invio e nel
cron giornaliero), scritte solo da `PUT /settings` (`Api/RestAdmin.php`) con lo schema di ognuna:

- `barrio_forms_email` (`Notifications`): logo, colore d'accento, sfondo e piè di pagina delle email;
- `barrio_forms_privacy` (`Privacy`): `retention_days`, i giorni dopo cui il cron elimina le registrazioni (0: mai).
  Quelle con un file che non si può eliminare restano, senza fermare le altre, e gli amministratori vedono un avviso.
  Lo stesso cron toglie i file rimasti senza una riga da più di un giorno;
- `barrio_forms_integrations` (`Integrations`): le impostazioni globali delle integrazioni, `[slug => [nome => valore]]`,
  con i segreti (formato `password`) cifrati da `Crypto` e mai restituiti dalla REST ([hooks.md](hooks.md)).

## Modulo SEO

Una sola tabella, `redirects` ([`modules/seo/migrations/0001_redirects.php`](../modules/seo/migrations/0001_redirects.php);
la `0002` assegna `barrio_manage_seo` agli amministratori e `barrio_edit_seo` anche agli editor), con le regole
sopra. I suoi vincoli sono in `SchemaTest` come quelli dei form. Il resto dei dati SEO non ha tabelle: i meta
`_barrio_seo_*` di contenuti e termini, registrati con `register_post_meta` e `register_term_meta` e validati dalla
REST del core, e l'opzione `barrio_seo` (`modules/seo/src/Settings.php`). L'opzione è in autoload perché ogni pagina
del sito la legge intera: arriva con le altre opzioni, senza query in più. La crea vuota la migrazione `0003`, perché
un'opzione che non esiste costa una query a ogni richiesta.

- **`source`** è il percorso senza dominio, con la query string, in `utf8mb4_bin` perché gli URL distinguono le
  maiuscole: `/` all'inizio e nessuna `/` finale prima della query, tranne la radice (`br_source_chk`), così la
  UNIQUE non lascia passare `/a` e `/a/`. `VARCHAR(768)` sono i 3072 byte massimi di una chiave InnoDB.
- **`code`** è uno dei codici dell'enum `RedirectCode` (`br_code_chk`); un 410 e solo lui non ha `target`
  (`br_target_chk`), che è un percorso o un URL `http(s)` (`br_url_chk`).
- **`is_auto`** segna i redirect creati dal cambio di URL di un contenuto o di un termine; resta anche se poi si
  modificano a mano.
- Solo `RedirectRepository` legge e scrive la tabella; una sorgente già usata diventa un'eccezione di `Db`. La
  tabella di SEO → Redirect cerca anche nella sorgente senza distinguere le maiuscole
  (`COLLATE utf8mb4_unicode_ci` nella query).

## Modulo Blocchi

Nessuna tabella: un solo record, l'opzione `barrio_blocks` (non in autoload: si legge solo nell'editor e nella sua
REST), validata dallo schema della rotta `PUT /blocks`. `roles` ha per ruolo i blocchi spenti (non quelli ammessi:
un blocco nuovo resta disponibile) e le restrizioni `h1`, `styles`, `code`, `lock`, `panels`, sempre tutte; un ruolo
senza restrizioni e `administrator` non si salvano. Lo cambia la pagina di un ruolo in Barrio → Impostazioni → Ruoli,
che manda tutti i ruoli; la scheda Blocchi di Barrio → Funzionalità manda il resto, e ciò che una richiesta non manda
resta. `editors` ha per tipo di contenuto `blocks`, `classic` o `none` (assente: la scelta di WordPress);
`remote_patterns` e `openverse` sono accesi di default. Nessun dato nei contenuti: spegnere il modulo o una
restrizione riporta l'editor com'era.

## Modulo Ordinamento

Nessuna tabella. L'ordine dei contenuti è `menu_order` di `wp_posts`, il campo del core che usano già temi, menu e
WPGraphQL; quello dei termini è il meta `_barrio_order` (un intero), perché WordPress non ha un ordine dei termini.
Le posizioni partono da 1 e sono quelle dell'elenco intero, con i genitori prima dei figli: anche una query senza
gerarchia esce nell'ordine dell'albero, e un contenuto nuovo (`menu_order` 0) va in cima. Solo `OrderRepository` le
scrive:

- **Contenuti**: un solo `UPDATE … SET menu_order = FIELD(ID, …)`, atomico anche dove `wp_posts` non è InnoDB, che
  non tocca `post_modified` e non fa partire gli hook di salvataggio. Poi `clean_post_cache()`.
- **Termini**: `DELETE` e `INSERT` dei meta in una transazione. Dove `termmeta` non è InnoDB un errore tra le due
  lascia quei termini senza ordine (in fondo, per nome), non con un ordine a metà.

Nelle query l'ordine è un `LEFT JOIN` su `termmeta` (`terms_clauses`) e `orderby` di `WP_Query` (`pre_get_posts`):
nessuna query in più. L'opzione `barrio_ordering` (in autoload, la leggono le query del sito) elenca i tipi e le
tassonomie in ordine manuale; spegnerli lascia `menu_order` e i meta. La disinstallazione con i dati elimina i meta
`_barrio_order`; `menu_order` resta, perché è del core. La migrazione `0001` assegna `barrio_reorder` ai ruoli che
modificano i contenuti degli altri o gestiscono le categorie; la `0002` crea l'opzione vuota, così le query del sito
non la cercano a ogni richiesta.

## Modulo Testi alternativi

Nessuna tabella e nessun dato nuovo: l'alt è il meta del core `_wp_attachment_image_alt`, il titolo è `post_title`
dell'allegato. "Senza testo alternativo" è il meta assente o vuoto: un `NOT EXISTS` sull'indice `post_id` del core
(`AltRepository::missing()`), lo stesso per l'elenco e per il conteggio. Ordinare per alt, nome del file o contenuto a
cui l'immagine è allegata è un `LEFT JOIN` aggiunto alla query (`AltRepository::sort()`).
L'opzione `barrio_alt` (in autoload: le pagine leggono `in_content`) ha `on_upload`, `title` e `in_content` (il testo
della libreria dove un contenuto non ne ha), spenti di default, validati dallo schema della rotta `PUT /alt/settings`.
Dopo un caricamento resta, fino alla sua esecuzione, un evento singolo di WP-Cron (`barrio_alt_generate`), che spegnere
il modulo elimina. La migrazione `0001` assegna `barrio_generate_alt` ai ruoli con `upload_files` e crea l'opzione, con
`in_content` spento; la `0002` lo accende dove manca, cioè sui siti che avevano già il modulo, dove valeva sempre: lì la
`0001` era già passata.

## Modulo Popup

Due tabelle ([`modules/popups/migrations/0001_popups.php`](../modules/popups/migrations/0001_popups.php); la `0002`
assegna `barrio_manage_popups` agli amministratori e agli editor), con le regole sopra. I vincoli sono in `SchemaTest`.

```mermaid
erDiagram
  POPUPS ||--|{ POPUPS_I18N : "testi"
```

- **`popups`**: `is_enabled` (`bp_enabled_chk`), il periodo in UTC come i banner (`bp_period_chk`), `image_id`
  (`bp_image_chk`; NULL senza immagine, nessuna foreign key verso `wp_posts`: un'immagine eliminata si ignora) e
  `settings`, JSON letto e scritto intero (`bp_settings_chk`): nuova scheda e giorni dopo la chiusura. Una chiave
  tolta dopo (l'apertura, `trigger`) si scarta alla lettura. L'indice `enabled_ends` serve agli accesi non scaduti.
- **`popups_i18n`**: una riga completa per lingua, compresa la principale (`bpi_lang_chk`), con il titolo, mai vuoto
  (`bpi_title_chk`), il testo in HTML già filtrato (`wp_kses_post`; NULL senza testo), il testo del pulsante (NULL:
  quello standard) e il link, un percorso o un URL `http(s)` (`bpi_url_chk`). Un pulsante ha sempre un link
  (`bpi_button_chk`). CASCADE dal popup.
- Solo `PopupRepository` legge e scrive. Valida ogni scrittura con il suo schema JSON (anche `settings`, che il
  database vede solo come oggetto) e garantisce la riga della lingua principale (test in `PopupsTest`). Testi e popup
  si scrivono in una transazione.
- **Nel sito nessuna query**: come per i banner, gli accesi non scaduti stanno nel transient `barrio_popups_live`,
  svuotato da ogni scrittura, che fa partire `barrio_popups_changed`, con la revisione in `barrio_popups_revision` (la
  crea la `0004`). In tutte le pagine si apre il più recente tra
  quelli nel loro periodo. La data di chiusura sta solo nel browser (`localStorage`, `barrio_popups_{id}`).

## Modulo Banner

Due tabelle ([`modules/banners/migrations/0001_banners.php`](../modules/banners/migrations/0001_banners.php); la `0002`
assegna `barrio_manage_banners` agli amministratori e agli editor), con le regole sopra. I vincoli sono in `SchemaTest`.

```mermaid
erDiagram
  BANNERS ||--|{ BANNERS_I18N : "testi"
```

- **`banners`**: `is_enabled` e `new_tab` (`bb_enabled_chk`, `bb_tab_chk`) e il periodo in UTC, `starts_at` ed
  `ends_at` (NULL: senza inizio o senza fine; la fine dopo l'inizio, `bb_period_chk`). Lo stato (spento,
  programmato, attivo, scaduto) si calcola dal periodo e non si salva. L'indice `enabled_ends` serve agli accesi non
  scaduti.
- **`banners_i18n`**: una riga completa per lingua, compresa la principale (`bbi_lang_chk`), con il testo, mai vuoto
  (`bbi_text_chk`), e il link, un percorso o un URL `http(s)` (`bbi_url_chk`); NULL vuol dire che il banner non è un
  link. CASCADE dal banner.
- Solo `BannerRepository` legge e scrive. Valida ogni scrittura con il suo schema JSON e garantisce la riga della
  lingua principale, che nessun vincolo SQL impone (test in `BannersTest`). Testi e banner si scrivono in una
  transazione.
- **Nel sito nessuna query**: gli accesi non scaduti, con i testi, stanno nel transient `barrio_banners_live`, senza
  scadenza e quindi in autoload (vuoto con zero banner), con la versione del plugin e la revisione dei dati: dopo un aggiornamento che cambia
  la forma delle righe si rilegge. La revisione (`barrio_banners_revision`, in autoload, creata dalla `0004`) cambia a ogni
  scrittura e si legge prima delle righe: una visita che legge le righe mentre se ne salva una non lascia nel transient
  quelle vecchie. Senza un cambio di versione questo non scatta: una modifica alla forma delle
  righe porta una migrazione con `delete_transient( 'barrio_banners_live' )` e `delete_transient( 'barrio_popups_live' )`. Ogni scrittura lo elimina e fa partire `barrio_banners_changed`. Le letture e il
  transient sono di `src/Database/PeriodRepository.php`, comune a popup e banner. Il sito mostra il più recente tra quelli nel loro periodo; quelli scaduti dopo li scarta
  PHP. La disinstallazione con i dati elimina il transient con le tabelle.

## Modulo Orari

Nessuna tabella: un solo record, letto intero da ogni blocco. L'opzione `barrio_hours` (in autoload: la leggono il
blocco e `init`, che programma WP-Cron) ha `source` (`manual` o `google`), `place_id`, `week` (giorni ISO da 1 a 7,
ognuno con le sue fasce `{open, close}` in `HH:MM`), `exceptions` (`{from, to, hours, note}`, date `Y-m-d`, `note`
per lingua) e `google` (`synced_at`, timestamp UTC, `name` ed `error`, scritti solo da PHP). Lo schema JSON di
`Hours\Module::schema()` fa i controlli che in una tabella farebbero i CHECK (ore, giorni, formato delle date); il
resto (una data che esiste, `to` non prima di `from`) lo controlla `check_dates()`. Valida la REST e anche ciò che
arriva da Google, prima di scriverlo. Una chiusura non dopo l'apertura vale il giorno dopo: `00:00`–`00:00` è aperto
tutto il giorno. Le fasce si scrivono in ordine, i giorni speciali per data; quelli passati non si leggono più e
spariscono dal database alla scrittura dopo. Con la fonte Google resta un evento singolo di WP-Cron
(`barrio_hours_sync`) alle 3 del fuso del sito, che la fonte manuale e lo spegnimento del modulo eliminano. La
migrazione `0001` assegna `barrio_manage_hours` agli amministratori e agli editor; la `0002` crea l'opzione vuota, che
`init` legge a ogni richiesta.

## Modulo Dati aziendali

Nessuna tabella: un solo record, letto intero. L'opzione `barrio_company` (in autoload: la leggono il blocco, lo
shortcode e lo schema del SEO, anche con il modulo spento) ha i dati in righe di testo (`name`, `legal_name`,
`tax_code`, `registration_number`, `share_capital`, `invoice_code`; `vat_id`, `phone` e `mobile` al più 64
caratteri), le email (`email`, `certified_email`, `privacy_email`, un'email o vuote), la sede legale `address` e le
sedi operative `offices`, una lista (ogni sede `{name, street, postal_code, locality, region, country, maps_url,
phones, emails}`, il nome facoltativo, il paese in ISO 3166-1, la mappa `http(s)` o vuota, i contatti liste di
`{label, value}` con l'etichetta facoltativa, telefoni al più 64 caratteri ed email valide, senza righe vuote; una sede
salvata prima del nome e dei contatti li legge vuoti) e
`profiles` (URL `http(s)`). Nessun testo per lingua: sono dati legali. Lo schema JSON di `Company\Module::schema()` la
valida prima di ogni scrittura, sulla rotta `PUT /company` e nella migrazione dal prototipo; senza sedi operative la
sede legale è l'unica. La migrazione `0001` crea l'opzione con l'anagrafica tolta da `barrio_seo.organization`
(`same_as` diventa `profiles`), e la toglie da lì solo se l'opzione nasce in quel momento; la `0002` assegna
`barrio_manage_company` ai soli amministratori.

## Modulo Statistiche

Nessuna tabella: i dati sono di Google Analytics, e il plugin non ne tiene una copia. L'opzione `barrio_analytics`
(non in autoload: si legge solo nell'admin) ha `property`, `properties/{id}` o vuota finché non si sceglie, e
`replace_dashboard`, spento, validati dallo schema di `Analytics\Module::schema()` sulla rotta `PUT /analytics`. La risposta di `GET /analytics/report` resta
un'ora nel transient `barrio_analytics_{md5}` della proprietà e delle date chieste: un'altra proprietà ha altre
chiavi, un errore non si salva, e alla disinstallazione i transient scadono da soli. L'unica migrazione, la `0001`,
assegna `barrio_view_analytics` agli amministratori e agli editor.

## Modulo Duplicazione

Nessuna tabella: la copia passa dalle funzioni del core. L'opzione `barrio_duplicate` (non in autoload) tiene solo le
scelte, `{ post_types: { nome: acceso }, taxonomies: { … } }`: un tipo senza scelta ha Duplica se ha pagine nel sito,
tranne `product`, che WooCommerce duplica già con le sue variazioni.
L'unica migrazione, la `0001`, assegna `barrio_duplicate` ai ruoli con `edit_posts`.

## Modulo Colonne

Una tabella, `columns` ([`modules/columns/migrations/0001_columns.php`](../modules/columns/migrations/0001_columns.php);
la `0002` assegna `barrio_manage_columns` ai ruoli con `edit_others_posts`), con le regole sopra. I vincoli sono in
`SchemaTest`. Una riga per colonna di una lista dei contenuti: una tabella e non un'opzione, perché le liste crescono
con i tipi di contenuto del sito e ognuna si salva da sola, senza riscrivere quelle salvate da altri nello stesso
momento.

- **`list_key`**: `post/{tipo}`, la lista dei contenuti di un tipo (al più 20 caratteri, come i tipi di WordPress;
  `bcol_list_chk`). Il prefisso lascia posto ad altre liste, che arriverebbero con una migrazione del vincolo.
- **`column_key`**: la chiave della colonna nella lista di WordPress (`title`, `taxonomy-genere`, `wpseo-score`,
  `language_pt-br`), con lettere, cifre e `_.:-` (`bcol_key_chk`). La PRIMARY KEY `(list_key, column_key)` fa comparire
  una colonna una volta per lista, e la lista legge le sue righe in un intervallo della chiave.
- **`position`**: da 0 a 29 (`bcol_position_chk`), unica nella lista (`list_position`): è il database a limitare una
  lista a 30 colonne. NULL è una colonna della lista tolta; una colonna che non ha righe (di un plugin installato dopo il
  salvataggio) compare in fondo.
- **`label`**: NULL vale il nome della sorgente; mai vuota (`bcol_label_chk`) e solo su una colonna mostrata
  (`bcol_label_shown_chk`). Una colonna e non una tabella `_i18n`: è un testo dell'admin, non del visitatore.
- **`meta_key`, `format`, `date_storage`**: solo per un campo personalizzato, sempre mostrato, con la chiave
  `barrio_meta_` più l'MD5 del meta (`bcol_meta_chk`): anche la PRIMARY KEY dà una colonna per meta. Il formato è uno
  dell'enum `Format` tranne `choices` (`bcol_format_chk`); `date_storage`, il formato di `date()` in cui è salvata la data
  (enum `DateStorage`, `bcol_storage_chk`), c'è con e solo con il formato `date` (`bcol_date_chk`): lo legge la REST,
  salvando, da un valore del meta nella lista (`CustomFields::storage()`).
- **Nessuna FK**: non c'è un genitore nostro, e verso le tabelle di WordPress mai. Un tipo che sparisce lascia le righe:
  se torna, tornano le colonne.
- Solo `ColumnRepository` legge e scrive. Salvare una lista è un `DELETE` delle sue righe e un `INSERT` di tutte in una
  transazione: due salvataggi della stessa lista nello stesso momento danno l'ultimo intero, mai un misto. Niente blocco
  ottimistico: è una vista, non un dato. "Restore WordPress columns" è il `DELETE`. Garantisce ciò che il database non
  sa dire (test in `ColumnsTest`): la colonna principale (il titolo, o quella che dice la lista) c'è sempre e le
  posizioni sono consecutive da 0.
- Letture: la lista, una query sulla chiave primaria a ogni apertura; la scheda di Funzionalità, un `GROUP BY list_key`
  (`counts()`). Nessuna cache.
- La disinstallazione con i dati elimina la tabella (il core) e la capability (`uninstall()` del modulo).

### Ordinamento e filtri sulle tabelle di WordPress

Il modulo non scrive nelle tabelle di WordPress: aggiunge alla query della lista dei contenuti l'ordinamento e i filtri
per meta (l'SQL è in `ListRepository`), senza indici nuovi sulle tabelle del core. `meta_value` è un `LONGTEXT` senza
indice: si restringe con l'indice `meta_key` e si leggono le righe di quella chiave. Misure con 50.000 articoli, 5.000
utenti e 2.000 categorie generati da `wp --require=dev/cli.php barrio columns seed` su un sito vuoto (un meta per
formato salvato come lo salva ACF, con il riferimento `_nome`, il 10% svuotati e il 20% mai salvati: 480.000 righe in
`postmeta`), la prima pagina da 20 righe con il totale per la paginazione (`SQL_CALC_FOUND_ROWS`), mediana di 5
esecuzioni, Docker su un Mac (MariaDB 12.3 è quello di wp-env):

| Uso | Forma | MariaDB 10.5 | MySQL 8.0 | MariaDB 12.3 |
|---|---|---|---|---|
| Lista senza ordinamento né filtri | WordPress, per data | 25 ms | 38 ms | 17 ms |
| Ordinare per meta, righe senza valore in fondo | `meta_query` di WordPress, `EXISTS` e `NOT EXISTS` in OR, ordinata per la clausola | 6,2-6,4 s | 5,0 s | 5,1 s |
| | `LEFT JOIN` con la chiave nella condizione di join | 0,68-0,70 s | 0,73-1,06 s | 0,56-0,67 s |
| | **`LEFT JOIN` su una tabella derivata** | 0,13 s il numero, 0,77-0,80 s testo, data e scelta | 0,18-0,28 s | 0,10-0,23 s |
| Filtrare per meta: numero (`CAST … BETWEEN`), testo (`LIKE`), scelte multiple (`LIKE '%"valore"%'`), data `Ymd` | `meta_query` di WordPress | 0,66-0,69 s | 0,08-0,11 s | 0,06-0,09 s |
| | **`ID IN (SELECT post_id …)`** | 0,10-0,11 s | 0,08-0,12 s | 0,07-0,09 s |
| Filtrare per meta vuoto o assente | `meta_query`, `NOT EXISTS` o `= ''` | 1,23 s | 1,18 s | 1,01 s |
| | **`ID NOT IN (SELECT post_id … AND meta_value <> '')`** | 0,11 s | 0,12 s | 0,08 s |
| Un filtro e l'ordinamento | `meta_query` per tutti e due | 1,98 s | 1,16 s | 1,61 s |
| | **Sottoquery e tabella derivata** | 0,20 s | 0,21 s | 0,21 s |
| Due filtri e l'ordinamento | **Sottoquery e tabella derivata** | 0,53 s | 0,27 s | 0,75 s |

- **Ordinamento**: un `LEFT JOIN` su `(SELECT post_id, MIN(valore) AS v FROM postmeta WHERE meta_key = ? AND meta_value
  <> '' GROUP BY post_id)`, ordinato per `v IS NULL, v`. Legge solo le righe della chiave e una per contenuto (anche con
  un meta ripetuto), con il valore già convertito: `CAST(… AS DECIMAL(…))` per i numeri, i primi 100 caratteri per il
  testo; con il `LONGTEXT` intero la tabella temporanea va su disco (1,1 s su MariaDB). Un campo svuotato vale come uno
  mancante, e le righe senza valore restano in fondo in tutti e due i versi. La `meta_query` di WordPress unisce tutti i
  meta di ogni contenuto e poi raggruppa. Su MariaDB 10.5, per testo e date, l'ottimizzatore legge la tabella derivata
  contenuto per contenuto ("split materialization", sull'indice `post_id`): è lento come il `LEFT JOIN` semplice, e 0,16
  s con `split_materialized=off`, che però è un'impostazione del server; MariaDB 12.3 non lo fa.
- **Filtri**: una sottoquery `IN` per filtro (`NOT IN` per "vuoto"), in AND con gli altri filtri della query, compresi
  quelli di WPML. Niente `GROUP BY` sui contenuti, e su MariaDB 10.5 un piano che parte dai meta della chiave: con la
  `meta_query` parte dai contenuti e legge i meta di ognuno.
- **Cosa vuol dire un filtro** (`Filters`): "vuoto" e "No" sono anche i contenuti senza il meta, quindi ogni riga sta in
  uno dei due; vuoto è come nella cella, anche `0` (nessuna immagine, un ripetitore senza righe) e l'elenco serializzato
  vuoto. I campi della tabella (ultima modifica, riassunto, genitore, ordine) si confrontano direttamente, l'autore e le
  tassonomie con le variabili della query di WordPress (`author`, `tax_query`). Le date nel formato in cui il meta le
  salva, dall'inizio del giorno "da" alla fine del giorno "a" nel fuso del sito.

Con gli stessi dati, le misure del pannello Filters, sul termine più usato (60 articoli) e sull'autore con più
articoli (130), con il totale; le scelte del pannello e le celle con le chiamate PHP del modulo:

| Uso | Forma | MariaDB 10.5 | MySQL 8.0 | MariaDB 12.3 |
|---|---|---|---|---|
| Filtrare per termine | `tax_query`: `term_relationships` sull'indice `term_taxonomy_id`, poi i contenuti per `PRIMARY` | 1 ms | 1 ms | 1 ms |
| Filtrare per autore | `post_author` sul suo indice | 1 ms | 1 ms | 1 ms |
| Autore e un meta vuoto | `NOT IN` | 2 ms | 2 ms | 2 ms |
| Termine o autore, un filtro per meta e l'ordinamento per meta | Sottoquery e tabella derivata | 2-3 ms | 0,11 s | 2-4 ms |
| Le scelte: gli autori del tipo (500) | `DISTINCT post_author` sui contenuti del tipo e `get_users()` | 23 ms | 19 ms | 19 ms |
| Le scelte: i termini (2.000) | `get_terms()` | 21 ms | 23 ms | 19 ms |
| L'elenco dei meta di una lista | `DISTINCT meta_key` sui meta degli ultimi 1.000 contenuti | 34 ms | 31 ms | 13 ms |
| Le celle di una relazione, 20 e 100 righe | Una query per colonna e per pagina (`_prime_post_caches()`) | 2 e 7 ms | 2 e 7 ms | 1 e 8 ms |

- Una tassonomia con più di 500 termini non ha la sua sezione nel pannello (`Filters::MAX_TERMS`), finché non è già
  filtrata: 20.000 tag erano 750 KB di pagina a ogni apertura della lista, per tutti.
- Con il termine o l'autore le righe sono poche: MariaDB legge la tabella derivata solo per quei contenuti ("lateral
  derived"), MySQL 8.0 la costruisce per tutta la chiave (67.000 righe) e resta comunque a 0,1 s.
- Le celle di testo, numero e data non fanno query: i meta delle righe li carica già la lista. `WP_Query` intera, con le
  cache dei meta e dei termini delle 20 righe, aggiunge circa 40 ms a ogni riga della tabella, filtri o no.
- Tutte le forme scelte stanno sotto la soglia di 1 s a 50.000 contenuti, con il totale per la paginazione.

## Modulo Prestazioni

Nessuna tabella e nessun dato nei contenuti: un solo record, l'opzione `barrio_performance` (in autoload: la legge ogni
pagina del sito), validata dallo schema di `Performance\Module` sulla rotta `PUT /performance`. Ha il formato delle
dimensioni delle immagini (`image_format`, vuoto: quello caricato), il caricamento speculativo (`speculation_mode` e
`speculation_eagerness`, `auto`: la scelta del core) e gli interruttori dell'head (`emoji`, `generator`, `rsd`,
`shortlink` accesi, `dashicons` spento). La migrazione `0001` crea l'opzione vuota; la `0002` assegna
`barrio_manage_performance` ai soli amministratori.

## Modulo Agenti AI

Tre tabelle, `agents_log` ([`modules/agents/migrations/0001_log.php`](../modules/agents/migrations/0001_log.php), più
`channel` dalla `0004`, allargata dalla `0005` per `whatsapp`; la `0002` assegna `barrio_manage_agents` e
`barrio_use_chat` ai soli amministratori, la `0008` toglie da ogni ruolo `barrio_use_agents`, che la `0002` della
0.1.3 dava), `agents_chats` (`0003`, più `channel` dalla `0007`) e `agents_embeddings` (`0006`), con le regole sopra.
I vincoli sono in `SchemaTest`. Il registro ha una riga per chiamata di un agente AI, cancellata dopo 90 giorni da
WP-Cron (`barrio_agents_purge`, una volta al giorno), anche con il modulo spento (`Module::retention()`).

- **`ability`**: il nome dell'abilità, con la regola del core: `namespace/nome` in minuscolo, cifre e trattini
  (`bal_ability_chk`). Al più 64 caratteri, come i nomi degli strumenti MCP.
- **`status`**: uno dei valori dell'enum `LogStatus`, `ok`, `error` o `denied` (`bal_status_chk`).
- **`channel`**: da dove è arrivata la chiamata, un valore dell'enum `Channel` (`bal_channel_chk`): `mcp` per un client
  MCP, come Claude Code, `chat` per la chat della pagina, `whatsapp` per la chat da WhatsApp (`barrio-suite-whatsapp`).
  Senza default: lo scrive sempre il registro. La `0005` allarga la colonna e rifà il CHECK in un'istruzione sola, con
  `DROP CHECK` su MySQL e `DROP CONSTRAINT` su MariaDB, che non ha l'altro.
- **`object_type` e `object_id`**: ciò che la chiamata ha toccato, tutti e due o nessuno (`bal_object_chk`,
  `bal_object_id_chk`). Il tipo è dell'enum `ObjectType` (`bal_type_chk`): `post` per contenuti, media e voci dei
  menu, che in WordPress sono tutti post, come i template, gli stili globali e le navigazioni del tema, poi
  `redirect`, `form`, `popup` e `banner`. Il nome si legge quando si mostra, con i permessi di chi guarda
  (`Log::object()`): il titolo, il testo di un banner, l'indirizzo da cui parte un redirect; ciò che non c'è più resta
  tipo e numero. Un file del tema non ha oggetto: il registro mostra il suo percorso, letto dalla prima richiesta di
  `revert`.
- **`summary`**: il riassunto scritto dal modulo, mai vuoto (`bal_summary_chk`). Mai l'input della chiamata, che può
  avere dati personali. È nella lingua di chi ha fatto la chiamata: chi legge una chiamata riuscita vede l'etichetta
  della sua funzione nella propria lingua, se la funzione c'è ancora.
- **`revert`**: le richieste REST che annullano una scrittura riuscita, una lista JSON non vuota di `[metodo,
  percorso, parametri]` (`bal_revert_chk`), solo in una chiamata riuscita (`bal_revert_ok_chk`). Le scrive
  `Agents\Undo`: i campi scritti come erano prima, l'eliminazione di ciò che è nato, i record eliminati da ricreare.
  Per un file del tema è il suo testo intero di prima, fino a 1 MB; per un template del tema scritto la prima volta,
  l'eliminazione del template salvato, che lo riporta al file del tema come Ripristina del Site Editor.
- **`undone_at`**: quando è stata annullata, una volta sola; solo con `revert` e non prima della chiamata
  (`bal_undone_chk`).
- **`user_id`**: chi si è collegato, senza FK verso gli utenti di WordPress.
- Indici: `created` per l'elenco, `user_created` per il filtro per utente e per le modifiche di chi scrive nella chat
  (Elenca le tue modifiche, `Log::changes()`: le sue righe con `revert`, di ogni canale, che Annulla le tue modifiche
  annulla con la rotta del pulsante Annulla, solo le sue). Le modifiche venute dopo una riga agli stessi oggetti
  (`Log::later()`, per la conferma di un annullamento) si cercano dalla chiave primaria, tra le righe dopo di lei.

`agents_chats` ha una riga per conversazione della chat, di chi l'ha scritta: le rotte la cercano sempre con il suo
`user_id` e il suo canale, quindi per gli altri utenti, amministratori compresi, e nell'altro canale non esiste. La
stessa pulizia giornaliera la cancella 90 giorni dopo l'ultimo messaggio (`updated_at`), e `deleted_user` con il suo
utente; `wpmu_delete_user`, quando si elimina dalla rete di un multisite, in tutti i siti. Strumenti → Esporta e
Cancella i dati personali trovano quelle dell'utente con l'email chiesta: l'esportazione ha titolo, data e testi dei
`messages`, non i risultati degli strumenti di `contents`.

- **`user_id`**: chi l'ha scritta (`bac_user_chk`), senza FK verso gli utenti di WordPress.
- **`channel`**: dove è nata, `chat` per la pagina o `whatsapp` per `barrio-suite-whatsapp` (`bac_channel_chk`, in
  `utf8mb4_bin`), dal canale della richiesta (`Chat::channel()`). La pagina elenca, apre, continua ed elimina solo le
  sue, WhatsApp continua la sua: un id dell'altro canale è una conversazione che non c'è. La memoria cerca in tutte e
  due. Il default `chat` vale per le conversazioni di prima della `0007`, anche quelle nate su WhatsApp, che da allora
  sono della pagina: su WhatsApp il messaggio dopo ne apre una nuova.
- **`title`**: il primo messaggio, al più 100 caratteri, mai vuoto (`bac_title_chk`).
- **`contents`**: la conversazione per Gemini, una lista JSON non vuota di turni `{role, parts}`, con i risultati degli
  strumenti (`bac_contents_chk`). Le scrive solo `Agents\Chat`: il browser manda il messaggio, non la conversazione. Il
  messaggio che segue Offri delle scelte è la risposta della funzione (`answer`), senza una parte di testo; così anche
  un messaggio scritto mentre delle funzioni aspettano Conferma, che le annulla (`error` e `answer`), se non è un sì
  breve (`Chat::yes()`): quello le esegue come il pulsante, e resta solo in `messages`. Gli altri messaggi
  dell'utente, da tre parole in su, possono avere dopo il testo e gli allegati un'altra parte di testo con i pezzi delle
  altre conversazioni trovati dalla memoria automatica (al più 5, in JSON come i risultati di Cerca nelle
  conversazioni): resta lì, così il modello vede la stessa conversazione a ogni passo, e non ha embedding, che si
  calcolano solo da `messages`. Le conversazioni senza quella parte valgono com'erano. Annulla su WhatsApp, quando
  perde anche delle modifiche venute dopo (`Chat::ask_undo()`), aggiunge un turno dell'utente che lo dice e uno del
  modello con la chiamata a Annulla le tue modifiche, con la firma fittizia `skip_thought_signature_validator`, che
  aspetta Conferma come le altre; in `messages` resta solo "Annulla: …" dell'utente.
- **`messages`**: ciò che la pagina mostra, una lista JSON non vuota di messaggi `{role, text}`, di funzioni chiamate
  `{calls}`, di immagini `{images}`, di fonti `{sources}` e di conversazioni trovate `{chats}` (`bac_messages_chk`).
  Un messaggio del modello con `choices` è la domanda di Offri delle scelte; un'immagine di Mostra delle immagini ha
  `id`, `title`, `alt`, `url`, `thumb` e `file`, il JPEG o PNG più grande entro 5 MB tra l'originale e le sue
  dimensioni (o `null`), per un client come WhatsApp; una fonte di Cerca sul web ha `title` (di solito il dominio) e
  `url`, il rimando di Google; una conversazione trovata dalla memoria automatica o da Cerca nelle conversazioni ha
  `id`, `title` e `channel`, per la riga della pagina, che apre quelle della pagina e mostra il titolo di quelle di
  WhatsApp senza link, con "WhatsApp" (non nelle conversazioni di WhatsApp, che non la mostra; le righe di prima della
  `0007`, senza `channel`, si aprono tutte), una volta sola per turno: una ricerca che ritrova solo quelle già mostrate
  dopo il messaggio di chi scrive non ha riga. L'`undo` di una funzione è l'id della sua riga del registro: riaprendo
  la conversazione Annulla e "Annullata" si rileggono dal registro (`Log::with_undo()`).
  Un passo che esegue delle funzioni salva `contents` e `messages` anche prima di ognuna (`Conversations::keep()`), con
  la sua risposta segnata come interrotta: se il server si ferma a metà il passo dopo va avanti da lì, senza ripetere
  le modifiche già fatte.
- **`created_at` e `updated_at`**: l'inizio e l'ultimo passo, mai prima dell'inizio (`bac_updated_chk`).
- Indice: `user_channel_updated`, per l'elenco delle conversazioni di un utente in un canale dall'ultima scritta. Dalla
  `0007` prende il posto di `user_updated`: comincia anche lui con `user_id`.

`agents_embeddings` ha una riga per pezzo di un messaggio di testo dell'utente o del modello, con il suo embedding, in
cui cercano per significato la memoria automatica, a ogni messaggio dell'utente, e Cerca nelle conversazioni, una
funzione della chat (`Agents\Embeddings`). Il testo non si copia: la riga dice dov'è nella conversazione, da cui la
ricerca lo rilegge, e i messaggi scritti non cambiano. Solo i messaggi di almeno tre parole (sequenze di lettere o
cifre, `Embeddings::short()`, la regola della memoria automatica) hanno i loro pezzi: con una o due ("sì", "ok",
"pubblicalo") si risponde alla conversazione in corso, e nella ricerca sarebbero rumore. La regola vale per il
messaggio intero: uno lungo ha tutti i suoi pezzi, anche un ultimo pezzo di una parola. La FK verso `agents_chats` è
in `CASCADE` (`bae_chat_fk`): i pezzi vanno via con la conversazione, che la pagina, la pulizia dei 90 giorni e
`deleted_user` cancellano con un `DELETE`.

- **`message`, `start` e `length`**: l'indice del messaggio in `messages` e il pezzo, in caratteri, al più 1000,
  tagliato a un a capo o a uno spazio; mai vuoto (`bae_length_chk`) e una volta sola (`chunk`, UNIQUE).
- **`model` ed `embedding`**: il modello di Google che ha calcolato il vettore (`bae_model_chk`, in `utf8mb4_bin`) e il
  vettore, 768 numeri normalizzati, moltiplicati per 127 e arrotondati in int8 (da -127 a 127, `pack('c*')`), 768 byte:
  il coseno è il loro prodotto scalare diviso 127², a meno di circa un centesimo rispetto ai float. Un `BLOB` non vuoto,
  lungo un multiplo di 4 byte come le dimensioni dei modelli (`bae_bytes_chk`). Una riga occupa poco più di 1 KB: sul
  sito di prova, dopo `OPTIMIZE TABLE`, 71 pezzi stanno in 80 KB di dati e 32 KB di indici. Tutti e due o nessuno
  (`bae_embedded_chk`): senza, il vettore manca ancora. Un vettore di un altro modello si ricalcola come uno che manca,
  così cambiare il modello in Barrio → AI → Impostazioni (`Ai::embedding()`, `gemini-embedding-2` se non se ne sceglie
  uno) non mescola vettori diversi.
- **`created_at`**: il passo della chat che ha scritto il messaggio. Le conversazioni che c'erano prima della `0006`
  hanno i loro pezzi con l'ultimo passo (`updated_at`): la data dei messaggi non c'è. La `0006` li scrive con
  `Embeddings::add()`, con la stessa regola dei messaggi corti.
- Indici: `chunk`, anche per i pezzi di una conversazione, e `model`, per quelli da calcolare.

Il passo della chat scrive i pezzi senza vettore nella stessa transazione della conversazione (`Conversations::save()`)
e fissa un evento di WP-Cron, `barrio_agents_embed`, se non c'è già: l'evento calcola 20 vettori, dai più recenti, con
una richiesta a Google ciascuno, e si rifissa finché ne trova 20. Al primo errore si ferma: i vettori che mancano li
calcola il passo dopo, o Cerca nelle conversazioni, che prima di leggere ne calcola fino a 20 dell'utente; la memoria
automatica no, per non far aspettare il messaggio, e un suo errore la salta. Lo stesso evento si fissa quando cambia il
modello e ci sono vettori di un altro (`Embeddings::changed()`, su `update_option_barrio_ai`): li ricalcola tutti, 20
per giro, e intanto la ricerca trova solo quelli del modello nuovo. La ricerca legge i vettori dell'utente del modello
scelto nel periodo chiesto, a blocchi di 1000 righe per `id`, tranne quelli della conversazione in corso, e fa il
prodotto scalare in PHP, tra interi, confrontandolo con la soglia per 127²: il costo cresce con i pezzi dei 90 giorni
di un utente, e oltre le decine di migliaia servirà un database con i vettori.

I messaggi della chat e i loro token sono in `ai_usage` del core, con `feature` `chat` ([Core ed
estensioni](#core-ed-estensioni)).

Fuori dal database, le copie dei media: prima di sostituire o eliminare un file dei media `Agents\Library` lo copia in
`uploads/barrio-suite/agents/{nome}`, con un nome casuale di 32 caratteri esadecimali, protetta come la cartella dei
file dei form (`Folder::protect()`). Dentro, `data.json` (il post, i suoi meta, l'elenco dei file e i contenuti che lo
avevano come immagine in evidenza) e `files/` con l'originale e le dimensioni. La riga del registro la cita nel suo
`revert` (`POST /barrio/v1/agents/copies/{nome}`): Annulla rimette il media con lo stesso id ed elimina la copia, che
altrimenti va via con la pulizia giornaliera dopo 90 giorni, come la riga, e con la disinstallazione con i dati.

L'opzione `barrio_agents` (non in autoload: la leggono l'admin, il server MCP e la chat) ha una serie di interruttori
per canale, `mcp` e `chat` (WhatsApp ha quelli della chat): per gruppo di strumenti (`content`, `media`, `menus`,
`appearance`, `code`, `seo`, `forms`, `popups`, `banners`, `hours`, `company`, `chatbot`, `analytics`, `site`) `read`
e `write`, più `publish` per `content`; `analytics` e `site` hanno solo `read`. Sono tutti spenti finché non si
accendono, tranne `web` con `search`, solo della chat: Cerca sul web e Cerca foto libere, funzioni della chat, acceso
anche nei siti che hanno salvato gli interruttori prima che ci fosse. Lo schema è quello di `Agents\Module::schema()`.

## Modulo Chatbot

Quattro tabelle ([`modules/chatbot/migrations/0001_tables.php`](../modules/chatbot/migrations/0001_tables.php); la
`0002` assegna `barrio_manage_chatbot` ai soli amministratori, la `0003` crea l'opzione vuota, la `0004` copia i
contatori di `chatbot_usage`, che la `0001` crea ancora, in `ai_usage` del core ed elimina la tabella, la `0005`
aggiunge i documenti collegati: il tipo `link`, `checksum` e `chatbot_links`, spenti su un sito già configurato), con
le regole sopra. I vincoli sono in `SchemaTest`. Un NULL non fa fallire un CHECK: ciò che un tipo di fonte deve avere è scritto `IS NOT NULL`.

```mermaid
erDiagram
  CHATBOT_SOURCES ||--o{ CHATBOT_CHUNKS : "pezzi"
  CHATBOT_SOURCES ||--o{ CHATBOT_LINKS : "contenuto che linka"
  CHATBOT_SOURCES ||--o{ CHATBOT_LINKS : "file linkato"
```

`chatbot_sources` ha una riga per fonte della conoscenza: un contenuto del sito, un documento caricato, un documento
collegato (un file della Libreria media linkato in un contenuto che è una fonte) o un testo scritto a mano.

- **`type`**: uno dei valori dell'enum `SourceType`, `post`, `file`, `link` o `text` (`bcs_type_chk`).
- **`post_id`**: il contenuto per `post`, l'allegato per `link`, solo e sempre per loro (`bcs_post_chk`,
  `bcs_post_id_chk`), una volta sola (`post`, UNIQUE, che lascia passare i NULL di documenti e testi): un file è una
  fonte sola, chiunque lo linki. Senza FK verso `wp_posts`: `deleted_post` elimina la riga.
  Di un contenuto titolo, testo e data dell'ultima modifica sono quelli di WordPress: la riga ha solo la lingua
  (`bcs_post_data_chk`). Un contenuto che non è più pubblicato, ha una password o è di un tipo spento perde i pezzi,
  ma la riga resta, con la scelta di Accesa o Spenta, finché il contenuto non si elimina. Il testo si calcola come lo
  vede un visitatore non collegato, anche quando WP-Cron gira nella richiesta di un utente (`ALTERNATE_WP_CRON`).
- **`lang`**: la lingua della fonte (`bcs_lang_chk`); NULL vale tutte le lingue, non per i contenuti. Di un documento
  collegato è quella dei contenuti che lo linkano, se è una sola, altrimenti NULL.
- **`title`**: di documenti e testi, sempre e mai vuoto (`bcs_titled_chk`, `bcs_title_chk`); NULL per i contenuti e
  i documenti collegati, che hanno quello di WordPress.
- **`content`**: il testo di un documento, anche collegato, NULL finché non è estratto o se non si è potuto estrarre,
  e quello di un testo, che c'è sempre (`bcs_text_chk`); mai vuoto (`bcs_content_chk`). Un `MEDIUMTEXT`: un PDF lungo
  supera i 64 KB di un `TEXT`. Il plugin lo tiene entro un milione di caratteri.
- **`context`**: il Contesto, al più 500 caratteri, mai vuoto (`bcs_context_chk`): di un documento, anche collegato,
  lo scrive Gemini una volta sola, quando ne estrae il testo, e poi si può correggere; di un testo lo scrive chi lo
  aggiunge, se serve.
- **`is_enabled`** (`bcs_enabled_chk`): spenta, la fonte resta com'è e la ricerca non la legge.
- **`hash`**: l'MD5 del titolo e del testo indicizzati, in esadecimale minuscolo (`bcs_hash_chk`); NULL vuol dire da
  indicizzare. Un salvataggio che non cambia titolo o testo non ricalcola niente. Di 32 zeri da quando si comincia a
  leggere una fonte a quando si finisce (`SourceRepository::start()`): se restano, PHP si è fermato lì (uno shortcode
  con `exit`, un file troppo grande per la memoria). Il giro dopo ci scrive l'errore, le altre fonti vanno avanti, la
  ricerca non la legge più e si riprova ogni giorno o quando cambia.
- **`file` e `page`**: il documento in attesa di estrazione in `uploads/barrio-suite/chatbot`, protetta come la
  cartella dei file dei form (`Folder::protect()`), con un nome di 32 caratteri esadecimali casuali e la sua
  estensione, senza percorsi (`bcs_file_chk`), e la prossima pagina da estrarre; per un documento tutti e due o
  nessuno (`bcs_page_chk`). `file` è solo di un documento (`bcs_file_type_chk`): un documento collegato si legge dove
  sta, in `uploads`, con i controlli di un caricamento (tipo dal contenuto, al più 20 MB), e il file resta sempre; ha
  solo `page`. `page` è solo di documenti e documenti collegati (`bcs_page_type_chk`). NULL a estrazione finita o
  quando il documento non si legge, o un PDF ha più di 200 pagine: allora il file caricato si elimina. Un passo dell'estrazione scrive solo se la riga
  è ancora alla sua pagina, così due giri di WP-Cron insieme non aggiungono due volte lo stesso testo. I documenti
  caricati si estraggono prima di quelli collegati. Quelli collegati solo con il chatbot acceso e un contenuto acceso
  che li linka; nessun documento con le richieste del mese finite.
- **`checksum`**: l'MD5 del file letto, di cui `content` ha il testo o che non si è potuto leggere, in esadecimale
  minuscolo (`bcs_checksum_chk`), solo per un documento collegato (`bcs_checksum_type_chk`). Non data e peso, che
  cambiano quando si sposta il sito. Quando WordPress aggiorna il file di un allegato (`update_attached_file`,
  `wp_update_attachment_metadata`: Sostituisci degli Agenti AI, Enable Media Replace), e ogni giorno per tutti, un MD5
  diverso azzera la riga (`content`, `context`, `hash`, `error` e `checksum` a NULL, `page` 1) ed elimina subito i
  suoi pezzi; un file cambiato a metà dell'estrazione la fa ripartire dalla prima pagina. Un file che manca, o di più di
  20 MB, non si confronta. Lo stesso azzeramento, a file uguale, lo chiede Leggi di nuovo in Conoscenza (`read` in
  `POST /chatbot/sources/bulk`), per un documento letto male.
- **`error`**: perché l'estrazione o l'indicizzazione non è riuscita, mai vuoto (`bcs_error_chk`): un errore di
  Google, o quello di un blocco o di uno shortcode del sito che non si rende fuori dalla sua pagina. Le fonti con un
  errore si riprovano per ultime, una volta per giro, quando si salva un contenuto, si apre l'elenco delle fonti o,
  ogni giorno, con `barrio_chatbot_purge`; i documenti a turno, dal tentativo più vecchio. Un errore solo di un pezzo o
  di un documento (`Knowledge::refused()`) non ferma gli altri.
- **`created_at` e `updated_at`**: l'aggiunta e l'ultima modifica, mai prima (`bcs_updated_chk`). L'ultima modifica è
  la data che il modello legge con i pezzi, tranne per un contenuto, che ha quella di WordPress, o l'ultimo confronto se
  è stato modificato dopo: lì `updated_at` è l'ultimo confronto con WordPress, e un contenuto modificato dopo, o nello stesso secondo, si confronta di nuovo, come
  uno confrontato prima di `barrio_chatbot_relink`.

`chatbot_chunks` ha i pezzi di una fonte, in `CASCADE` (`bcc_source_fk`): reindicizzare una fonte sostituisce i suoi
pezzi, eliminarla li elimina. Il testo si copia: quello di un contenuto esce da `the_content`, e rifarlo a ogni domanda
costerebbe troppo.

- **`position`**: l'ordine nella fonte, una volta sola (`chunk`, UNIQUE con `source_id`).
- **`text`**: il pezzo, mai vuoto (`bcc_text_chk`).
- **`model` ed `embedding`**: come in `agents_embeddings` (`bcc_model_chk`, `bcc_bytes_chk`, `bcc_embedded_chk`): il
  modello che ha calcolato il vettore e il vettore in int8, tutti e due o nessuno; un vettore di un altro modello si
  ricalcola. L'indice `model` serve a trovare i pezzi da calcolare.

`chatbot_links` dice quali contenuti linkano un documento collegato: `source_id` è la fonte del contenuto, `link_id`
quella del file, una volta sola (PRIMARY KEY), tutte e due in `CASCADE` (`bcl_source_fk`, `bcl_link_fk`), così
eliminare un contenuto o un file toglie le sue righe. L'indice `link` serve a trovare chi linka un file. Che
`source_id` sia un `post` e `link_id` un `link` lo garantisce `SourceRepository`: un CHECK non vede l'altra riga. Le
righe di un contenuto si riscrivono a ogni suo confronto, anche se il testo non cambia; un contenuto che non è più una
fonte le perde, uno spento le tiene. Un file che nessuno linka più esce, e così tutti con `linked` spento. La ricerca
legge un file solo se lo linka un contenuto che è una fonte ed è acceso, e l'elenco solo se lo linka una fonte: un
contenuto cestinato toglie i suoi file da subito, prima di WP-Cron.

Le domande e i loro token sono in `ai_usage` del core, con `feature` `chatbot` ([Core ed
estensioni](#core-ed-estensioni)): ogni domanda mandata a Google, anche quando Google risponde con un errore (senza
risposta), e Prova; quelle fermate da un controllo non contano. La domanda si conta prima di mandarla e i token dopo
(`AiUsage::reserve()` e `spent()`): tante domande insieme non passano il limite del mese. Trascrizione e Contesto dei documenti sono
richieste automatiche.

`chatbot_conversations` ha le conversazioni dei visitatori, solo con Salva le conversazioni acceso. Nessuna colonna dice
chi ha scritto: niente IP, user agent o pagina.

- **`token`**: 32 caratteri esadecimali casuali, una volta sola (`bcv_token_chk`, `token` UNIQUE): lo dà il server alla
  prima domanda e il browser lo rimanda. Un token che il server non ha dato, o di una conversazione già tolta, ne apre
  una nuova con un token nuovo.
- **`lang`**: la lingua della pagina (`bcv_lang_chk`).
- **`messages`**: una lista JSON non vuota di messaggi (`bcv_messages_chk`): la domanda `{role: "user", text}` e la
  risposta `{role: "model", text, type, sources}`, con il testo che ha letto il visitatore, `type` `answer`, `chat` o
  `unknown` e le fonti citate `{id, title}` (`id` null per Orari e Dati aziendali). Ogni domanda aggiunge le sue due
  con `JSON_MERGE_PRESERVE`, in una scrittura.
- **`unanswered`**: quante domande non hanno avuto risposta, per il filtro della scheda Conversazioni.
- **`created_at` e `updated_at`**: la prima domanda e l'ultima (`bcv_updated_chk`). L'indice `updated` serve
  all'elenco e alla pulizia giornaliera del core (`barrio_ai_purge`), che toglie una conversazione dopo i giorni scelti
  dall'ultimo messaggio, anche a modulo spento.

L'opzione `barrio_chatbot` (in autoload: la legge ogni pagina per il pulsante) ha `enabled` (spento), `floating`,
`model` (vuoto: quello di Barrio → AI → Impostazioni), `post_types` (`{tipo: acceso}`; senza scelta accesi pagine e
articoli, e un tipo assente è spento, perché può essere riservato; valgono solo i tipi che l'admin offre,
`Admin::content_types()`), `linked` (acceso: i documenti collegati; la `0005` lo spegne su un sito già configurato),
`acf` (spento: i campi di ACF dei contenuti, con l'estensione ACF), `hours` e `company`, `rules`, `new_tab`, il
limite `visitor_messages` (al giorno per visitatore, 20; 0 nessuno), `save_conversations` (spento), `retention_days`
(90; 0 finché non si eliminano) e `texts`, i testi per lingua (`{lingua: {name, welcome, unknown, unavailable, notice,
link_label, link_url}}`, `unavailable` quando lo ferma un limite o un errore di Google, `link_url` anche `mailto:` e
`tel:`). Lo schema è quello di `Chatbot\Module::schema()`. `barrio_chatbot_relink` (non in autoload) è un momento in
UTC: i contenuti confrontati con WordPress fino ad allora si confrontano di nuovo, senza ricalcolare i pezzi che non
cambiano. Lo scrivono la `0005` quando non spegne `linked`, la riaccensione di `linked`, l'accensione e lo spegnimento
di `acf` e l'estensione ACF, una volta sola (`barrio_acf_chatbot`): prima di quell'interruttore i campi c'erano sempre.

## Core ed estensioni

Una tabella, `ai_usage` ([`migrations/0001_ai_usage.php`](../migrations/0001_ai_usage.php)): le migrazioni del core
sono nella cartella `migrations/` del plugin, con il `Migrator` dei moduli (`barrio_core_db_version`), e girano prima
di quelle dei moduli: finché non sono fatte, i moduli restano spenti. I vincoli sono in `SchemaTest`. La
[`0002`](../migrations/0002_administrator_capabilities.php) ridà agli amministratori le capability di tutti i moduli: fino
alla 0.1.7 due richieste insieme durante un aggiornamento potevano toglierle.

`ai_usage` ha le richieste a Google AI e i loro token (`AiUsage`), una riga per giorno nel fuso del sito e funzione
(`day` e `feature`, la chiave). Si scrive con `INSERT … ON DUPLICATE KEY UPDATE`, atomico: due richieste insieme non
perdono niente. I token e la mancata risposta di una domanda già contata si aggiungono con un `UPDATE`: MariaDB
controlla i CHECK anche sulla riga dell'`INSERT` che trova un duplicato.

- **`feature`**: `chatbot`, `chat` (degli Agenti AI, anche da WhatsApp), `alt` (Testi alternativi) o `seo` (Genera di
  SEO) (`bau_feature_chk`, un CHECK con `IN`, come gli altri senza REGEXP).
- **`requests`**: le richieste che contano nei limiti: una domanda al chatbot, un messaggio nuovo della chat,
  un'immagine dal pulsante, dalla massa o dallo strumento degli agenti, un Genera.
- **`automatic`**: le richieste partite da sole, fuori dai limiti: il testo alternativo dopo il caricamento, la
  trascrizione e il Contesto dei documenti del chatbot.
- **`unanswered`**: le domande del chatbot senza risposta, mai più di `requests` (`bau_unanswered_chk`), solo del
  chatbot (`bau_chatbot_chk`).
- **`input_tokens` e `output_tokens`**: quelli che Google fa pagare, di tutte le richieste; i token di uscita
  comprendono i pensieri dei modelli che ragionano. Della chat anche Cerca sul web. Gli embedding non si contano.

I limiti del mese si confrontano con la somma di `requests` dei suoi giorni. Le righe oltre 13 mesi le toglie la
pulizia giornaliera del core (`barrio_ai_purge`), che la disattivazione del plugin toglie. La stessa toglie le
conversazioni scadute del chatbot e i contatori dei visitatori finiti.

Le opzioni hanno tutte il prefisso `barrio_`, così la disinstallazione con i dati le trova insieme
alle tabelle, e così i meta degli utenti per sito (`update_user_option()`, `{prefix}barrio_*`); i segreti sono cifrati
con `Crypto` e la REST non li restituisce.

| Opzione | Autoload | Cosa contiene |
|---|---|---|
| `barrio_disabled_modules` | Sì | I moduli spenti (`Modules`), letti a ogni richiesta. La crea vuota `Plugin::boot()`, non l'attivazione, che in una rete gira su un sito solo |
| `barrio_core_db_version`, `barrio_{modulo}_db_version` | Sì | La versione del database del core e di ogni modulo, scritta dal `Migrator` dopo ogni migrazione |
| `barrio_google` | No | Il service account, cifrato. Il token d'accesso è un transient cifrato (`barrio_google_token_{md5}`) |
| `barrio_ai` | No | Modello, regione e istruzioni dell'AI, e il modello degli embedding (Barrio → AI → Impostazioni) |
| `barrio_ai_limits` | No | I limiti delle richieste del mese per tutto il sito (`AiUsage`, Barrio → AI → Impostazioni): `general`, da 1 a 1.000.000, e uno per funzione, `chatbot`, `chat`, `alt` e `seo`, lo stesso o `null`, che lascia solo il generale; senza scelta generale 2.000, chatbot 1.000, gli altri `null`. Nessun limite sui token, che si contano soltanto |
| `barrio_rate_{forms o chatbot}_{hash}` | No | Il contatore di un visitatore (`Visitor`), con l'hash del suo IP e mai l'IP: quando finisce la finestra, per un milione, più i tentativi. Un numero solo perché l'`UPDATE` che conta sia atomico: tanti invii insieme non passano il limite. Li toglie la pulizia giornaliera del core |
| `barrio_smtp`, `barrio_smtp_password` | No | L'SMTP di tutte le email del sito; la password in un'opzione a parte, cifrata |
| `barrio_launch_skipped` | No | I passaggi saltati della messa online |
| `barrio_delete_data` | No | Se la disinstallazione elimina i dati: la legge solo `uninstall.php` |
| `barrio_own_caps` | Sì | I tipi di contenuto con permessi propri (`Roles`, Barrio → Impostazioni → Ruoli): la lista dei nomi, letta da `register_post_type_args` a ogni richiesta. La crea vuota `Roles::boot()`, come `barrio_disabled_modules` |
| `barrio_frontend` | Sì | Estensione WPGraphQL: indirizzo e token (cifrato con `Crypto`) del frontend headless, letti dalle richieste GraphQL e dalla revalidation. La crea vuota l'estensione, come `barrio_disabled_modules` |
| `barrio_frontend_pending` | No | Estensione WPGraphQL: i tag di revalidation che il frontend non ha ricevuto, con l'errore e l'ora dell'ultima chiamata non riuscita. C'è solo finché ne resta qualcuno ([hooks.md](hooks.md#graphql)) |
| `barrio_migration_*` | Gli stati sì, le mappe no | Estensione di migrazione: lo stato di ogni modulo trattenuto (`held`, `migrated`), le mappe degli ID di popup e banner e la lista dei form migrati ([hooks.md](hooks.md#migrazione-dal-prototipo)) |
| `barrio_whatsapp` | No | Estensione WhatsApp: l'indirizzo dell'instradatore, l'id e il segreto del sito (cifrato con `Crypto`), il numero da mostrare. La toglie Rimuovi chiave, che scollega il numero del sito |

I ruoli e le loro capability sono di WordPress (l'opzione `{prefisso}user_roles`): la scheda Ruoli li cambia lì, e
non tiene copie. Accendere i permessi propri di un tipo dà a ogni ruolo le capability del tipo (`edit_{tipo}s`…)
che corrispondono a quelle che ha sugli articoli; spegnerli le toglie. La disinstallazione con i dati
(`Roles::uninstall()`) toglie a tutti i ruoli le capability dei tipi con permessi propri e quelle che iniziano con
`barrio_`, e `level_1` a quelli che così non scrivono più nessun tipo; lascia i ruoli, anche quelli creati nella
scheda: sono del sito, con i loro utenti. Senza i dati restano anche le capability: senza il plugin i tipi tornano ai permessi
degli articoli, e le loro non servono a niente.

L'estensione WhatsApp ha tre meta degli utenti per sito: `barrio_whatsapp_phone` (il numero collegato),
`barrio_whatsapp_pending` (il numero in attesa del tocco su Collega, con la scadenza) e `barrio_whatsapp_chat` (la
conversazione in corso su WhatsApp, una di `agents_chats` con `channel` `whatsapp`, che cambia con `/nuova`, quando
non c'è più e con un messaggio dopo 24 ore senza). Le tabelle `{prefix}hb_whatsapp_*` sono dell'instradatore, un altro
plugin, con il loro prefisso perché la disinstallazione di Barrio Suite non le tocchi quando stanno sullo stesso sito:
le descrive il [readme dell'instradatore](../whatsapp-router/readme.txt).
