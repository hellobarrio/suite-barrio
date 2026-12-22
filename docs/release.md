# Pubblicazione e aggiornamenti (branch `main`)

Questo branch è Barrio Suite con l'updater da GitHub, per i siti dei clienti finché i plugin non sono
nella directory di WordPress.org. `wordpress` è la versione per WordPress.org: il codice è lo stesso
tranne questi file, gli unici diversi tra i due branch (ogni fase si porta da qui all'altro con un
cherry-pick, e questi file non si toccano):

- `src/Extensions.php` e `assets/src/extensions/Extensions.js`, la pagina Estensioni: qui dal catalogo
  delle release GitHub, con gli aggiornamenti; in `wordpress` dalla directory di WordPress.org;
- solo qui: `assets/src/extensions/Updates.js` (la card Aggiornamenti in Barrio → Impostazioni e il
  passaggio della messa online, che `Extensions.js` passa alle due pagine con `settingsSections` e
  `launchSteps`), `assets/icon.svg` (il logo accanto ai nostri plugin in Bacheca → Aggiornamenti), `dev/release.js`
  e lo script `release` di `package.json`, questo file;
- l'header `Update URI` di Barrio Suite e delle estensioni, e nel readme la sezione "External services" e la
  Description e il Changelog, che in `wordpress` sono senza le estensioni che non vanno su WordPress.org e senza il
  Codice del tema, e più corti per il limite di parole della directory;
