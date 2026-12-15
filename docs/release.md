# Pubblicazione (branch `senza-updater`)

Questo branch è la versione di Barrio Suite per WordPress.org. `con-updater` aggiunge l'updater da GitHub,
per i siti dei clienti finché i plugin non sono nella directory: il codice è lo stesso tranne questi file,
gli unici diversi tra i due branch (ogni fase si porta da `con-updater` a qui con un cherry-pick, e questi
file non si toccano):

- `src/Extensions.php` e `assets/src/extensions/Extensions.js`, la pagina Estensioni: qui dalla directory
  di WordPress.org, e `launchSteps` e `settingsSections` sono vuoti; in `con-updater` dal catalogo delle
  release GitHub, con gli aggiornamenti nella messa online e nelle Impostazioni;
- solo in `con-updater`: `assets/src/extensions/Updates.js`, `dev/release.js` e lo script `release` di
  `package.json`;
- l'header `Update URI` di Barrio Suite e delle estensioni (solo in `con-updater`), questo file e nel readme la
  sezione "External services" e la Description e il Changelog, che qui sono senza le estensioni che non vanno su
  WordPress.org e senza il Codice del tema, e più corti per il limite di parole della directory;
- `tests/Integration/ExtensionsTest.php`, che prova la pagina Estensioni di ognuno dei due branch;
- solo in `con-updater`: Codice del tema degli agenti AI, che la directory non accetta ("AI tools that generate code
  intended to be executed on the site", FAQ di WordPress.org per gli sviluppatori), cioè
  `modules/agents/src/ThemeFiles.php` e `tests/Integration/AgentsThemeFilesTest.php`; qui mancano anche le righe che
  li chiamano (`Abilities.php`, `Module.php`, con il gruppo `code` e la chiave `files`), `code` nei gruppi di
  `docs/database.md` e negli elenchi esatti di `AgentsTest`, e i file del tema nella frase degli agenti del readme. Un
  sito installato da WordPress.org che vuole il gruppo carica lo zip di GitHub da Plugin → Aggiungi;
- le traduzioni: qui solo quelle della migrazione e di `barrio-suite-whatsapp`, che non vanno nella directory, e
  dell'instradatore WhatsApp. Per WordPress.org le traduzioni arrivano da translate.wordpress.org, quindi il core e
  le altre estensioni non hanno `languages/`, `Domain Path` e `load_plugin_textdomain()` (richiesta della
  revisione). In `con-updater` restano: senza directory WordPress non scarica i language pack. Dopo un cherry-pick
  che tocca `languages/` qui si toglie (`git rm`); la migrazione e WhatsApp si rigenerano in tutti e due i branch.

## Pubblicazione

`npm run zip` prepara lo zip di Barrio Suite (con `readme.txt` e sorgenti JS) e
`npm run zip:extensions` quelli delle estensioni. Tutte, tranne la migrazione e WhatsApp, si pubblicano nella
directory di WordPress.org con l'account `hellobarrio`. La migrazione e WhatsApp restano zip da caricare da Plugin →
Carica plugin. L'instradatore WhatsApp (`whatsapp-router/`) non è un'estensione: uno zip suo (`npm run zip:router`)
da caricare a mano sul sito che lo ospita, alzando prima la sua `Version`. Si aggiorna prima l'instradatore e poi i
siti: un sito nuovo con un instradatore vecchio direbbe "Fatto" a un Annulla che chiede Conferma.

## Estensioni nel sito

- `GET /extensions` (`activate_plugins`): le estensioni della directory di WordPress.org e quelle installate,
  con versione, stato, `plugin` per `/wp/v2/plugins` e `update_url`; più `error`, `can_install`, `can_delete`,
  `upload_url`.
- **Estensioni** (pagina `barrio-extensions`, `activate_plugins`, `src/Extensions.php`): una card per
  estensione, dalla directory di WordPress.org (`plugins_api()` con autore `hellobarrio`, in cache 12 ore) più
  quelle installate a mano, con Installa (e attiva), Attiva, Disattiva, Elimina (solo disattivata, con
  conferma) dalla REST di WordPress (`/wp/v2/plugins`) e Aggiorna verso la schermata di WordPress quando c'è
  una versione nuova; nella barra la ricerca e "Carica uno zip". Senza la directory (rete assente) restano
  quelle installate, con l'errore. Gli aggiornamenti sono quelli di WordPress per i plugin della directory.