- `tests/Integration/ExtensionsTest.php`, che prova la pagina Estensioni di ognuno dei due branch;
- solo qui: Codice del tema degli agenti AI, che la directory non accetta ("AI tools that generate code intended to be
  executed on the site", FAQ di WordPress.org per gli sviluppatori), cioè `modules/agents/src/ThemeFiles.php` e
  `tests/Integration/AgentsThemeFilesTest.php`; in `wordpress` mancano anche le righe che li chiamano
  (`Abilities.php`, `Module.php`, con il gruppo `code` e la chiave `files`), `code` nei gruppi di `docs/database.md` e
  negli elenchi esatti di `AgentsTest`, e i file del tema nella frase degli agenti del readme. Un sito installato da
  WordPress.org che vuole il gruppo carica lo zip di GitHub da Plugin → Aggiungi;
- `languages/`, del core e di `barrio-suite-migration` e `barrio-suite-whatsapp` (i cui file principali hanno una riga
  in più, `Update URI`): le stringhe dell'updater ci sono solo qui. Dopo un cherry-pick si rigenerano in ogni branch
  invece di risolvere i conflitti.

## Pubblicazione

Ogni estensione ha l'header `Update URI: https://github.com/hellobarrio/suite-barrio`, lo stesso di Barrio
Suite (`Extensions::REPO`; `ExtensionsTest` controlla che coincidano): una cartella nuova in `extensions/` con
quell'header entra da sola nella release successiva. L'instradatore WhatsApp (`whatsapp-router/`) non è
un'estensione: niente header, catalogo né aggiornamenti, uno zip suo (`npm run zip:router`) da caricare a mano sul sito
che lo ospita, alzando prima la sua `Version`. Si aggiorna prima l'instradatore e poi i siti: un sito nuovo con un
instradatore vecchio direbbe "Fatto" a un Annulla che chiede Conferma. Se il suo zip va anche in una release di GitHub
(`router-x.y.z`), la release è una prerelease (con l'API anche `make_latest: "false"`): togliere "Set as latest
release" non basta, perché allora la Latest la sceglie GitHub dalla versione, e una Latest senza `catalog.json` dà 404
a ogni sito, con Estensioni in errore e niente aggiornamenti. Dopo ogni release `…/releases/latest/download/catalog.json`
deve rispondere.

1. `npm run release` prepara gli zip di Barrio Suite e delle estensioni e `catalog.json`, con nome,
   descrizione, versione e requisiti presi dagli header dei plugin, e dal readme di ognuno il WordPress provato
   (`Tested up to`) e le voci del Changelog di quella versione: se mancano, lo script si ferma. WordPress propone un
   aggiornamento solo se la versione sale: prima si alza `Version` nei plugin cambiati.
2. Si caricano come asset di una nuova release del repository GitHub, con il tag (`1.0.0`…, senza `v`) sul
   branch `main`. I tag `0.1.0` e `0.1.2` puntano invece a un commit del prototipo (ora su `legacy`): i loro zip sono del
   nuovo plugin, solo il "Source code" di GitHub è del prototipo, e restano dove sono. Ogni sito legge il catalogo dell'ultima release
   (`…/releases/latest/download/catalog.json`, tenuto in cache un'ora; un errore cinque minuti, così le pagine non
   aspettano GitHub a ogni apertura).
3. Nei siti, Barrio → Extensions elenca le estensioni con Installa, Attiva, Disattiva e
   Aggiorna, usando l'installatore di WordPress; servono le capability `install_plugins`,
   `update_plugins` e `activate_plugins` (con `DISALLOW_FILE_MODS` restano solo attiva e disattiva).
   Gli aggiornamenti di Barrio Suite e delle estensioni compaiono anche in Bacheca → Aggiornamenti,
   come quelli degli altri plugin, compresi gli aggiornamenti automatici. "Visualizza i dettagli" mostra le voci del
   Changelog che sono nel catalogo e il link alla release (`Extensions::details()`); con un catalogo che non le ha,
   come quelli fino alla 0.1.7, solo il link.

Uno zip si può sempre caricare a mano da Plugin → Aggiungi nuovo plugin → Carica plugin (la pagina Estensioni ha il
link): è la strada anche sugli hosting dove WordPress non può scrivere i file senza credenziali FTP.

## Chi può pubblicare

Gli zip non hanno una firma: la garanzia di un aggiornamento è HTTPS più l'account GitHub, e chi pubblica una release
esegue codice, la notte stessa, su tutti i siti con gli aggiornamenti automatici. Quindi, sempre:

- autenticazione a due fattori obbligatoria nell'organizzazione `hellobarrio`, e permesso di scrittura sul repository
  solo a chi pubblica;
- nessun token permanente che possa creare release o caricare asset, né personale né nei segreti della CI: si pubblica
  dal browser, e un token che serve una volta ha la scadenza più breve e si revoca subito;
- prima di pubblicare, la release resta in bozza finché gli asset non sono controllati: gli zip di `npm run release` e
  `catalog.json`, nessun altro, con lo SHA-256 che GitHub mostra accanto a ognuno uguale a `shasum -a 256 *.zip
  catalog.json`; dopo, si riscarica `catalog.json` da `latest` e si guarda la versione.

La firma non c'è per scelta (dicembre 2026): perdere la chiave fermerebbe gli aggiornamenti di tutti i siti, e
un'impronta senza firma non aggiunge niente, perché sta nella stessa release. Per averla servirebbero: una coppia di
chiavi Ed25519 con la privata fuori da GitHub e dalla CI, in due copie; lo SHA-256 di ogni zip nel catalogo, e il
catalogo firmato da `dev/release.js`; nel plugin le chiavi pubbliche, quella in uso e una di riserva, e il controllo con
sodium in `Extensions`, sul catalogo appena scaricato e su `upgrader_pre_download` per lo zip. La prima release firmata
la verificano solo i siti che hanno già la versione con il controllo.

## Passaggio a WordPress.org

I siti di `main` restano su GitHub: l'header `Update URI` li esclude dagli aggiornamenti di WordPress.org anche quando i
plugin sono nella directory, e nessuno che là avesse un nostro slug può aggiornarli. Non c'è una data né un obbligo di
passare. Il giorno che si decide, il passaggio è un'ultima release su GitHub con gli zip senza `Update URI`. Arriva a
tutti i siti insieme, e chi usa il Codice del tema lo perde: un sito che lo deve tenere spegne prima gli aggiornamenti
automatici.

1. Prima Barrio Suite e le estensioni, tranne la migrazione e WhatsApp, sono nella directory: senza l'header WordPress
   le cerca lì per slug, e uno slug ancora libero lo potrebbe prendere chiunque.
2. Gli zip si fanno dal branch `wordpress` (`npm run zip` e `npm run zip:extensions`), `catalog.json` da `main`
   (`node dev/release.js`), con la stessa versione, più alta dell'ultima di GitHub: altrimenti i siti non la ricevono.
3. Prima della pubblicazione si prova su un sito solo, con gli zip caricati a mano: Bacheca → Aggiornamenti deve
   proporre la versione dopo da WordPress.org.
4. I siti la installano come ogni altra. Poi aggiornamenti, dettagli e traduzioni vengono da WordPress.org, con gli
   aggiornamenti automatici accesi com'erano ma non più solo di notte; la migrazione e WhatsApp si aggiornano caricando
   lo zip.
5. Quella release resta la Latest, senza altre dopo: la ricevono anche i siti che si aggiornano tardi.

## Estensioni e aggiornamenti nel sito

- `GET /extensions` (`activate_plugins`) e `POST /extensions/{slug}` con `action` = `install` (`install_plugins`),
  `update` (`update_plugins`), `activate`, `deactivate`: le estensioni del catalogo dell'ultima release GitHub e quelle
  installate, con lo stato; `refresh` salta la copia del catalogo dell'ultima ora ("Check for updates"), `install`
  installa e attiva; lo zip è sempre l'asset `{slug}.zip` dell'ultima release, mai un indirizzo del catalogo o della
  richiesta; un'estensione attiva in tutta la rete di un multisite non si disattiva da qui (`src/Extensions.php`).
  La risposta ha anche la versione installata e pubblicata di Barrio Suite (`suite`), che si aggiorna con
  `POST /extensions/barrio-suite` (non una copia con `.git`, a cui WordPress non propone aggiornamenti, né una versione
  non più alta di quella installata: 409), e gli aggiornamenti automatici; `action` = `delete`
  (`delete_plugins`) elimina un'estensione disattivata come Plugin → Elimina; `PUT /extensions` con `auto_update`
  (`update_plugins`, e solo se WordPress li permette) li accende o spegne per Barrio Suite e tutte le estensioni
  installate nell'opzione di WordPress `auto_update_plugins`, quella del link in Plugin; un'estensione installata
  dalla pagina li riceve se Barrio Suite li ha; `auto_update_off` dice perché in una rete non possono partire;
- `GET /launch` ha anche il passaggio `updates` (aggiornamenti automatici accesi), con il filtro
  `barrio_launch_steps`, per chi ha `activate_plugins` (non l'amministratore di un sito di un multisite, che
  non li può cambiare).

- **Estensioni** (pagina `barrio-extensions`, `activate_plugins`): una card per estensione con descrizione, versione installata e disponibile, Installa / Attiva / Disattiva / Aggiorna / Elimina (solo disattivata, con conferma); nella barra la ricerca (nome e descrizione), "Carica uno zip" (la pagina di WordPress) e "Cerca aggiornamenti" (senza la cache del catalogo). Ogni estensione resta un plugin separato, visibile anche in Plugin.
- **Impostazioni** (pagina `barrio-settings`): la card Aggiornamenti (`assets/src/extensions/Updates.js`, solo per chi ha `activate_plugins`) con la versione di Barrio Suite, "Cerca aggiornamenti" (senza la cache del catalogo), "Aggiorna a x.y.z" (con l'installatore di WordPress, come le estensioni; poi la pagina si ricarica) e "Aggiorna da solo ogni notte", salvata con il Salva della pagina. L'interruttore mette Barrio Suite e tutte le estensioni negli aggiornamenti automatici di WordPress (`auto_update_plugins`, lo stesso link di Plugin), ma i nostri plugin si aggiornano solo di notte: `Extensions::nightly()`, un evento singolo di WP-Cron alla prossima mezzanotte del sito (rimesso ogni giorno, segue fuso e ora legale; parte alla prima visita dopo mezzanotte, solo sul sito principale: in una rete Barrio Suite dev'essere attivo lì o in tutta la rete, altrimenti nessun aggiornamento arriva da solo e l'interruttore è spento, con il motivo), rilegge catalogo e versioni e usa l'aggiornatore automatico di WordPress, con il ritorno alla versione precedente se il sito dà un errore fatale; nel giro di WP-Cron di WordPress il filtro `auto_update_plugin` li salta. Una copia di sviluppo (con `.git`) non si aggiorna mai dallo zip.

## Da verificare

- **Repository GitHub**: `hellobarrio/suite-barrio`, pubblico, che è anche quello del prototipo: il nuovo plugin sta in `main` e `wordpress`, il prototipo in `legacy`, con una storia separata. Ogni sito legge la release che GitHub segna come Latest: il prototipo non pubblica release, l'instradatore sì, come prerelease (Pubblicazione, sopra); se un giorno il prototipo ne pubblicasse, servirebbe un repository a parte (`Extensions::REPO` e l'header `Update URI` di ogni plugin).
- **Repository separato per le estensioni** (da valutare): si può. Il catalogo e gli zip delle estensioni starebbero nelle release di un altro repository, con versioni e release indipendenti da Barrio Suite; `Extensions` accetterebbe gli zip di entrambi e le estensioni avrebbero il nuovo repository nell'header `Update URI`. Quelle già installate lo ricevono con un'ultima release dal repository attuale.
