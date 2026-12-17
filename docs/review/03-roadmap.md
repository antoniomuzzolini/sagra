# 03 — Roadmap

> Questa roadmap traduce in step gli ADR accettati, dopo averli messi alla
> prova. Sostituisce la sezione "Ordine suggerito" di `02-sintesi.md`, che in
> alcuni punti era sbagliata (vedi §1).
>
> **Base empirica.** Ogni affermazione marcata ✅ è stata riprodotta con un
> test temporaneo, eseguito fuori dal repository, su SQLite **e** su
> PostgreSQL 16. La suite attuale (276 test) passa già su entrambi.
>
> **Revisione.** La prima stesura è stata sottoposta a una revisione
> avversariale indipendente, su tre fronti: dipendenze, verificabilità e
> correttezza tecnica. Un verificatore ha confermato 43 dei 44 rilievi gravi,
> tutti già applicati qui. Il più importante: il primo fix proposto per la
> presa di controllo (S.2b) **non bastava**.

---

## 1. La sfida: dove "accetto tutto" sbaglia o sottovaluta un rischio

### 1.1 Un rischio che la revisione non aveva visto: presa di controllo tra associazioni ✅

Chi si registra come nuova associazione può impostare la password
dell'organizzatore di un'altra associazione, se ne conosce l'email, ed entrare
nel suo tenant. I passi sono quattro:

1. registrarsi, perché `/register` è aperto a chiunque;
2. mettere l'email della vittima su una persona del proprio tenant, cosa
   permessa perché l'unicità è controllata solo per tenant. Funziona sia
   creando una persona nuova sia cambiando la propria email con
   `PUT /me/contact`;
3. generare l'invito account, anche con il body vuoto: il token del broker è
   legato all'**email**;
4. aprire il link di reset: `Password::reset` cerca "la prima persona con
   quell'email" su **tutti** i tenant e trova la vittima.

Riprodotto su entrambi i database, in tutte e due le varianti del passo 2. Ma
il problema è più largo dell'invito. Login, "password dimenticata" e reset
scelgono sempre "la prima riga con quell'email", senza ordinamento. Su
PostgreSQL l'ordine fisico cambia dopo ogni `UPDATE`. Basta quindi un omonimo
senza password in un'altra associazione perché la vittima non riesca più a
entrare, e perché la sua "password dimenticata" imposti la password sulla riga
dell'altra associazione.

L'ADR-004 stimava "ore" per la sua raccomandazione D (indice unico parziale),
ma D **non chiude** nessuna di queste strade. Il problema vale per il SaaS e
anche per ogni istanza self-hosted, perché la registrazione è aperta ovunque.
Sono gli step **S.2a** (registrazione chiusa, già fatto) e **S.2b** (credenziali, fatto: versione finale del 3/12/2026, deploy da fare).

### 1.2 "Accetto tutto" non decide quello che gli ADR lasciavano condizionale

Diverse raccomandazioni accettate contengono un'alternativa, oppure rinviano a
una risposta che non è arrivata:

- numerazione per cassa o per evento;
- sola lettura delle edizioni passate per i responsabili;
- anni di retention;
- magic link ai responsabili;
- registry dell'immagine;
- freeze dei deploy.

Senza una risposta, alcuni step non hanno criteri di completamento: un test
non può sapere se un ex responsabile deve ricevere 200 o 403. Ho quindi fissato
un **default per ognuna** (§2, decisioni D22–D42). I default sono rivedibili:
basta che mi dici quali non ti vanno. Quattro punti però non posso deciderli
io (§11).

### 1.3 Manca la domanda che decide il perimetro: il 2027 è un pilota o il lancio?

Gli ADR dimensionano il lavoro per "centinaia di associazioni": RLS, registro
dei moduli, account globali, export automatico, Tailwind 4. Ma niente nel
codice o nei documenti indica tenant esterni reali: D19 dice "siamo in test",
non c'è fatturazione e il modello di prezzo è aperto. Se il 2027 è una
stagione pilota con poche associazioni accompagnate da te (default D22), circa
due o tre settimane di quel lavoro escono dal percorso verso maggio. Al loro
posto entra ciò che serve a una sagra vera: replica completa, cassa robusta,
strumenti per accorgersi dei guasti.

### 1.4 Le mie stime erano ottimistiche

La revisione stimava 6-8 settimane. Le verifiche le portano a circa 10-13
settimane a pieno perimetro. Alcuni esempi:

| Raccomandazione | Stima ADR | Stima rivista | Perché |
|---|---|---|---|
| Scope di tenancy (ADR-003 B) | 1-2 giorni | 4-6 giorni | Ordine dei middleware rispetto al binding, provider di autenticazione, job in coda senza contesto, `whereHas`, 10 factory che creano dati senza contesto, rientro con il cookie remember che emette `Login` e non `Authenticated` (verificato con uno scope temporaneo che fallisce in modo chiuso) |
| RLS (ADR-003 C) | 2-4 giorni | 5-8 giorni | L'utente creato da Compose è superuser e ignora la RLS anche con `FORCE`; dopo un `RESET` il worker va in errore (verificato in psql) |
| Cassa (ADR-008 A) | 2-4 giorni | 6-9 giorni | Il token di dispositivo non entra nell'app attuale: ogni middleware e `HandleInertiaRequests` presuppongono una `Person` (verificato: `TypeError`). Idempotenza e contatore vanno coordinati, altrimenti un nuovo tentativo consuma un numero |
| Reparti (ADR-007) | 2-3 giorni | 4-6 giorni | Nomi duplicati nella stessa edizione, factory che chiama "Cucina" ogni area, quattro consumatori da migrare |
| Normalizzazione telefoni (ADR-004) | ore | 2-3 giorni | Il backfill collide su dati che l'app oggi accetta (verificato) e richiede uno strumento per unire le persone doppie |

Lo sviluppatore lavora part-time e a ondate: la storia visibile mostra
un'ondata a fine luglio e nessun commit dal 5 agosto al 14 ottobre. Per questo
il calendario conta più della somma delle stime: vedi §3.

### 1.5 L'ordine suggerito in 02 era sbagliato in quattro punti

1. **Accesso per dispositivo prima di Access e Policy.** L'ADR-008 stesso dice
   che dipende dall'ADR-005. La cassa va divisa: la robustezza (idempotenza,
   numerazione) subito, il dispositivo dopo Access (step 4 contro step 11).
2. **Scadenza dei ruoli prima dei reparti.** Oggi il responsabile ritrova i
   veterani dell'anno prima solo selezionando l'edizione passata (✅). Far
   scadere i ruoli prima di introdurre i reparti gli toglie l'unico modo per
   ritrovarli. I reparti vanno prima (step 5 prima di 9.4).
3. **Indici parziali prima dell'anonimizzazione unificata.** Con l'indice
   parziale si può reinserire un telefono accanto a una riga cancellata che
   conserva ancora nome ed email. Le due cose vanno nello stesso step (1.4).
4. **ADR-004 dopo ADR-003.** Lo stesso ADR-003 chiedeva il contrario. Le
   credenziali globali (step 6) vanno prima dello scope (step 10).

### 1.6 Problemi trascurati da tutta la revisione

- **Cancellare un evento cancella incassi e fatture** ✅. Le FK sono in
  cascade, quindi spariscono ordini, righe d'ordine, forniture e allegati; il
  PDF resta su disco senza riga. Il messaggio di conferma parla solo di "aree
  e turni".
- **Con una sola cassa gli ordini non registrano la cassa** ✅. La pagina
  nasconde il selettore e la vendita prende la cassa solo dalla sessione,
  quindi `till_id` resta vuoto. La riconciliazione per cassa sarebbe
  impossibile proprio nel caso più comune.
- **Una migrazione già applicata potrebbe non aver fatto nulla in produzione**
  ✅. La normalizzazione delle email (`2026_07_22_000002`) cattura l'errore di
  unicità dentro la transazione. Su PostgreSQL la transazione resta abortita,
  il commit diventa un rollback e la migrazione risulta comunque eseguita. Se
  in produzione c'era anche una sola collisione di maiuscole, nessuna email è
  stata convertita, e chi ha un'email con maiuscole non riesce più a entrare
  con la password.
- **"Password dimenticata" non normalizza l'email**, a differenza del login.
  Con la maiuscola iniziale messa dalla tastiera del telefono, il link non
  arriva, e la risposta neutra non lo fa capire. *Corretto con S.2b
  (verificato nello 0.4); il recupero con link magico ha ancora il problema
  (1.5).*
- **Nessuna osservabilità.** Nessun error tracking, gli healthcheck di worker e
  scheduler sono disattivati, e la cassa non registra i fallimenti di rete. Le
  misure che dovrebbero decidere la cassa offline e i canali a pagamento non
  hanno strumenti, e si possono raccogliere solo in stagione.
- **La cassa ferma da due ore risponde 419** (CSRF scaduto con
  `SESSION_LIFETIME=120`) al primo "Incassa". È proprio il caso in cui il
  cassiere riprova e duplica l'ordine.
- **Un 422 è la forma sbagliata con Inertia:** apre il modale d'errore. Gli
  errori di dominio vanno trasformati in errori di validazione.
- **Fuso orario** ✅. La sessione Postgres è in UTC, l'app in `Europe/Rome`. Un
  turno delle 19:00 viene salvato e riletto come "19:00 UTC". Formattazione e
  confronti in SQL sono coerenti, ma `isPast()` in PHP sbaglia di 1-2 ore: lo
  usano il notifier dei posti liberati e la scadenza dei magic link.
- **La cancellazione da parte dell'organizzatore** lascia le iscrizioni future
  assegnate: il turno risulta coperto da una persona cancellata ✅.
- **Un ex responsabile** vede ancora il link d'invito attuale del tenant,
  l'elenco di tutte le persone, e può segnare pagati gli ordini dell'edizione
  corrente ✅.
- **I file in `storage/app/private` finiscono dentro l'immagine Docker**
  (`.dockerignore` non li esclude): un problema se l'immagine diventa pubblica.
- **Alcuni test con date fisse** (luglio 2026) hanno cambiato significato con
  il passare del tempo: oggi verificano turni passati invece che futuri.

### 1.7 Dove l'accettazione in blocco mette insieme cose in tensione

- **Magic link ai responsabili (ADR-004) e minimizzazione (ADR-010).**
  Accettare il primo rende ufficiale da subito un link che, se inoltrato, apre
  per un anno i telefoni dei volontari. La minimizzazione invece arriverebbe
  mesi dopo. Le due decisioni vanno legate (D26).
- **Retention (ADR-010) e appartenenza per reparto (ADR-007).** Pseudonimizzare
  dopo tre anni cancella proprio il "ha lavorato in cucina" che ADR-007 vuole
  conservare. Serve una retention a due livelli (D39).
- **Contratto `ModuleDefinition` (ADR-006) prima della replica completa.** Con
  un solo chiamante reale è generalizzazione prematura. Prima serve la replica
  completa (step 5.4); il contratto si estrae al secondo chiamante.
- **GDPR "fuori dal codice, più avanti".** `/join` raccoglie nome e telefono
  senza informativa, e la registrazione crea un titolare senza contratto
  art. 28. Per una qualunque associazione che non sia la tua, è un prerequisito
  (step 8), non un dettaglio del gruppo 5.
- **Fiscalità "prima di progettare la parte fiscale".** Il regime fiscale può
  ribaltare l'ADR-008: se serve un registratore telematico, la cassa di Fieste
  diventa un pre-conto. Il consulto va fatto ora (D32), non dopo.

---

## 2. Decisioni consolidate (D22–D42)

Le decisioni marcate **⚠ conferma** sono irreversibili o dipendono da
informazioni che ha solo il maintainer. Le altre sono default che la roadmap
usa: cambiarne uno tocca solo gli step indicati. Lo step **D** le trascrive in
`docs/dominio-e-decisioni.md`.

| # | Decisione (default) | Sostituisce / precisa | Step |
|---|---|---|---|
| D22 | **Il 2027 è una stagione pilota** con 1-5 associazioni accompagnate. Registrazione pubblica **chiusa** (flag `REGISTRATION_ENABLED`, spento di default); le associazioni entrano con un invito monouso. **✔ confermata** (16/10/2026). Oggi non ci sono associazioni esterne. | ADR-003, ADR-006, ADR-010 (perimetro) | S.2a, 8.0, 8, §9 |
| D23 | **Use-case-first** al posto di API-first. Ogni mutazione con effetti collaterali o con più ingressi passa da una Action, che riceve l'attore e verifica l'autorizzazione d'ingresso. D12 (MCP in Python) sospesa. | Regola 4, D5 (parte API), D12 | 1.4, 1.7, 4.1, 5.4, 9, 11 |
| D24 | **I Turni sono un modulo di base.** Il flag per evento nasconde l'interfaccia **e** silenzia le notifiche automatiche. | D21 (parte Turni) | 1.6 |
| D25 | **Credenziali globali.** Un'email appartiene al massimo a **un account** (persona con password) su tutta l'istanza, comunque sia scritta: lo garantisce l'indice parziale `people_account_email_unique` su `lower(email)`, e le verifiche confrontano anche loro `lower(email)`. L'anagrafica resta per tenant, e i volontari senza password possono avere la stessa email in più associazioni. I token di set-password e di reset sono legati alla **persona** (tabella `password_tokens`, con hash), non all'email. **Login, password dimenticata e conferma password** considerano solo gli account. Un'email che appartiene già a un altro account viene rifiutata in tre casi: dall'invito account, dal cambio d'email di chi ha una password e da un link di set-password che la reclama dopo che un altro account l'ha presa. **Limite noto:** la stessa email non può avere un account in due associazioni (fino ad ADR-004 C). | ADR-004 D, corretta | S.2b, 6 |
| D26 | **Accesso per ruolo** (✔ confermato il 16/10/2026). **Responsabili e organizzatori** entrano con invito, completano la registrazione con una password e poi fanno login (il D19 originale; l'invito account esiste già). **I volontari** restano con il link magico. Per nominare un responsabile serve l'email; chi ha un ruolo o una password non riceve link magici. | D19 | 1.9, 7, 9.4 |
| D27 | **Ruolo per edizione.** Dà accesso operativo finché l'edizione non è conclusa, più **30 giorni** (per le fatture che arrivano dopo la sagra). Dopo, l'edizione resta in **sola lettura** per chi vi ha avuto un ruolo: Panoramica, Calendario, Volontari dell'edizione (contatti mascherati), Gestione turni senza azioni, senza elenco di tutte le persone e senza link d'invito, Forniture senza scrittura. Cassa e Comande rispondono 403. `auth.role` resta `manager`. Le Policy controllano l'evento del **record**, non quello della sessione. Tabella completa in 9.4. | ADR-005, domanda 9 | 0.3, 9.4 |
| D28 | **Reparto stabile per tenant** (`departments`) per appartenenza, notifiche e replica. Ruoli e roster restano per edizione. Il roster del responsabile mostra anche i **veterani del reparto delle ultime 3 edizioni**, con i contatti mascherati. | ADR-007, domanda 10 | 5 |
| D29 | **Cassa.** Contatore con lock e idempotenza obbligatoria; ogni ordine registra la sua cassa, e una cassa con ordini non si cancella; cambi di pagamento tracciati; riepilogo per cassa e per serata. **Numerazione e tagliandi** (dal flusso reale della sagra pilota, 16/10/2026): un **numero unico per ordine**, assegnato **solo agli ordini con piatti da preparare**, così la cucina chiama una sequenza senza buchi anche quando la cassa bevande vende; **un tagliando per ogni piatto** con il punto di ritiro stampato (oggi scritto a mano); **le bevande a tagliandino**, senza numero e senza coda, ritirate quando si vuole. Fieste stampa tutti i tagliandi (step 4.7). Caso reale: 2 casse in contemporanea, una per tutto e una per bevande e patatine. **✔ Deciso il 16/10/2026:** alla sagra 2027 resta la cassa **a noleggio** (configurata a inizio sagra, stampa scontrini e tagliandini, ha un display per i numeri). La cassa di Fieste si prova prima su **eventi piccoli**; sostituire il noleggio si valuta per il 2028, con dispositivi, stampanti e un display propri (step 4.7 e 4.8). | ADR-008, domanda 2 | 1.1, 4, 11 |
| D30 | **Casse nel 2027: un account dedicato** con password e ruolo solo sull'area Cassa, già collegato sui tablet (✔ confermato il 16/10/2026). Nessun terzo sistema di accesso. L'accesso per dispositivo con QR resta in traccia C. | ADR-008 B (8b) | 4.5, 11 |
| D31 | **Cassa offline** decisa a **ottobre 2027** sui dati raccolti durante gli eventi piccoli in cui si prova la cassa di Fieste (D29). La strumentazione va attivata prima del primo di questi eventi. | ADR-008 B | 3.2, 4.5, §9 |
| D32 | **Fiscalità:** Fieste **non emette documenti fiscali**: è una cassa gestionale, che per chi deve certificare lavora affiancata a un registratore telematico o alla procedura web dell'Agenzia. Le comande sono marcate "documento non fiscale". La ricerca del 16/10/2026 (`04-fiscalita-cassa.md`) ha trovato che **le Pro Loco hanno perso il regime 398/91 dal 2026**. Consulto con un commercialista **entro novembre 2026** con le domande di quel documento. L'organizzazione pilota è una **ODV iscritta al RUNTS**: se è nel regime forfettario dell'art. 86 e resta sotto 85.000 € di proventi commerciali, secondo le fonti non deve emettere scontrini fiscali (domanda 2 del documento, da confermare). **⚠ azione tua** | ADR-008 | 4.4, §9 |
| D33 | **Un evento con ordini, forniture o allegati non si cancella.** | nuova | 1.3 |
| D34 | **Un solo percorso di cancellazione delle persone**, cioè l'anonimizzazione, con indici unici parziali `WHERE deleted_at IS NULL`. | ADR-010 A, ADR-004 | 1.4 |
| D35 | **Errori di dominio come errori di validazione** in italiano (redirect con errore), mai un 500 né un 422. | ADR-002 p.4, corretta | 1.2, 1.3, 1.4 |
| D36 | **Fuso orario.** La connessione PostgreSQL usa `UTC` in modo esplicito: la produzione è vuota (S.1), quindi non c'è nessun dato da reinterpretare. Gli orari dei turni sono **l'ora locale dell'evento**. In lettura, un cast comune reinterpreta i timestampTz come ora locale. Finché il cast non c'è, niente confronti in PHP sui timestampTz. | nuova | S.1, 0.1, 1.8 |
| D37 | **Infrastruttura:** volume Docker per gli allegati (S3 rinviato); runtime PHP 8.4; immagine costruita in CI e pubblicata su GHCR (pubblica, amd64); deploy per tag con le migrazioni come passo separato; freeze calcolato dalle fasi di servizio dei tenant. | ADR-011 | S.3, 2.1, 2.2a, 2.2b, 2.3 |
| D38 | **Associazioni esterne solo su una VPS in UE.** Il tunnel domestico serve solo per sviluppo e demo. Il trasloco conserva dominio, `APP_KEY` e chiavi VAPID. Oggi la produzione gira su un PC di casa: 8.1 è consigliato prima di maggio anche per la sola sagra del maintainer (se cadono la connessione o il PC di casa, la cassa si ferma), ed è obbligatorio prima della prima associazione esterna. | ADR-011, domanda 14 | 8.1 |
| D39 | **Conservazione fino alla richiesta di cancellazione** (scelta del maintainer, 16/10/2026): lo storico resta finché la persona non chiede di essere cancellata, e la cancellazione la anonimizza (step 1.4). In più, **chi non ha attività da 5 anni viene anonimizzato** (confermato il 16/10), con un report in dry-run prima dell'esecuzione. Si fa dopo la stagione. | ADR-010, domanda 11 | §9 |
| D40 | **Mercato solo Italia:** `Europe/Rome`, normalizzazione dei telefoni `+39`, niente i18n del frontend. | domanda 16 | §9 |
| D41 | **Regole di scrittura del codice e dei dati:** niente `try/catch` su errori DB dentro una transazione (si usano `createOrFirst`, savepoint o `ON CONFLICT`); ogni migrazione di dati è preceduta da un comando di controllo con `--dry-run` eseguito in produzione e provata su un dump. | nuova | 1.4, 4.1, 5.2, 6, §9 |
| D42 | **Open core:** non blocca nulla. Per ora: test architetturale e flag; il registro dei moduli è rinviato al secondo chiamante o alla risposta sul modello open core. | ADR-006 B, ridotta | 0.6, 5.4, §9 |

---

## 3. Calendario

La stagione (maggio-settembre) è un vincolo rigido: in stagione si fanno solo
hotfix. Le misure che decidono gli investimenti del 2028 si raccolgono solo in
stagione.

| Traguardo | Data | Cosa deve essere vero |
|---|---|---|
| **T0** | entro fine ottobre 2026 | S.1, S.2a e S.3 fatti: produzione vuota (S.1, ✔), registrazione chiusa (✔), allegati e database al sicuro (S.3 ✔ codice, deploy da fare). Decisioni scritte (D, ✔). |
| **T1** | fine gennaio 2027 | Credenziali tra associazioni (S.2b, ✔ codice); step 0 completo; correzioni puntuali (1.1-1.8); rilascio affidabile (2.1, 2.2a, 2.2b); reparti e replica completa (5.1-5.4); ingresso su invito (8.0). Le associazioni replicano l'edizione tra febbraio e aprile: replica e reparti devono essere pronti prima. **✔ codice completo** con l'8.0 (8/12/2026); deploy e migrazioni da fare (maintainer). |
| **T2** | 15 aprile 2027 (**freeze strutturale**) | In produzione: strumentazione (3), freeze calcolato (2.3), credenziali (6), minimizzazione (7), roster dei veterani (5.5), requisiti legali (8) e trasloco sul server (8.1). Ogni blocco della traccia B si fa tutto o si rimanda tutto (§8). |
| Stagione | maggio-settembre 2027 | Solo hotfix, con il freeze calcolato (2.3). Raccolta delle misure. Alla sagra la cassa è quella a noleggio (D29). |
| Dopo | da ottobre 2027 | Traccia C (§9), decisa sulle misure. |

**Cassa.** Con la cassa a noleggio alla sagra 2027 (D29), il blocco 4 e gli
step 3.2 e 1.1 non sono più legati a T1 e T2: si fanno **prima del primo
evento piccolo** in cui si prova la cassa di Fieste. Vedi l'introduzione del
blocco 4.

**Capacità.** Traccia S, step D, step 0 e traccia A senza la cassa valgono
circa 33 giorni di lavoro; la cassa per gli eventi piccoli circa 5; la traccia
B circa 20. A due giorni a settimana, da metà ottobre a metà aprile ci sono
circa 50 giorni: la traccia A ci sta, e resta spazio per buona parte della B o
per la cassa.

**Linea di taglio.** Se a fine febbraio T1 non è chiuso, la traccia B slitta a
ottobre 2027. In ogni caso gli step della traccia A previsti per T2 hanno la
precedenza sui blocchi B e sulla cassa.

---

## 4. Regole comuni a ogni step

- **Niente PR: un commit per ADR**, con push diretto sul branch di lavoro
  (scelta del maintainer, 16/10/2026). Il commit di uno step contiene il
  codice, i test e l'aggiornamento di questa roadmap. Uno step che non
  riguarda un ADR (per esempio D) ha un commit suo. La suite deve essere
  verde su SQLite **e** PostgreSQL. Prima dello step 0.1, che porta
  PostgreSQL in CI, la variante PostgreSQL si esegue in locale; dallo 0.1
  la esegue la CI a ogni push. L'esito va
  nel messaggio di commit e nella nota "Esito" dello step.
- **Test "bug".**
  - Lo step 0 congela anche i comportamenti sbagliati, con test chiamati
    `test_bug_…`. Asseriscono lo **stato attuale** e hanno un docblock
    `@see docs/review/03-roadmap.md step X`.
  - Lo step che corregge il bug **inverte** l'asserzione nello stesso commit.
    Un test non si cancella mai per far passare la CI.
  - Un test bug che asserisce un 500 causato da una violazione di vincolo fa
    **una sola** richiesta che fallisce, come ultima azione, senza asserzioni
    sul database dopo: su PostgreSQL la transazione del test resta abortita. Lo
    stato del database si verifica nel test invertito.
- **I test P1** dell'audit di copertura non stanno nello step 0, salvo quelli
  elencati nella sua intestazione. Diventano precondizione dello step che tocca
  la loro area, nella voce "Prima del cambio".
- **Migrazioni:**
  - compatibili all'indietro: la versione N-1 dell'app funziona con lo schema
    N, e la versione N tollera le scritture fatte dalla N-1 dopo la
    migrazione (finestra di deploy del 2.2b e rollback automatico);
  - le migrazioni di dati seguono D41 (controllo `--dry-run` in produzione,
    prova su un dump);
  - mai modificare una migrazione già applicata: si scrive una migrazione
    correttiva.
- **Deploy manuale** (il cron è spento da S.1) con verifica di `/up` dopo ogni
  step. La produzione è vuota (S.1), quindi non c'è nessun allegato da copiare
  fuori e ricopiare prima che il volume di S.3 sia in produzione. Dal 2.2b in
  poi si fa il deploy per tag.
- **Completato quando.** Se uno step non lo dice in modo esplicito, vale il
  default: test elencati verdi su SQLite e PostgreSQL in CI, test bug citati
  invertiti nello stesso commit, deploy fatto e `/up` verificato.
- **Documentazione:** lo step aggiorna `docs/` se cambia una decisione o un
  comportamento visibile.

Formato degli step: **ADR · Dipende da · Decisione · Stima**, poi *Cosa*,
*Test*, *Completato quando*. Le stime sono in giorni di lavoro effettivo.

---

## 5. Traccia S — urgenze (prima dello step 0)

Lo step 0 è la copertura. Una vulnerabilità sfruttabile oggi però non aspetta
la copertura: l'hotfix porta con sé i propri test di regressione, che sono a
loro volta copertura.

### S.1 — Mettere al sicuro la produzione (operativo, nessun codice) — produzione vuota (3/12/2026)

ADR-011, ADR-004 · Dipende da: — · Decisione: — · Stima: 1-2 ore

**Esito.** Il maintainer ha confermato il 3/12/2026 che il database di
produzione non contiene dati. Di conseguenza:
- **le query 1-5 non hanno niente da trovare:** non ci sono email condivise,
  email da normalizzare, token di reset né allegati;
- **la query 6 non serve più.** Fissare `UTC` sulla connessione (D36) non
  reinterpreta nessun dato, quindi non serve una migrazione (D41). Lo fa lo
  0.1;
- **dump e copia degli allegati non servono:** non c'è niente da salvare;
- **spegnere l'auto-deploy resta valido:** i deploy restano manuali fino al
  2.2b (§4).

Due avvertenze:
- **La query 2 va ripetuta prima dello step 6.** Le persone inserite da qui
  in poi possono avere email non normalizzate.
- **La registrazione è aperta.** Su un'installazione senza associazioni
  resta aperta per il primo che arriva (S.2a). Subito dopo il deploy, crea tu
  la prima associazione: la registrazione si chiude da sola.

Il piano originale:

*Cosa*
- Spegnere il cron o il Task Scheduler dell'auto-deploy. Ogni merge su `main`
  ricrea il container e cancella gli allegati: d'ora in poi i deploy sono
  manuali.
- Copiare fuori dal container gli allegati
  (`docker compose cp app:/app/storage/app/private …`) e fare un `pg_dump`
  manuale su un supporto esterno.
- Eseguire in produzione queste query diagnostiche e annotare i risultati in
  una nota **privata**, fuori dal repository perché contengono dati
  personali:
  1. email presenti in più tenant
     (`SELECT email, count(DISTINCT tenant_id) … HAVING count(DISTINCT tenant_id) > 1`);
  2. email non normalizzate
     (`SELECT count(*) FROM people WHERE email <> lower(trim(email))`);
  3. token di reset creati per email che esistono anche in altri tenant
     (`password_reset_tokens` incrociata con `people`);
  4. tenant esistenti: quali non riconosci;
  5. righe di `supply_attachments` il cui file non esiste più;
  6. fuso della sessione vista dall'app:
     `docker compose exec app php artisan tinker --execute="dump(DB::selectOne('show timezone'))"`.

*Completato quando*
- `crontab -l` (o il Task Scheduler) non contiene più il deploy;
- dump e copia dei file esistono fuori dalla macchina;
- le sei query hanno un risultato annotato. Se la 1 o la 3 trovano casi reali,
  avvisa le persone coinvolte e reimposta le loro password. Se la 6 non dà
  `UTC`, lo step 0.1 non imposta UTC e serve prima una migrazione dei dati
  (D41).

### S.2a — Registrazione chiusa ✔ fatto (16/10/2026)

La registrazione di nuove associazioni è chiusa appena ne esiste una; un
`REGISTRATION_ENABLED=true` la riapre. Un'installazione nuova, senza
associazioni, resta aperta per il primo organizzatore. Le pagine nascondono il
link. Il `POST /register` ha un throttle. Test: `RegistrationTest` (4 test
nuovi, che falliscono sul codice precedente). Con una sola associazione in
produzione, questo basta a chiudere la presa di controllo di §1.1, perché
nessuno può creare la seconda.

### S.2b — Credenziali tra associazioni ✔ fatto (3/12/2026, deploy da fare)

Va fatto **prima di 8.0**, cioè prima di far entrare la seconda associazione
del pilota. Fino ad allora S.2a basta.

**Esito.** La versione finale è il commit `4cfe474` arrivato su `main` il
3/12/2026, unito al branch con un merge. La prima versione del branch
(16/10/2026) metteva le regole in `App\Support\Credentials`; è stata
sostituita e il file è stato cancellato. La versione finale:
- lega i token di set-password e di reset alla **persona**, con la tabella
  `password_tokens`: hash SHA-256, scadenza di 7 giorni per l'invito e di 1
  ora per il reset. Il link non porta più l'email, e i vecchi token di
  `password_reset_tokens` sono cancellati;
- ammette **un solo account per email** su tutta l'istanza, con l'indice
  parziale `people_account_email_unique`;
- rifiuta un'email che appartiene a un altro account in tre punti:
  - l'invito account;
  - il cambio d'email di chi ha una password;
  - il link di set-password, quando un altro account ha preso l'email dopo
    l'invito;
- fa considerare solo gli account al login, a "password dimenticata" e alla
  conferma password;
- revoca i token pendenti quando una persona viene cancellata o
  anonimizzata.

**Test.**
- `tests/Feature/Auth/CrossTenantAccountTest.php` (da `main`, 6 test). Il
  primo test crea la seconda associazione con `/register`, quindi ora
  riapre la registrazione con la configurazione: S.2a la chiude appena
  esiste un'associazione.
- `tests/Feature/Security/CrossTenantTakeoverTest.php` (del branch, ora 22
  casi), adattato alla versione finale. Resta il suo valore aggiunto: gli
  ingressi da cui arriva l'esca (`/people`, `/join` più `/me/contact`) e
  l'ordine delle righe su PostgreSQL.

Prima dell'adattamento, sul codice di `main` 13 casi su 19 fallivano, ma
nessuno per un buco di sicurezza:
- messaggi diversi;
- il token del broker non è più valido;
- tre casi partivano da due account con la stessa email, uno stato che
  l'indice ora impedisce;
- i comportamenti cambiati di proposito, elencati sotto.

Suite completa verde (315 test) su SQLite e su PostgreSQL 16 con fuso
`Europe/Rome`. Se si toglie il controllo in `NewPasswordController`, falliscono
sia il test dell'invito pendente sia quello di `main`.

**Deviazioni dal piano**
1. **Token legati alla persona.** Il piano lasciava il broker di Laravel,
   legato all'email, e correggeva le ricerche con delle closure. La versione
   finale toglie la causa: un token non può più raggiungere un'altra
   persona con la stessa email.
2. **Indice unico parziale su `email`.** È una parte dello step 6, anticipata
   qui.
3. **Il limite noto di D25 è sparito.** Un volontario presente in più
   associazioni con la stessa email ora può ricevere un invito account. Chi
   ha una password può passare a un'email che altrove usa solo un volontario
   senza password. Resta il limite opposto: la stessa email non può avere un
   account in due associazioni. D25 è aggiornata.
4. **Invito pendente e account che passa alla sua email.** Il passaggio è
   permesso; il link pendente però non può più reclamare l'email. Nella
   versione del 16/10 era rifiutato il passaggio.
5. **"Password dimenticata" solo per chi ha una password.** Decide il punto
   aperto dello step 1.9.

**Da fare (tuo)**
- Fare il deploy e verificare `/up`. La produzione è vuota (S.1): le query
  1 e 3 e la procedura degli allegati non servono.
- **Messaggi di rifiuto incoerenti.** L'email già usata da un altro account
  viene rifiutata in tre modi diversi:
  - l'invito e il link di set-password dicono "Questa email è già usata da
    un altro account.";
  - la modifica da parte dell'organizzatore dice "C'è già una persona con
    questa email.";
  - `settings/profile` mostra il messaggio predefinito di Laravel, in
    inglese.

  Da uniformare, insieme alle correzioni puntuali dello step 1.

**Il piano originale**


ADR-004, ADR-003 · Dipende da: S.2a · Decisione: D22, D25 · Stima: 1 giorno

*Prima del cambio (test rossi sul codice attuale)*

Nel file `tests/Feature/Security/CrossTenantTakeoverTest.php`, derivato dal
test di verifica:

- `test_account_invite_without_body_checks_the_stored_email`: esca creata con
  `POST /people`, invito senza email nel body (il percorso del test di
  verifica);
- `test_me_contact_then_account_invite_cannot_take_over_another_tenant`;
- `test_password_reset_never_reaches_another_tenants_person`;
- `test_a_passwordless_namesake_elsewhere_never_blocks_login`: omonimo creato
  sia con `POST /people` sia con `/join` più `PUT /me/contact`;
- `test_forgot_password_reaches_the_row_with_a_password`.

Su PostgreSQL gli ultimi tre fanno prima un `UPDATE` della riga della vittima,
per portare l'omonimo in testa all'heap.

*Cosa*
- **Invito account.** `PersonController::accountInvite` controlla l'email
  **effettiva** (`$data['email'] ?? $person->email`, quindi anche quella già
  salvata quando il body è vuoto) contro **qualunque** riga non cancellata di
  un altro tenant, con o senza password. Errore di validazione: "Questa email
  è già usata su Fieste". Il controllo dell'invito non va mai ristretto alle
  righe con password: riaprirebbe la presa di controllo dei responsabili senza
  password (D26).
- **Profilo e anagrafica.** `PersonController::update`,
  `Settings\ProfileUpdateRequest` e `Volunteer\ProfileController::updateContact`
  (`PUT /me/contact`), quando la persona modificata ha una password,
  rifiutano un'email che in un altro tenant appartiene a una riga con
  password. Il controllo scatta solo se l'email **cambia**, così chi ha un
  omonimo senza password altrove può continuare a modificare il proprio nome.
- **Login.** Credenziali con closure
  `fn ($q) => $q->whereNotNull('password')->orderBy('id')`.
- **Password dimenticata e reset.** Closure che **preferisce** la riga con
  password senza escludere le altre
  (`orderByRaw('case when password is null then 1 else 0 end')->orderBy('id')`),
  così l'invito a chi non ha ancora una password continua a funzionare.
- Se S.1 ha trovato email condivise, gestirle a mano prima del deploy.

*Test*
- i cinque test sopra, verdi su SQLite e PostgreSQL;
- `test_editing_with_unchanged_email_works_when_a_namesake_exists_elsewhere`;
- `test_invite_is_refused_when_a_passwordless_namesake_exists_elsewhere`, che
  documenta il limite noto di D25;
- `ManagePeopleTest::test_the_invited_person_can_set_a_password_and_log_in`
  resta verde;

*Completato quando*
- i test sono verdi su entrambi i motori;
- il deploy è in produzione;
- se S.3 non è ancora in produzione, il deploy segue la procedura di S.3: si
  copia fuori `storage/app/private` prima dell'`up`, poi la si ricopia dentro
  e si verifica il download di un allegato.

*Nota.* Restano allo step 6 l'indice parziale, la validazione globale
completa e il comando di controllo.

### S.3 — Volume per gli allegati, backup automatici, prova di restore ✔ fatto (2/12/2026, deploy e prova in produzione da fare)

ADR-011, ADR-010 · Dipende da: S.1 · Decisione: D37 · Stima: 0,5 giorni più
le operazioni

**Esito.** Il codice e la documentazione sono fatti. Restano da fare il
deploy e i due criteri di completamento, che si verificano solo in produzione
(vedi *Da fare*).

- **Volume.** Gli allegati stanno nel volume `app_storage`, su
  `/app/storage/app`. Il `.dockerignore` tiene fuori dall'immagine allegati e
  backup. Il Dockerfile ricrea le cartelle vuote, così un volume nuovo nasce
  con le cartelle e il proprietario giusti.
- **Backup.** Il servizio `backup` usa `postgres:16-alpine` con crond e gira
  alle 03:30, ora italiana. Ogni notte scrive in `BACKUP_DIR` una cartella
  `sagra-AAAAMMGG-hhmmss` con:
  - `db.dump`;
  - `storage.tar.gz`;
  - `SHA256SUMS`.

  La cartella viene scritta con un nome `.partial-` e rinominata solo dopo
  aver riletto tutto. La rotazione a 30 giorni segue la data nel nome e gira
  solo dopo un backup riuscito.
- **Report degli orfani.** `php artisan attachments:orphans` elenca gli
  allegati senza file (exit 1). Serve anche alla query 5 di S.1.
- **`DEPLOY.md`.** Documenta il volume, lo spostamento una tantum degli
  allegati, i backup e il restore, sulla stessa macchina e su una nuova (il
  caso dell'8.1). Non dice più "stateless".
- **Smoke test.** `scripts/smoke/storage-persistence.sh` e
  `scripts/smoke/backup-restore.sh`, con `lib.sh` e `compose.smoke.yml` in
  comune.

**Verifiche fatte (2/12/2026)**
- Suite completa (302 test) verde su SQLite e PostgreSQL 16; Pint pulito;
  shellcheck pulito.
- Il test del comando fallisce se il comando non riconosce più gli orfani.
- I due smoke test passano: 4 controlli il primo, 22 il secondo. Ognuno
  fallisce davvero quando lo si rompe apposta (senza il volume; con un backup
  che salta una tabella e metà dei file).
- Un file finto messo negli allegati, nei backup e in un file `.sqlite` del
  checkout non entra nell'immagine.
- Le procedure di `DEPLOY.md` sono state eseguite davvero su uno stack
  isolato, partendo dal compose senza volume:
  - spostamento una tantum, con 2 allegati su 2 ritrovati anche dopo un
    `--force-recreate`;
  - restore del database (la riga aggiunta dopo il backup sparisce);
  - restore dei file;
  - restore su una macchina nuova (dati e 32 migrazioni).
- `pg_restore --file=/dev/null` scopre un dump troncato, che `--list` non
  vede.

**Deviazioni dal piano**
1. **La "copia verso uno storage esterno" è una cartella su un altro
   disco.** `BACKUP_DIR` punta a un disco esterno, a un NAS o a una cartella
   sincronizzata. Il servizio non carica nulla in rete da solo: un upload
   automatico, per esempio con restic su object storage UE come suggerisce
   ADR-011, resta da fare. In cambio `BACKUP_DIR` deve contenere un file
   `.fieste-backups` creato a mano: se manca, il backup fallisce. Così un
   disco esterno non montato non finisce, senza che nessuno se ne accorga,
   per riempire il disco del server. Il default `./backups` fallisce finché
   non lo si configura.
2. **Aggiunte che il piano non chiedeva:**
   - un healthcheck che diventa *unhealthy* dopo un backup fallito e anche
     quando l'ultimo backup ha più di 26 ore, così si vede anche un backup
     mai partito;
   - un primo backup all'avvio, se non ce n'è uno delle ultime 24 ore, così
     un errore di configurazione si vede subito dopo il deploy;
   - le variabili `BACKUP_CRON`, `BACKUP_MAX_AGE_HOURS` e `BACKUP_UID`;
     l'ultima serve, su Linux, a un client di sincronizzazione che gira come
     utente, perché i backup sono di root e leggibili solo da root.
3. **Il volume è montato anche su `worker` e `scheduler`, non solo su
   `app`.** Altrimenti un comando o un job lanciato lì vedrebbe un disco
   vuoto: `attachments:orphans`, per esempio, segnalerebbe ogni allegato.
4. **Nel `.dockerignore` anche `**/*.sqlite`.** Prima `*.sqlite` escludeva
   solo i file nella radice; lo scopo è lo stesso, niente dati nell'immagine.
5. **Gli smoke test non costruiscono l'immagine:** usano `SMOKE_IMAGE`
   (default `sagra:latest`). Girano su un progetto Compose isolato, con un
   loro file di env e senza porte pubblicate, quindi si possono lanciare
   accanto a uno stack in uso. Richiedono Compose 2.24.4 o successivo.
6. **Verificato su un'immagine sostitutiva.** Qui la build del Dockerfile
   vero non si può fare: il proxy blocca `deb.debian.org`, quindi
   `install-php-extensions` non gira. Gli smoke test sono girati su
   un'immagine Ubuntu con PHP 8.3, con gli stessi passi di runtime del
   Dockerfile e lo stesso entrypoint.

**Non verificato:**
- ~~la build e l'avvio con l'immagine FrankenPHP vera~~: verificati dal job
  `image-smoke` dello step 0.13 (4/12/2026), con i due smoke test verdi;
- i comandi di `DEPLOY.md` su Windows con Docker Desktop (PowerShell, un
  `BACKUP_DIR` su un'altra unità);
- una notte vera alle 03:30 e la notte del cambio d'ora: crond è stato
  provato solo con orari ravvicinati;
- la nota su Neon.

**Da fare (tuo)**
- Scegliere `BACKUP_DIR` su un disco esterno, un NAS o una cartella
  sincronizzata, e crearci il file `.fieste-backups`.
- Fare il deploy con l'auto-deploy spento (S.1). La produzione è vuota, quindi
  "Moving existing attachments into the volume (once)" in `DEPLOY.md` non
  serve: basta un `docker compose up -d`.
- **Completato quando:**
  - un allegato caricato in produzione sopravvive a un
    `docker compose up -d --force-recreate app`;
  - è stato provato il restore dell'ultimo backup notturno.
- L'informativa privacy (step 8) deve dire che i dati delle persone
  cancellate restano nei backup fino a 30 giorni (ADR-010).

**Il piano originale**

*Cosa*
- `docker-compose.yml`: volume per `storage/app` del servizio `app`.
- `.dockerignore`: escludere `storage/app/*`.
- Un servizio di backup: `pg_dump` notturno più copia dei file verso uno
  storage esterno, con rotazione di 30 giorni.
- Procedura di deploy del volume: copia fuori, deploy, copia dentro, verifica
  dei download.
- Report delle righe orfane (righe di `supply_attachments` senza file).
- `DEPLOY.md`: togliere "stateless" e documentare backup e restore.

*Test*
- `scripts/smoke/storage-persistence.sh`: un file scritto sopravvive a
  `up --force-recreate`;
- `scripts/smoke/backup-restore.sh`: dump, restore su un database di prova,
  `migrate:status` senza pending, conteggi delle righe uguali.

Per ora si eseguono a mano; dal 0.13 li esegue la CI.

*Completato quando* un allegato caricato in produzione sopravvive a una
ricreazione del container, e il restore dell'ultimo backup notturno è stato
provato davvero.

### D — Registro delle decisioni ✔ fatto (16/10/2026)

Stima: mezza giornata · in parallelo a S

**Esito.** Il commit tocca solo la documentazione: `docs/dominio-e-decisioni.md`
e `docs/schema-core.md`.
- D22–D42 sono trascritte in una sezione nuova di §2, con una colonna
  *Stato*: default, ✔ confermata o ⚠ azione del maintainer.
- Le parti superate sono **marcate, non cancellate**: D4, D5, D11–D14, D18,
  D19, D21; il glossario (Turno, Ruolo, Area, Binding); il §4; il flusso di
  configurazione; la mappa dei moduli e il kernel del §8; le domande aperte
  del §6.
- In `schema-core.md`:
  - la tabella `users` è segnata come ritirata da D19;
  - `people`, `assigned_by` e `person_roles` descrivono le colonne vere;
  - `substitution_requests` è segnata come sostituita da una colonna;
  - gli indici per `tenant_id` dicono dove si applicano davvero.

Tutte le righe del §8.3 di 01-architettura che toccano questi due documenti
sono risolte e verificate sul codice. Le righe che citano solo il
`CLAUDE.md` originale sono fuori perimetro (2, 13, 14). La 15 (D17) era già
corretta.

Prima del commit due revisori indipendenti hanno controllato il lavoro, uno
sull'accuratezza e uno sulla completezza. Dei 20 rilievi, 18 sono stati
corretti dopo una verifica sul codice e 2 respinti come fuori perimetro.

**Deviazioni dal piano**
1. La regola 4 (API-first) esiste solo nel `CLAUDE.md` originale
   archiviato, che resta com'è. È marcata come superata in
   `dominio-e-decisioni.md`, attraverso D23 e il §4.
2. Sono marcate anche frasi che il §8.3 non elenca, quando una decisione
   D22–D42 le supera:
   - D29 e D32 nella riga Ordini/Cassa;
   - D34 sull'unicità e sul soft delete delle persone;
   - D34, D39 e lo step 8 nel §6.
3. **Restano fuori**, perché non sono righe del §8.3 né parti superate da
   D22–D42, queste divergenze tra documenti e codice:
   - in `schema-core.md`, global scope e Policy native che non esistono
     ancora (step 10 e 9) e `declined` che "evita ri-proposte";
   - nel §8 di `dominio-e-decisioni.md`, note di avanzamento ferme: i
     sotto-reparti che Ordini/Cassa e Forniture "useranno", e già usano;
     Forniture "in sviluppo"; l'ordine di costruzione;
   - nel §7, il catalogo di template.
4. Una lacuna trovata nella roadmap è annotata nello step 1.9: il recupero
   dell'accesso.

Trascrivere D22–D42 in `docs/dominio-e-decisioni.md`, marcando come superate
le parti obsolete:

- regola 4 (API-first);
- glossario "turni nel core";
- `schema-core.md` con `users`;
- D19 sui responsabili.

*Completato quando* il documento non contraddice più il codice nei punti
elencati in 01-architettura §8.3.

---

## 6. Step 0 — Copertura delle parti che verranno toccate

**Ordine.** **0.1 va per primo:** porta PostgreSQL e Vitest in CI e il fuso
D36. Senza, il criterio comune non è verificabile in CI e i test di data su
PostgreSQL dipendono dal fuso della macchina. Gli altri sotto-step dipendono
solo da 0.1 e sono indipendenti tra loro; 0.13 dipende anche da S.3. Ogni
sotto-step è un commit (§4). Ogni step successivo dipende solo dai sotto-step della sua
area (§10), non da tutto lo step 0: la traccia A può partire prima che lo
step 0 sia finito.

**Contenuto.** I test P0 dell'audit, più alcuni P1 promossi perché uno step
della traccia A tocca subito quel codice:

- i test di rendering delle notifiche (0.7);
- i test frontend di `AppSidebar`, `Cassa` e `Comande` (0.12);
- i test sugli allegati (0.10).

**Criterio comune.** I test nuovi sono verdi sul codice **attuale**, su
SQLite e PostgreSQL. I bug noti sono congelati come `test_bug_…` (§4).

**Stima complessiva:** circa 11 giorni.

### 0.1 — La CI esegue davvero ciò che esiste ✔ fatto (3/12/2026, prova di rottura sulla CI di GitHub da fare)

ADR-012 · Decisione: D36 · Stima: 0,5 giorni

**Esito.** Lo step è in due commit, come da piano: la formattazione e poi lo
step.

*Workflow*
- **`tests.yml`:**
  - il job `backend` gira in matrice su SQLite e su PostgreSQL 16;
  - il job `frontend` esegue Vitest;
  - la copertura pcov è calcolata sulla gamba SQLite e finisce nel riepilogo
    della run, senza soglia.
- **`lint.yml`:** esegue `pint --test`, `prettier --check` ed
  `eslint .` senza correggere nulla.

*Fuso (D36)*
- `config/database.php` fissa `UTC` sulla connessione pgsql.
- `TimezoneConventionTest` contiene quattro test, tra cui il test bug.
- **Misurato:** su un PostgreSQL con fuso predefinito `Europe/Rome`, senza il
  `UTC` falliscono solo tre dei test nuovi. Oggi il resto della suite non
  dipende dal fuso della sessione.

*Verifiche*
- Suite completa (306 test) verde su SQLite e su PostgreSQL 16 locale, con
  fuso predefinito `Europe/Rome`.
- Vitest: 33 test verdi.
- Pint, Prettier ed ESLint puliti.
- **Prova di rottura, in locale.** Ho introdotto un test rotto, un `.vue` non
  formattato con una variabile inutilizzata e un PHP non formattato. Ogni
  comando della CI esce con un codice diverso da 0:
  - PHPUnit su entrambi i motori;
  - `pint --test`;
  - `prettier --check`;
  - `eslint .`.
- **Immagine Postgres.** Con `TZ=Europe/Rome`, `postgres:16` parte davvero con
  quel fuso predefinito: è ciò che la CI presuppone.
- La formattazione non ha cambiato gli import (controllati file per file) e la
  build passa.

*Deviazioni dal piano*
1. **Formattazione:** i file da formattare erano 23, non 47.
2. **Trigger della CI.** I workflow girano a ogni push su qualunque branch,
   non solo su `main` e `develop`. Senza PR (§4), la CI non sarebbe mai
   partita sul branch di lavoro.
3. **PostgreSQL in CI con fuso predefinito `Europe/Rome`.** Lo imposto di
   proposito, con un passo che lo controlla: così il `UTC` della connessione
   è provato, non presunto. Anche il database di test locale è impostato su
   `Europe/Rome`.
4. **`TimezoneConventionTest`, test in più.** Controlla il valore grezzo
   salvato (`19:00:00+00` su PostgreSQL) e il fuso della sessione: sono i
   test che falliscono senza `UTC`. Il confronto in SQL è fatto con il
   `now()` di PHP, che viene passato come ora locale. Il test passa con
   qualunque fuso della sessione: documenta la convenzione. Il `now()` del
   database, invece, non segue l'ora locale e non va usato.
5. **Vitest** gira in un job a parte, una volta sola, invece che in ogni gamba
   della matrice.
6. **Script `lint:check`** (`eslint .`), simmetrico a `format:check`. Nel
   lint ogni controllo gira anche se il precedente è fallito, così una run li
   riporta tutti. Gli altri ritocchi:
   - permessi del workflow ridotti a lettura;
   - tolto l'auto-commit commentato;
   - `npm ci` al posto di `npm install`;
   - `CLAUDE.md` riporta i comandi per PostgreSQL e quelli di sola verifica.
7. **La condizione sulla query 6 di S.1 è caduta:** la produzione è vuota
   (S.1).

*Copertura di partenza (SQLite):* righe 90,35%, metodi 73,89%, classi 40,70%.

*Non verificato*
- **La prova di rottura sulla CI di GitHub.** Richiede di pushare un commit
  rotto, e il branch di lavoro è l'unico su cui posso pushare. La prova si fa
  su un branch usa e getta, poi lo si cancella.
- **Neon.** Con Neon attraverso il pooler, il `SET` di sessione potrebbe non
  valere per tutte le transazioni. Se si usa Neon, il suo fuso predefinito va
  controllato con la query 6 di S.1.

**Il piano originale**

- `tests.yml`:
  - matrice SQLite e PostgreSQL 16 (service container);
  - `npm run test` (Vitest: 33 test, già verdi);
  - report di copertura con pcov, solo informativo;
  - togliere la creazione inutile di `database.sqlite`.
- `lint.yml`: `pint --test` e `eslint .` senza `--fix`. Passano già oggi.
- Un commit separato con `npm run format` (47 file), poi
  `prettier --check` bloccante.
- `config/database.php`: `'timezone' => 'UTC'` sulla connessione pgsql (D36),
  a condizione che la query 6 di S.1 abbia dato `UTC`. È un cambio di
  configurazione, ma non cambia nulla in produzione; rende deterministici i
  test su PostgreSQL.
- `TimezoneConventionTest`: su entrambi i motori un turno delle 19:00 si
  rilegge con `format('H:i') === '19:00'`, e il confronto in SQL con `now()`
  è coerente.
- `test_bug_d36_is_past_is_shifted_on_pgsql`: alle 20:00 un turno delle 19:00
  dà `isPast() = false` su PostgreSQL e `true` su SQLite (`@see` step 1.8).

*Completato quando* un commit di prova con un test rotto, uno non formattato
e uno con un errore ESLint fa fallire la CI, su entrambi i motori.

### 0.2 — Isolamento tra tenant ✔ fatto (3/12/2026)

ADR-003 · Dipende da: 0.1 · Stima: 1 giorno

**Esito.** Nessuna fuga trovata: ogni rotta e ogni endpoint rifiuta i dati di
un'altra associazione, e i dati del tenant A restano identici. Per questo non
c'è nessun `test_bug_`. Lo step aggiunge solo test (237, in
`tests/Feature/Tenancy/`), quindi non c'è nessun deploy da fare.

*Fixture (`TwoTenants`)*
- Due associazioni complete, A e B. Ognuna ha:
  - le persone dei tre ruoli, più un candidato in attesa;
  - un evento corrente con tutti i moduli attivi, così un modulo spento non
    risponde 404 al posto del controllo sul tenant;
  - un record di ogni tipo che una rotta può indirizzare: turno, iscrizione,
    ruolo, prodotto, cassa, ordine, riga, fornitore, fornitura e allegato con
    il suo file.
- Ogni campo di testo porta il marcatore del tenant (`mrka`, `mrkb`).
- **Lo snapshot del tenant A** contiene le righe complete di ogni tabella con
  `tenant_id`. Le tabelle si leggono dallo schema, quindi una tabella nuova
  entra da sola. In più contiene:
  - la riga del tenant;
  - i menu delle sue casse (`product_till`);
  - le sottoscrizioni push delle sue persone;
  - i file degli allegati, con il loro md5.

*`CrossTenantMatrixTest` (231 test)*
- **Copertura delle rotte.** Le 48 rotte si leggono dal router, tolte quelle a
  token (join, magic link, reset, verifica email) e quelle dello storage
  locale di Laravel. Una rotta nuova senza una voce nella matrice fa fallire
  il test.
- **Organizzatore di B:** 404 su tutte le 48 rotte.
- **Responsabile di B:** 403 su 24 rotte e 404 sulle altre 24. Le 404 sono le
  rotte di `me/`, cassa e forniture, più le due rotte dei turni per giorno.
  Il 10 può spostare dei 403 a 404, per questo il test accetta entrambi.
- **Volontario di B:** 403 su 36 rotte e 404 su 12.
- **Controllo positivo.** La stessa richiesta, fatta dalla persona di A che la
  usa davvero, passa (non 403, 404 o 405, nessun errore di validazione).
  Quindi il rifiuto per B viene dal controllo sul tenant, non da un URL o da un
  body sbagliati.
- **Id nel body.** I casi sono 18, su 15 endpoint, e per ognuno lo stesso body
  con un id di B passa:
  - 404 per i `person_id` (nomina di un responsabile e assegnazione di un
    turno);
  - errore di validazione sul campo per gli altri:
    - `sub_area_id` dei turni (`areas/` e `me/`);
    - `area_id` e `sub_area_id` di prodotti, forniture e casse;
    - `supplier_id`;
    - il menu della cassa;
    - `till_id` della cassa corrente;
    - `product_id` delle righe d'ordine.
- **`POST /current-event`** con l'evento di A dà 403 e lascia la sessione
  vuota. Con il proprio evento, la stessa richiesta passa.
- In ogni caso di rifiuto, lo snapshot di A è identico prima e dopo.
- Un test controlla lo snapshot stesso: contiene ogni tipo di record e vede una
  modifica.

*`ListingIsolationTest` (4 test)*
- Per ognuno dei tre ruoli di B si aprono tutte le pagine GET autenticate
  senza id, lette dal router: una pagina nuova è coperta da subito.
- Nessuna pagina contiene il marcatore di A né i suoi numeri di telefono, né
  risponde 500.
- Per ogni ruolo c'è un elenco minimo di pagine che devono aprirsi con 200: un
  ruolo che di colpo ne vede meno non testerebbe più nulla.
- **Controllo positivo.** Il marcatore compare dove i dati sono propri.

*`CrossTenantByDesignTest` (2 test)*
- `shifts:send-reminders` raggiunge i volontari di entrambe le associazioni
  in un solo giro e segna `reminded_at` su entrambe le iscrizioni.
- I responsabili di A e di B confermano ognuno il proprio candidato, e la
  conferma va in coda (`queue.default=database`). Poi si azzera lo stato della
  richiesta e si asserisce `auth()->guest()`. Due `queue:work --once`
  consegnano le due email, senza job falliti. Ogni email contiene l'area e
  l'evento della propria associazione e nessun marcatore dell'altra.

*Verifiche*
- Suite completa (552 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **Mutazioni.** Ogni test nuovo è stato provato contro una rottura del codice,
  poi annullata:
  - `authorizeTenant()` che non controlla nulla: falliscono 26 rotte su 48
    per l'organizzatore di B;
  - la regola di validazione del fornitore senza il tenant: falliscono i 2
    casi con `supplier_id`;
  - l'elenco delle persone senza il filtro sul tenant: `/people` mostra
    `mrka` all'organizzatore di B;
  - il promemoria limitato a una sola associazione: manca il promemoria per
    il volontario dell'altra;
  - una notifica che richiede una persona autenticata: il job fallisce nel
    worker.
- **Da sapere per il 10.3.** Uno scope globale "chiuso" su `Area` (filtro sul
  tenant della persona autenticata, `null` da ospite) rompe già la fixture:
  le factory di `SubArea` e `Shift` leggono l'area padre per ricavare il
  `tenant_id`, senza nessuna persona autenticata. La "strategia per factory e
  `TestCase`" del 10.3 deve coprire anche `TwoTenants`.

*Deviazioni dal piano*
1. **Id nel body: 18 casi su 15 endpoint, non 6.** Ho cercato nei controller
   ogni id che arriva dal body. Per i `person_id` il rifiuto è un 404, non un
   errore di validazione: lo fa il controllo esplicito del controller.
2. **Il volontario come terzo ruolo** nella matrice, oltre a organizzatore e
   responsabile.
3. **Controlli positivi.** Ogni rotta e ogni body rifiutati sono provati anche
   nel caso che deve passare. Senza questi controlli un 404 dovuto a un URL
   sbagliato sembrerebbe un rifiuto corretto.
4. **Snapshot a righe complete** invece dei conteggi e di alcuni campi
   chiave, con un test che lo controlla.
5. **Rotte e pagine lette dal router**, con un test che fallisce se una rotta
   con id non è nella matrice.
6. **Si cerca il marcatore in tutta la risposta**, non solo nelle props. Le
   props di Inertia sono nell'HTML della pagina, quindi il controllo è più
   largo, non diverso.

**Il piano originale**

- `tests/Feature/Tenancy/CrossTenantMatrixTest.php`, con data provider sulle
  48 rotte con un id e sui 6 endpoint con l'id nel body:
  - organizzatore del tenant B → `assertNotFound` sulle 48 rotte;
  - responsabile del tenant B → status in [403, 404] (lo scope del 10 può
    spostare un 403 a 404);
  - id nel body → `assertSessionHasErrors(<campo atteso>)`;
  - `POST /current-event` → 403;
  - in tutti i casi lo snapshot del tenant A (conteggi di tutte le tabelle e
    campi chiave come stato delle iscrizioni, `paid`, nomi, numero di magic
    link) è identico prima e dopo.
- `ListingIsolationTest`: nessuna pagina di elenco mostra dati di un altro
  tenant. Il tenant A ha un marcatore in ogni campo; si cerca il marcatore
  nelle props delle pagine del tenant B, per ognuno dei tre ruoli.
- `CrossTenantByDesignTest`:
  - il promemoria raggiunge tutti i tenant in un solo giro;
  - una notifica in coda viene consegnata da `queue:work --once`
    (`queue.default=database`) dopo aver azzerato lo stato della richiesta
    (`app('auth')->forgetGuards()`, `app()->forgetScopedInstances()`,
    `Facade::clearResolvedInstances()`). Subito prima si asserisce
    `auth()->guest()`.

### 0.3 — Matrice di accesso ✔ fatto (3/12/2026)

ADR-005 · Dipende da: 0.1 · Decisione: D27 · Stima: 1,5 giorni

**Esito.** Lo step aggiunge solo test (364, in
`tests/Feature/Authorization/`), quindi non c'è nessun deploy da fare. I bug
congelati sono quelli attesi: l'ex responsabile agisce ancora sulla sua
edizione passata, qualunque staff segna pagato o non pagato qualunque ordine,
qualunque staff modifica e cancella i fornitori. Non ne ho trovati altri.

*Fixture (`AccessFixture`)*
- **Edizioni:** una passata, conclusa da 60 giorni (oltre i 30 di D27), e una
  corrente, tra una settimana. Tutti i moduli sono attivi in entrambe.
- **Aree:** Cucina e Bar nella corrente, Cucina in quella passata. Ognuna ha
  lo stesso insieme di record:
  - un turno con un'iscrizione confermata e una in attesa;
  - una fornitura con il suo allegato;
  - una cassa che vende un prodotto;
  - un ordine con una riga da preparare.
- **Attori:**
  - organizzatrice;
  - responsabile della Cucina;
  - responsabile del Bar;
  - ex responsabile (ruolo solo sulla Cucina passata);
  - volontario;
  - organizzatore di un'altra associazione.
- **Assi:**
  - area propria o altrui: il responsabile della Cucina e quello del Bar
    sugli stessi record;
  - edizione corrente o passata: i record della Cucina corrente e di quella
    passata.

*Formato (`ChecksAccess`)*
- Ogni rotta ha una cella per attore:
  - un esito solo per le pagine senza record, che mostrano l'evento corrente;
  - una coppia [Cucina corrente, Cucina passata] per le altre.
- **Esiti possibili:**
  - 200, 403, 404;
  - 302 per una scrittura che passa, senza errori di validazione;
  - `invalid:<campo>` per un rifiuto della validazione.
- **Celle `bug(attuale, target, step)`:** quando lo status atteso è diverso,
  la cella contiene lo status attuale, quello atteso e lo step che lo
  cambierà. Il test asserisce lo status attuale.
- Un test controlla che una cella abbia un target diverso esattamente quando
  nomina uno step, e che lo step sia 1.1 o 9.4.

*`ModuleAccessMatrixTest` (222 test)*
- 20 rotte di Forniture, Cassa, casse e Comande, in 204 celle. 26 celle hanno
  un target: 10 per l'1.1 (ordini e fornitori) e 16 per il 9.4 (ex
  responsabile).
- **Ambito della cucina:**
  - il responsabile vede solo le righe della propria area nell'edizione
    corrente;
  - la cucina di un'altra area gli risponde 404;
  - l'organizzatrice vede le aree dell'edizione corrente, non quelle passate.
- 13 test bug.

*`AccessMatrixTest` (142 test)*
- 13 rotte del core in 126 celle, di cui 9 con target 9.4:
  - Gestione turni;
  - le tre pagine `manage/`;
  - le azioni di gestione su `/me`;
  - replica e cancellazione del giorno.
- **Le 36 rotte dietro `organizer`**, lette dal router, rispondono 403 agli
  altri quattro ruoli e passano per l'organizzatrice.
- **Ex responsabile, invariato per 9.4:** `auth.role` resta `manager`, il
  login porta a `/manage/overview` e la Panoramica mostra la sua edizione
  passata.
- **Ruoli in due edizioni:** Panoramica, Calendario, Gestione turni e
  Volontari mostrano solo l'edizione selezionata.
- **Contenuto del roster:**
  - ci sono chi si è iscritto nelle aree del responsabile e chi le gestisce
    con lui, compreso lui stesso;
  - non ci sono gli organizzatori, nemmeno se iscritti, né le persone di
    altre aree.
- 8 test bug.

*Test bug (21)*
- **Tabella di 9.4, un test per rotta:**
  - Gestione turni con le props `people` e `inviteUrl`;
  - `/cassa` e `/comande`;
  - creazione e modifica di ordini, casse, forniture e fornitori;
  - persone, turni, assegnazioni e moderazione su `/me`.
  - Ogni test asserisce anche l'effetto sul database.
- **Due righe della tabella le inverte già l'1.1, non il 9.4** (lo dice il
  loro docblock):
  - `…_past_role_edits_suppliers`;
  - `…_past_role_toggles_paid_on_current_orders`.
- `test_bug_adr005_any_staff_can_toggle_paid_on_any_order`: il responsabile
  del Bar segna non pagato un ordine della Cucina e uno dell'edizione
  passata.
- `test_bug_adr005_any_staff_can_edit_and_delete_suppliers`.

*Comportamenti da sapere, congelati come sono*
- **Pagine del responsabile:** l'organizzatrice le apre, perché "gestisce"
  tutte le aree. Un organizzatore di un'associazione senza aree riceve 403.
- **Volontario:** sulle azioni di gestione di `/me` riceve 404, non 403.
- **Cassa aperta a qualunque staff:** il responsabile del Bar vende anche i
  prodotti della Cucina, come dice il commento delle rotte.
- **L'organizzatrice scrive sulle edizioni passate:** D27 limita solo i ruoli
  passati.
- **Da decidere:** chi il responsabile ha rifiutato resta nel suo roster,
  senza area. L'ho congelato con un test che lo dice, senza chiamarlo bug.

*Verifiche*
- Suite completa (916 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **Mutazioni**, ognuna provata e poi annullata:
  - pagato modificabile solo dal responsabile dell'area della cassa: 6
    fallimenti;
  - controllo dell'area tolto dalle forniture: 9;
  - guardia delle pagine del responsabile tolta: 6;
  - rotte `organizer` aperte ai responsabili: fallisce il test sul router;
  - Comande con le aree di ogni edizione: fallisce il test dell'ambito;
  - organizzatori nel roster: fallisce il test del roster. All'inizio questa
    mutazione passava: la fixture non iscriveva l'organizzatrice. Ora il test
    la iscrive.
- **Una correzione ingenua di D27.** Ho fatto contare al middleware `staff`
  solo i ruoli di edizioni concluse da meno di 30 giorni. Falliscono i test
  bug e le celle dell'ex responsabile, ma anche celle che D27 vuole
  mantenere:
  - Forniture in sola lettura (200);
  - il download degli allegati passati;
  - Gestione turni.
  Il 9.4 non può risolversi chiudendo il middleware: serve la tabella.

*Deviazioni dal piano*
1. **Assi ricavati dagli attori.** "Area altrui" è il responsabile del Bar sui
   record della Cucina, non un insieme di record per attore. Il Bar serve ai
   test della cucina e del roster.
2. **Due esiti in più:** `invalid:<campo>` per i rifiuti della validazione, e
   302 solo senza errori in sessione. Altrimenti un body sbagliato sembrerebbe
   un'azione riuscita.
3. **Le rotte `organizer` dal router** invece che elencate, con la richiesta
   dell'organizzatrice isolata in un savepoint: può cancellare i record che
   servono alla rotta successiva.
4. **Celle con target oltre la tabella di 9.4.** D27 vuole Forniture e Cassa
   senza scrittura. Anche le cancellazioni, gli allegati, il menu, la cassa
   corrente e le righe delle comande dell'ex responsabile hanno target 403
   (9.4), ma senza un test bug: la tabella elenca solo POST e PUT.
5. **Ex responsabile, invariati:** `auth.role` e il redirect dopo il login
   (righe "invariato" del 9.4). `auth.role` per ogni attore resta nello 0.6.
6. **Non qui:** i casi "mezzanotte più 30 giorni" e "due edizioni aperte
   insieme" restano nel "Prima del cambio" dello step 9, come da piano. Il
   terzo caso di quella lista, "record di un evento non corrente", è già nella
   matrice (la coppia corrente/passata).

**Il piano originale**

- `tests/Feature/Authorization/AccessMatrixTest.php` e
  `ModuleAccessMatrixTest.php`.
  - Attori: organizzatore, responsabile della Cucina, responsabile del Bar,
    ex responsabile (ruolo solo in un'edizione passata), volontario,
    organizzatore di un altro tenant.
  - Assi: area propria o altrui, edizione corrente o passata.
  - Ogni riga ha lo **status attuale** e una colonna `target` con lo status
    atteso e lo step che lo cambierà (tabella di 9.4 per l'ex responsabile).
- Bug congelati, con un test per riga, così ogni riga si inverte da sola:
  - `test_bug_adr005_past_role_…` (una riga per ogni rotta della tabella di
    9.4);
  - `test_bug_adr005_any_staff_can_toggle_paid_on_any_order`;
  - fornitori modificabili da qualunque staff.
- Ambito della cucina per un responsabile; pagine responsabile con ruoli in
  due edizioni; contenuto del roster.

### 0.4 — Identità e accesso ✔ fatto (3/12/2026)

ADR-004 · Dipende da: 0.1 · Stima: 1 giorno

**Esito.** Lo step aggiunge solo test (37), quindi non c'è nessun deploy da
fare:
- `ContactUniquenessTest` e `PhoneFormatTest`, in `tests/Feature/Identity/`;
- quattro test in più in `RecoveryTest`.

I bug congelati sono 5. Uno dei tre bug di `RecoveryTest` del piano non esiste
più: "password dimenticata" normalizza già l'email da S.2b. Ne ho trovato uno
nuovo, su settings/profile.

*`ContactUniquenessTest` (24 test)*
- **Ingressi che salvano un contatto:** sono 9, non 8:
  - `store` e `update` dell'organizzatore;
  - join;
  - `ManagerPeople`;
  - `AreaManager`;
  - `assign`;
  - `/me/contact`;
  - invito account;
  - settings/profile.
- **Stesso tenant:** il duplicato è rifiutato su ogni campo che l'ingresso
  salva (12 righe), e la persona non viene creata né modificata.
- **Altro tenant:** lo stesso contatto è accettato nei 7 ingressi che non
  danno una password (10 righe). Le righe con password restano in
  `CrossTenantTakeoverTest` e `CrossTenantAccountTest`, come da piano.
- `test_bug_adr004_readding_a_deleted_phone_is_a_500`: l'organizzatore
  cancella una persona e ne reinserisce il telefono. La richiesta che dà 500
  è l'ultima azione del test (§4). Il test usa `store`, ma lo stesso 500
  arriva da ogni ingresso con `withoutTrashed()`.
- **Nuovo:** `test_bug_adr004_settings_profile_counts_deleted_people`.
  settings/profile non ha `withoutTrashed()`, quindi l'email di una persona
  cancellata resta occupata, con il messaggio inglese di default. Oggi non è
  un 500, ma dopo gli indici parziali dell'1.4 sarebbe l'unico ingresso a
  rifiutarla ancora: lo inverte l'1.4.

*`PhoneFormatTest` (9 test)*
- `test_bug_adr004_same_number_in_two_formats_is_accepted_twice`:
  `333 1234567` e `+393331234567` diventano due persone (step 16).
- `test_recovery_matches_common_italian_formats`, su 5 coppie di formati
  salvato e digitato:
  - spazi;
  - prefisso `+39` e `0039`;
  - gruppi da tre cifre;
  - trattini e punti.
- `test_short_contacts_match_nobody`: meno di 9 cifre non riconoscono nessuno,
  anche se coincidono con la coda di un numero.

*`RecoveryTest` (4 test in più)*
- `test_bug_adr004_recovery_rotates_remember_token`.
- `test_bug_adr004_recovery_is_case_sensitive`.
- `test_forgot_password_ignores_case_and_spaces`, al posto del bug previsto.
- `test_organizer_regeneration_still_kills_sessions`.

*Verifiche*
- Suite completa (953 test) verde su SQLite e su PostgreSQL 16 locale,
  compreso il test del 500. Pint pulito.
- **Mutazioni**, ognuna provata e poi annullata:
  - unicità del telefono tolta dal join: fallisce la riga "join";
  - unicità di `ManagerPeople` estesa a tutti i tenant: fallisce la sua riga
    "altro tenant";
  - la cancellazione dell'organizzatore svuota i contatti: fallisce il test
    del 500;
  - il recupero mette l'email in minuscolo: fallisce il test bug;
  - il recupero accetta 7 cifre: falliscono i contatti corti;
  - "password dimenticata" senza normalizzazione: fallisce il test positivo.
- **Correzione ingenua dell'1.5.** Ho tolto la rotazione di
  `remember_token` da `createMagicLink()`. Fallisce il test bug, ma anche
  `test_organizer_regeneration_still_kills_sessions`: il link del recupero va
  creato senza rotazione, senza toglierla all'organizzatore.

*Deviazioni dal piano*
1. **Il terzo bug di `RecoveryTest` è già corretto.** Con la versione di S.2b
   presa da `main`, "password dimenticata" fa trim e minuscole prima di
   cercare l'account. `NewPasswordController` non cerca più per email: il
   token è legato alla persona. Al posto del bug c'è un test positivo, e l'1.5
   è aggiornato.
2. **9 ingressi, non 8.** Il conteggio del piano lasciava fuori uno tra invito
   e settings/profile. Il duplicato nello stesso tenant è provato su tutti e 9.
3. **Un test bug in più**, su settings/profile, da invertire nell'1.4.

**Il piano originale**

- `ContactUniquenessTest`, sugli 8 ingressi che salvano telefono o email:
  - un duplicato nello stesso tenant viene rifiutato;
  - lo stesso contatto in un altro tenant viene accettato negli ingressi che
    non danno una password: `store`, join, `ManagerPeople`, `AreaManager`,
    `assign`, `/me/contact` e `update` di chi non ha password;
  - per l'invito account, per settings/profile e per l'`update` o
    `/me/contact` di chi ha una password, un'email che altrove appartiene a
    un account viene rifiutata, una usata solo da volontari senza password
    viene accettata: queste righe sono già in `CrossTenantTakeoverTest` e
    `CrossTenantAccountTest` (S.2b, fatto);
  - `test_bug_adr004_readding_a_deleted_phone_is_a_500` (§4: ultima azione del
    test).
- `PhoneFormatTest`:
  - `test_bug_adr004_same_number_in_two_formats_is_accepted_twice`;
  - `test_recovery_matches_common_italian_formats` e
    `test_short_contacts_match_nobody`, che servono a 10.3 e 16.
- `RecoveryTest`:
  - `test_bug_adr004_recovery_rotates_remember_token`;
  - `test_bug_adr004_recovery_is_case_sensitive`;
  - `test_bug_adr004_forgot_password_is_case_sensitive`;
  - `test_organizer_regeneration_still_kills_sessions`, che deve restare
    verde dopo l'1.5.

### 0.5 — Turni e iscrizioni ✔ fatto (3/12/2026)

ADR-002 · Dipende da: 0.1 · Stima: 1,5 giorni

**Esito.** Lo step aggiunge solo test (85, da 953 a 1038), quindi non c'è
nessun deploy da fare:
- i duplicati `/me` dei 20 test originali, negli stessi file;
- un trait `tests/Feature/Manage/RunsTheArea.php`, con il provider
  `runners()` (organizzatore e responsabile d'area) e l'helper `runner()`;
- cinque file nuovi in `tests/Feature/Shifts/`.

I bug congelati sono 5, come da piano: 2 in `ShiftDeletionTest` (provati con
entrambi gli attori) e 3 in `DomainErrorsTest`.

*Checklist dei 20 originali.* Ogni duplicato è verde con entrambi gli attori
e ha il docblock `@see <Test>::<originale>`.

| # | Originale | Duplicato su `/me` |
|---|---|---|
| 1 | `ManageSignupsTest::test_an_organizer_can_confirm_an_availability` | `test_whoever_runs_the_area_can_confirm_an_availability_on_me` |
| 2 | `ManageSignupsTest::test_an_organizer_can_decline_an_availability` | `test_whoever_runs_the_area_can_decline_an_availability_on_me` |
| 3 | `ManageSignupsTest::test_unassigning_clears_the_assignment_metadata` | `test_unassigning_on_me_clears_the_assignment_metadata` |
| 4 | `ManageSignupsTest::test_an_organizer_can_remove_a_signup` | `test_whoever_runs_the_area_can_remove_a_signup_on_me` |
| 5 | `ManageSignupsTest::test_cross_tenant_signups_are_invisible` | `test_cross_tenant_signups_are_invisible_on_me` |
| 6 | `OrganizationSettingsTest::test_freeing_a_seat_notifies_the_areas_volunteers` | `test_freeing_a_seat_on_me_notifies_the_areas_volunteers` |
| 7 | `OrganizationSettingsTest::test_the_seat_freed_broadcast_can_be_turned_off` | `test_the_seat_freed_broadcast_can_be_turned_off_on_me` |
| 8 | `SubAreaTest::test_a_shift_can_belong_to_a_sub_area_of_its_area` | `test_a_shift_created_on_me_can_belong_to_a_sub_area_of_its_area` |
| 9 | `SubAreaTest::test_a_shift_rejects_a_sub_area_of_another_area` | `test_a_shift_created_on_me_rejects_a_sub_area_of_another_area` |
| 10 | `ManageEventsTest::test_an_organizer_can_add_areas_and_shifts` | `test_whoever_runs_the_area_can_add_shifts_on_me` (solo la parte dei turni) |
| 11 | `ManageEventsTest::test_an_organizer_can_update_a_shift` | `test_whoever_runs_the_area_can_update_a_shift_on_me` |
| 12 | `ManageEventsTest::test_a_shift_past_midnight_rolls_to_the_next_day` | `test_a_shift_created_on_me_past_midnight_rolls_to_the_next_day` |
| 13 | `ManageEventsTest::test_cross_tenant_event_access_is_a_404` | `test_cross_tenant_shift_creation_on_me_is_a_404` (solo la creazione del turno) |
| 14 | `NewShiftsNotificationTest::test_opening_shifts_notifies_the_areas_volunteers` | righe `/me` del provider `entries()` |
| 15 | `NewShiftsNotificationTest::test_a_newcomer_with_no_signups_is_also_notified` | righe `/me` del provider `entries()` |
| 16 | `NewShiftsNotificationTest::test_a_volunteer_of_another_area_only_is_not_notified` | righe `/me` del provider `entries()` |
| 17 | `NewShiftsNotificationTest::test_organizers_and_the_actor_are_not_notified` | righe `/me` del provider `entries()` |
| 18 | `NewShiftsNotificationTest::test_the_throttle_collapses_a_batch_into_one_nudge` | righe `/me` del provider `entries()` |
| 19 | `NewShiftsNotificationTest::test_past_shifts_do_not_notify` | righe `/me` del provider `entries()` |
| 20 | `NewShiftsNotificationTest::test_the_new_shifts_broadcast_can_be_turned_off` | righe `/me` del provider `entries()` |

In `NewShiftsNotificationTest` l'originale è la riga `organizer route` del
provider: nel 9.3 si toglie quella riga, non i metodi.

*Test nuovi in `tests/Feature/Shifts/`*
- `ModerationStateTest` (20 test). La macchina a stati di
  `PUT /me/signups/{signup}`: 3 stati di partenza × 3 stati richiesti × 2
  attori. Per ogni caso controlla:
  - lo stato;
  - `assigned_at` e `assigned_by`, che è chi modera;
  - la richiesta di sostituzione azzerata;
  - "Sei confermato" solo se l'iscrizione diventa assegnata e prima non lo
    era;
  - "Si è liberato un posto" ai volontari dell'area solo se un'assegnata
    smette di esserlo.

  In più: il responsabile che conferma la propria disponibilità non riceve
  notifiche, e un posto liberato su un turno ancora coperto non avvisa
  nessuno.
- `AssignTest` (8 test, con entrambi gli attori), come da piano:
  - una notifica sola su due assegnazioni;
  - nessuna notifica a sé stessi;
  - la sostituzione azzerata;
  - persona cancellata → 404 e nessuna iscrizione.
- `ShiftCreationNotificationsTest` (8 test). Il confine dei "nuovi turni" con
  `now()`, con l'orologio fermo alle 10:00 di oggi:
  - un turno di oggi alle 18 avvisa, uno delle 8 no (`/me`);
  - la replica del giorno su un giorno futuro avvisa, su uno passato no.
- `ShiftDeletionTest` (6 test, con entrambi gli attori):
  - `test_bug_adr002_deleting_a_day_notifies_nobody`;
  - `test_bug_adr002_deleting_a_shift_notifies_nobody`, su
    `DELETE /me/shifts/{shift}`;
  - `test_deleting_a_past_day_never_notifies`.
- `DomainErrorsTest` (3 test bug). La richiesta che dà 500 è l'ultima azione
  di ogni test (§4). Ogni test controlla anche che il 500 venga proprio dalla
  `DomainException` attesa, con il suo messaggio, e non da un altro errore:
  - `PUT /events` con una fase `2027-7-11`: il confronto tra stringhe la
    lascia passare, il modello `Phase` rifiuta la sovrapposizione;
  - un turno 02:30–03:00 replicato, come giorno o come edizione, sul 28 marzo
    2027 (ora legale): le 02:30 non esistono, il turno finirebbe prima di
    iniziare.

*Verifiche*
- Suite completa (1038 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **I due motori.** I bug dell'ora legale si riproducono su entrambi,
  nonostante D36: nessun ramo per motore. Le asserzioni differiscono solo in
  `ListingIsolationTest` e `TimezoneConventionTest`, che hanno già rami per
  motore e che lo step non tocca.
- **Nessun evento nuovo dopo il 500 della replica.** Con una sonda
  temporanea, poi tolta, ho verificato che oggi la transazione lascia solo
  l'edizione di partenza, su entrambi i motori. L'asserzione arriva con l'1.2:
  il §4 vieta asserzioni sul db dopo il 500.
- **Mutazioni**, ognuna provata e poi annullata:
  - "Sei confermato" anche a chi era già assegnato: fallisce
    `ModerationStateTest` (assegnata → assegnata);
  - niente "posto liberato" nella moderazione: fallisce `ModerationStateTest`;
  - niente "posto liberato" nella rimozione: fallisce il duplicato 6;
  - `assign` notifica anche sé stessi: fallisce `AssignTest`;
  - `assign` notifica a ogni chiamata: falliscono due test di `AssignTest`;
  - lo `store` su `/me` ignora `now()`: falliscono
    `ShiftCreationNotificationsTest` e la riga `/me` di
    `test_past_shifts_do_not_notify`;
  - throttle spento: falliscono le tre righe del test del throttle;
  - la replica avvisa anche sul passato: fallisce
    `ShiftCreationNotificationsTest`;
  - lo `store` su `/me` perde `sub_area_id`: fallisce il duplicato 8;
  - la regola di `sub_area_id` ignora l'area: falliscono l'originale 9 e il
    suo duplicato.
- **Correzione dell'1.7 simulata.** Ho fatto avvisare gli assegnati dei soli
  turni futuri, in `destroyDay` e nel `destroy` su `/me`. Falliscono i due
  test bug, e `test_deleting_a_past_day_never_notifies` resta verde.

*Per il 9.3*
- Oltre ai 20 originali, usano le rotte da togliere 6 righe di
  `CrossTenantMatrixTest`: 4 nella matrice e 2 sui riferimenti `sub_area_id`.
  Hanno tutte la riga gemella `/me` nella stessa matrice.
- `shifts.destroy` non ha test funzionali propri oltre alla matrice. Il suo
  gemello su `/me` è coperto da `ShiftDeletionTest`.

*Deviazioni dal piano*
1. **I duplicati stanno negli stessi file**, subito dopo l'originale. Il
   piano non diceva dove. Provider e attori sono nel trait `RunsTheArea`.
2. **Due duplicati sono parziali**, ed è scritto nei loro docblock. Di
   `add_areas_and_shifts` e `cross_tenant_event_access_is_a_404` si porta su
   `/me` solo la parte dei turni: le rotte degli eventi e delle aree restano
   all'organizzatore.
3. **In `NewShiftsNotificationTest` il provider ha 3 righe, non 2:** la rotta
   organizzatore con l'organizzatore, e `/me` con i due attori. Il test
   "organizzatori e attore" controlla anche che chi crea il turno non venga
   avvisato.
4. **`ShiftCreationNotificationsTest`:** il piano non lo dettagliava. L'ho
   letto come il confine con `now()`, sulle due rotte che restano: creazione
   su `/me` e replica del giorno.
5. **Igiene con `travelTo('2026-06-15 10:00')`**, non con date relative: le
   date di luglio 2026 sono tante, e così restano leggibili. Sono servite
   anche 4 `ends_at` esplicite: `ShiftFactory` calcola `ends_at` da `now()`,
   non da `starts_at`. Oggi funzionava solo perché a dicembre quella data cade
   dopo luglio.
6. **Due test di `ModerationStateTest` in più del piano:** il responsabile
   che conferma sé stesso, e il posto liberato su un turno ancora coperto.

**Il piano originale**

- **Portare i 20 test che usano le rotte organizzatore** che verranno rimosse
  (ManageSignupsTest, OrganizationSettingsTest, SubAreaTest,
  NewShiftsNotificationTest, ManageEventsTest), **duplicandoli** sulle rotte
  `/me/...` con due attori (organizzatore e responsabile).
  - Gli originali restano finché le rotte esistono.
  - Ogni duplicato ha un docblock `@see <Test originale>::<metodo>`.
  - In `NewShiftsNotificationTest` la duplicazione si fa con un data provider
    sui due ingressi.
- `ModerationStateTest`: macchina a stati della moderazione
  (stato iniziale × stato richiesto × attore → effetti e notifiche).
- `AssignTest`: notifica una sola volta, niente notifica a sé stessi, azzera
  la sostituzione, persona cancellata → 404.
- `ShiftCreationNotificationsTest`, con date relative a `now()`.
- `ShiftDeletionTest`:
  - `test_bug_adr002_deleting_a_day_notifies_nobody`;
  - `test_bug_adr002_deleting_a_shift_notifies_nobody`, su
    `DELETE /me/shifts/{shift}`, il percorso usato dall'interfaccia;
  - `test_deleting_a_past_day_never_notifies`, verde oggi e dopo l'1.7.
- `DomainErrorsTest`:
  - `test_bug_adr002_domain_exception_is_a_500`: `PUT /events` con date non
    zero-padded;
  - `test_bug_adr002_replicating_a_day_onto_the_dst_day_is_a_500`;
  - `test_bug_adr002_replicating_an_edition_onto_the_dst_day_is_a_500`
    (ultima azione del test; nessun evento nuovo).
- **Igiene:** sostituire le date fisse (2026-07-04, 2026-07-11) in
  `ManagerPowersTest`, `ManagerPagesTest` e `ManageEventsTest` con date
  relative o `travelTo`.

*Completato quando* il commit contiene la checklist dei 20 metodi originali,
ognuno con il suo duplicato verde.

### 0.6 — Contratto con il frontend, moduli, architettura ✔ fatto (3/12/2026)

ADR-005, ADR-006 · Dipende da: 0.1 · Stima: 0,5 giorni

**Esito.** Lo step aggiunge solo test (36, da 1038 a 1074), quindi non c'è
nessun deploy da fare. I bug congelati sono 3, come da piano:
- uno in `SharedPropsTest`, provato su 4 pagine;
- uno in `ShiftReminderTest`;
- uno in `NewShiftsNotificationTest`, sui tre ingressi.

*`SharedPropsTest` (15 test)*
- **`auth.role` per attore:**
  - volontario, responsabile e organizzatore;
  - l'organizzatore che è anche responsabile resta `organizer`;
  - l'ex responsabile, che ha un ruolo solo nell'edizione passata, resta
    `manager` (D27);
  - l'ospite ha `auth.user` e `auth.role` nulli.
- **Forma di `auth.user`:** le 12 chiavi esatte di oggi, cioè il modello
  `Person` meno `$hidden`. Senza `password` né `remember_token`.
- **`test_bug_adr010_auth_user_leaks_tenant_invite_token`**, su 4 pagine:
  volontario su `/me`, responsabile su `/me`, `/forniture` e
  `/manage/shifts`. Quelle pagine leggono `$person->tenant`. La relazione
  resta caricata sulla persona autenticata, e `auth.user` la serializza con
  `invite_token` e `settings`.
- Ogni richiesta autentica una copia fresca della persona, come fa il guard
  di sessione. Riusare l'istanza della factory porterebbe le relazioni
  caricate da una richiesta precedente e perderebbe le colonne che la factory
  non imposta: la prima sonda ci era cascata.

*`CurrentEventResolutionTest` (10 test, orologio fermo)*
- **`options`:**
  - l'organizzatore vede tutte le edizioni del tenant, dalla più vecchia, con
    quelle senza fasi in coda;
  - il responsabile vede solo quelle in cui ha un ruolo, una volta sola anche
    con due aree;
  - il volontario non ha opzioni, e `resolve` dà `null`.
- **`resolve`:**
  - vince la scelta in sessione, finché è tra le opzioni;
  - una scelta fuori dalle opzioni (edizione senza ruolo, altro tenant, id
    inesistente) ricade sull'edizione più vicina;
  - vince la prima edizione non ancora finita, e una che finisce oggi conta
    come non finita;
  - se sono tutte finite, vince l'ultima;
  - un'edizione senza fasi non finisce mai;
  - l'ex responsabile ricade ancora sulla sua edizione passata (lo limiterà
    il 9.4).

*`tests/Feature/Architecture/` (7 test)*
- **`Modules`:** la mappa delle classi di ogni modulo verticale (Forniture,
  Ordini) e delle pagine del modulo di base (Turni: solo
  `ShiftManagementController`, per D24). Non c'è ancora un namespace di
  modulo, quindi la mappa è l'unico posto che lo dice. Tiene il posto del
  registro rinviato da D42.
- **`ModuleRoutesTest`**, sulla tabella reale delle rotte:
  - ogni modulo dell'enum è nella mappa;
  - ogni rotta di un controller di modulo ha esattamente il suo
    `module:<chiave>`, e ogni modulo ha almeno una rotta;
  - ogni `module:<chiave>` sta su un controller di quel modulo.
- **`CoreModuleBoundaryTest`** scandisce `app/` con il tokenizer di PHP
  (commenti e stringhe esclusi). Confronta i nomi delle classi di modulo
  trovati nei file del core con l'elenco esplicito delle violazioni note,
  che oggi è una sola: `Tenant.php → Supplier` (`Tenant::suppliers()`,
  ADR-006). Il test fallisce anche quando una violazione nota sparisce:
  l'elenco può solo accorciarsi. Un secondo test verifica che la mappa punti
  a file reali.
- **`FrontendRouteNamesTest`**: ogni `route('…')` in `resources/js` (test e
  tipi esclusi) esiste. `@routes` è senza filtri, quindi esistere in Laravel
  equivale ad arrivare al browser. Oggi le chiamate sono più di 50. Anche una
  chiamata con un nome non letterale fa fallire il test. La scansione è
  sull'intero file, perché Prettier può andare a capo dopo `route(`.

*Test bug dei moduli (4 casi)*
- `ShiftReminderTest::test_bug_adr006_reminders_ignore_the_shifts_module`.
- `NewShiftsNotificationTest::test_bug_adr006_new_shifts_ignore_the_shifts_module`,
  sui tre ingressi del provider.

*Verifiche*
- Suite completa (1074 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito. Tra i due motori le asserzioni differiscono solo in
  `TimezoneConventionTest`, che ha già un ramo per motore.
- **Mutazioni**, ognuna provata e poi annullata:
  - `role()` controlla il responsabile prima dell'organizzatore: fallisce
    "organizzatore e responsabile";
  - `phone` in `$hidden`: falliscono i test sulla forma;
  - "finisce oggi" contato come finito, sessione ignorata, edizioni senza
    fasi in testa, ultima passata sostituita dalla prima: fallisce ognuna la
    sua regola;
  - il gruppo delle Forniture senza `module:supplies`: fallisce la prima
    direzione di `ModuleRoutesTest`;
  - `module:orders` sul gruppo `manage`: fallisce la seconda;
  - `Event::orders()` con `Order::class`: fallisce il confine;
  - `Supplier::class` in `Tenant` scritto come stringa: il confine fallisce
    per la voce nota che non serve più;
  - `route('tills.menuu')` e `route(menuRoute)` in `Cassa.vue`: falliscono i
    due test sul frontend.
- **Correzioni simulate.** `tenant` in `$hidden` (al posto dello step 7):
  falliscono i 4 casi del test bug, e i test sulla forma restano verdi. I
  promemoria e il notifier saltano gli eventi con `shifts` spento (al posto
  dell'1.6): falliscono solo i test bug.
- **Mutazione equivalente:** togliere `distinct()` da `options` non cambia
  nulla, perché `whereIn` deduplica già gli id. Il test delle due aree resta
  verde, ed è corretto così.
- **Limite noto del confine:** un nome di classe di modulo scritto in una
  stringa (`hasMany('App\Models\Supplier')`) sfugge alla scansione.

*Per lo step 7*
- La fuga del token tocca 4 pagine, ma la causa è una sola. I campi espliciti
  di `auth.user` la chiudono tutta; la correzione non va fatta pagina per
  pagina. La forma di oggi è nel test sulle 12 chiavi, che lo step 7
  sostituisce.

*Deviazioni dal piano*
1. **Una mappa dei moduli condivisa** (`tests/Feature/Architecture/Modules.php`)
   per `ModuleRoutesTest` e `CoreModuleBoundaryTest`. Il piano non diceva
   come riconoscere una "rotta di modulo" senza un namespace di modulo.
2. **Il confine riguarda solo Forniture e Ordini.** Per D24 i Turni sono un
   modulo di base: il core può dipenderne, e il flag nasconde solo
   `manage/shifts`.
3. **`CurrentEventResolutionTest` sta in `tests/Feature/`**, accanto a
   `CurrentEventTest`, e chiama `CurrentEvent` direttamente: le pagine che lo
   usano sono già coperte da `CurrentEventTest`.
4. **I test bug dei moduli stanno nei file delle funzioni che toccano**
   (`ShiftReminderTest` e `NewShiftsNotificationTest`). Il secondo segue il
   provider dei tre ingressi dello 0.5.
5. **`FrontendRouteNamesTest` fallisce anche sui nomi non letterali**, che
   altrimenti sfuggirebbero al controllo.

**Il piano originale**

- `SharedPropsTest`:
  - `auth.role` per attore. L'ex responsabile resta `manager`, una
    caratterizzazione confermata da D27;
  - forma di `auth.user`;
  - `test_bug_adr010_auth_user_leaks_tenant_invite_token`.
- `CurrentEventResolutionTest`: le regole di `resolve` e `options`.
- `tests/Feature/Architecture/ModuleRoutesTest.php`: ogni rotta di modulo ha
  `module:<chiave>`.
- `FrontendRouteNamesTest`: ogni `route('…')` usato in `resources/js` esiste.
- `CoreModuleBoundaryTest`, con le violazioni attuali in una whitelist
  esplicita (D42).
- `test_bug_adr006_reminders_ignore_the_shifts_module` e lo stesso per i
  "nuovi turni".

### 0.7 — Notifiche ✔ fatto (3/12/2026)

ADR-009 · Dipende da: 0.1 · Stima: 1 giorno

**Esito.** Lo step aggiunge solo test, quindi non c'è nessun deploy da fare:
- 80 test PHP (da 1074 a 1154), in `tests/Feature/Notifications/`;
- 8 test Vitest (da 33 a 41), in `resources/js/sw.test.ts`.

I bug congelati sono 2, come da piano: uno in `RenderingTest`, sulle due
notifiche di gestione, e uno nel test del service worker.

*`ChannelsTest` (65 test)*
- La matrice di `via()`: 8 notifiche × sottoscrizione push × email ×
  preferenze (tutte le trasmissioni spente oppure no), 64 righe. Le regole di
  oggi:
  - push prima, poi mail, ognuno solo se la persona ce l'ha (D10);
  - "nuovi turni" e "posto liberato" rispettano la loro preferenza, le altre
    6 la ignorano;
  - `MagicLinkRecovery` dà sempre `mail`, anche senza email: non manda
    nulla, perché il canale mail non ha un indirizzo.
- Un test confronta la matrice con i file di `app/Notifications`: una
  notifica nuova, come `ShiftCancelled` dell'1.7, la fa fallire finché non
  entra nella matrice.

*`RenderingTest` (11 test)*
- `toMail` e `toWebPush` di ogni notifica, con l'orologio fermo e un turno
  di sabato 10 luglio 2027, 18–22. Le asserzioni esatte riguardano:
  - del push: titolo, corpo e URL;
  - della mail: oggetto, saluto iniziale, righe prima e dopo il pulsante,
    testo e URL del pulsante, saluto finale.
- Il promemoria è provato con e senza note.
- La mail viene anche resa in HTML: il template funziona e contiene il link
  del pulsante.
- Il turno è riletto dal db senza relazioni caricate, come lo vede il job in
  coda. Verde anche su PostgreSQL, quindi D36 non tocca l'orario mostrato.
- `test_bug_adr009_management_notifications_link_to_me`: `AvailabilityReceived`
  e `SubstitutionRequested` portano a `/me`, sia nel push sia nella mail.
  Nel provider del test generale il loro URL è nullo, per non controllarlo
  due volte: all'1.6 va scritto lì `/manage/shifts`.

*`SeatFreedRecipientsTest` (4 test, sul notifier diretto)*
- **Ricevono:** chi ha un'iscrizione nell'area, in qualunque stato
  (assegnato, disponibile, rifiutato). Anche un organizzatore con storia
  nell'area, a differenza dei "nuovi turni": l'ho fissato come
  caratterizzazione, non come bug.
- **Non ricevono:** chi agisce, chi è sul turno in qualunque stato, chi ha
  storia solo in un'altra area, chi non ha iscrizioni, chi è cancellato.
- **Nessuno riceve** se il turno è passato, se è già iniziato o se è ancora
  coperto.

*Test del service worker (8 test Vitest)*
- Carica il vero `public/sw.js` con `?raw`, contro `self` e `clients`
  finti.
- **Push:** titolo, corpo, icona e URL del payload; i ripieghi "Turni" e
  `/me`; un payload non JSON diventa testo.
- **Click:**
  - chiude la notifica e apre il suo link;
  - senza link apre `/me`;
  - se `/me` è aperta, la mette a fuoco;
  - se è aperta solo un'altra pagina, apre il link.
- `test_bug_adr009_notification_click_focuses_me_regardless_of_url`: con
  `/me` aperta, il tocco su una notifica per `/manage/shifts` mette a fuoco
  `/me`.

*Verifiche*
- Suite PHP completa (1154 test) verde su SQLite e su PostgreSQL 16 locale.
  Vitest (41 test), `lint:check`, `format:check` e Pint puliti.
- **Mutazioni**, ognuna provata e poi annullata:
  - "posto liberato" senza preferenza, mail prima del push, recupero solo
    con email: falliscono le righe relative di `ChannelsTest`;
  - formato della data e riga delle note sempre presente: fallisce
    `RenderingTest`;
  - il notifier non esclude chi agisce o chi è sul turno, guarda tutte le
    aree o salta gli organizzatori: fallisce il test dei destinatari, con il
    nome di chi riceve per sbaglio;
  - il notifier guarda la fine del turno invece dell'inizio: fallisce "già
    iniziato";
  - `>=` diventa `>` nella copertura: fallisce "ancora coperto";
  - il service worker senza corpo o con `/` come ripiego: falliscono i test
    relativi.
- **Correzioni dell'1.6 simulate.** Ho fatto puntare i due link di gestione
  a `/manage/shifts`, e il service worker mettere a fuoco la finestra con
  l'URL della notifica. Falliscono solo i test bug.

*Deviazioni dal piano*
1. **Il test del service worker è in `resources/js/sw.test.ts`, non in
   `public/sw.test.ts`.** `public/` è la radice web: il test sarebbe stato
   servito a tutti e copiato nell'immagine. In più Vitest (`include`) ed
   ESLint (`ignores`) non guardano `public/`. Il test carica comunque il
   vero `public/sw.js`.
2. **Nel test JavaScript il nome del bug è il titolo del caso**
   (`it('test_bug_adr009_…')`), per restare cercabile come i test PHP.
3. **`ChannelsTest` controlla anche di coprire tutte le notifiche**, così
   l'1.7 non può dimenticare `ShiftCancelled`.

**Il piano originale**

- `ChannelsTest`: la matrice di `via()`, cioè 8 notifiche × push × email ×
  preferenze.
- `RenderingTest`:
  - `toMail` e `toWebPush` di ogni notifica (oggi 0 righe coperte), con data
    fissa e asserzioni sulle stringhe e sugli URL;
  - `test_bug_adr009_management_notifications_link_to_me`.
- `SeatFreedRecipientsTest`: turno passato, turno ancora coperto, esclusi.
- `public/sw.test.ts`:
  `test_bug_adr009_notification_click_focuses_me_regardless_of_url`.

### 0.8 — Appartenenza tra edizioni e ciclo di vita delle aree ✔ fatto (4/12/2026)

ADR-007 · Dipende da: 0.1 · Stima: 0,5 giorni

**Esito.** Lo step aggiunge solo test (8, da 1154 a 1162), in
`tests/Feature/Membership/`, quindi non c'è nessun deploy da fare. I bug
congelati sono 4, come da piano.

*`CrossEditionMembershipTest` (4 test bug)*
- **Lo scenario dell'ADR-007, sul flusso reale.** Una volontaria ha lavorato
  nella Cucina 2026. L'organizzatore replica l'edizione nel 2027 con
  `POST /events/{event}/replicate`. La replica copia aree, turni e il
  responsabile della Cucina.
- Ogni test ha un controllo nello stesso scenario: chi ha storia nella nuova
  Cucina riceve quello che la veterana perde.
  - `test_bug_adr007_veteran_misses_new_shifts_of_the_next_edition`: un
    turno creato su `/me` avvisa il nuovo arrivato, non la veterana;
  - `test_bug_adr007_veteran_misses_seat_freed_of_the_next_edition`:
    l'organizzatore libera un posto su `/me/signups`, e lo sa il collega
    della nuova Cucina, non la veterana;
  - `test_bug_adr007_new_edition_area_is_not_my_area`: su `/me` il turno
    copiato ha `isMyArea = false` per la veterana, `true` per il collega;
  - `test_bug_adr007_roster_forgets_last_years_volunteers`: il responsabile,
    copiato dalla replica, vede il collega su `/manage/people`, non la
    veterana.
- I primi tre li inverte il 5.3, il quarto il 5.5: lo dicono i loro `@see`.

*`AreaLifecycleTest` (4 test, su entrambi i motori)*
- **Rinomina:** cambiano nome e famiglia. Turni, sotto-reparti, ruoli,
  prodotti, casse, righe d'ordine e forniture restano sulla stessa area, e
  per chi ci lavora resta "la sua area" su `/me`. Un nome vuoto è rifiutato
  con il messaggio italiano.
- **Cancellazione:** la fanno le chiavi esterne, perché `Area` non ha soft
  delete.
  - spariscono turni, iscrizioni, sotto-reparti e ruoli;
  - le persone restano, e il responsabile non lo è più;
  - le altre aree non vengono toccate;
  - prodotti, casse, righe d'ordine e forniture restano, con area e
    sotto-reparto nulli; la cassa continua a vendere il prodotto.

*Verifiche*
- Suite completa (1162 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **Correzioni simulate del 5.3 e del 5.5**, confrontando per nome dell'area
  invece che per id (la toppa A dell'ADR-007). Ognuna fa fallire solo il suo
  test bug:
  - "nuovi turni";
  - "posto liberato";
  - `isMyArea`;
  - roster.
- **Mutazioni**, ognuna provata e poi annullata:
  - la rinomina ignora la famiglia: fallisce la rinomina;
  - i ruoli restano con area nulla (`nullOnDelete` sulla migrazione):
    fallisce la cancellazione;
  - i prodotti cancellati con l'area: falliscono i record dei moduli;
  - le forniture senza `nullOnDelete` sul sotto-reparto: falliscono i due
    test di cancellazione.

*Per l'1.7*
- **Decisione da prendere.** Cancellare un'area cancella anche i suoi turni
  futuri con gli assegnati, e oggi non avvisa nessuno. L'1.7 elenca solo le
  rotte dei turni. Il test lo fissa come caratterizzazione, con un commento:
  se l'avviso deve valere anche qui, l'Action dell'1.7 va chiamata anche da
  `AreaController::destroy`.

*Deviazioni dal piano*
1. **Il secondo bug si chiama
   `test_bug_adr007_veteran_misses_seat_freed_of_the_next_edition`**: il piano
   dava solo un frammento del nome.
2. **I test di cancellazione coprono anche i sotto-reparti**, oltre a turni,
   iscrizioni e ruoli.

**Il piano originale**

- `CrossEditionMembershipTest`:
  - `test_bug_adr007_veteran_misses_new_shifts_of_the_next_edition`;
  - `…_misses_seat_freed…`;
  - `…_new_edition_area_is_not_my_area`;
  - `…_roster_forgets_last_years_volunteers`.
- `AreaLifecycleTest`: rinomina; la cancellazione a cascata di turni,
  iscrizioni e ruoli; i record di modulo restano con area `null`.

### 0.9 — Cancellazione delle persone ✔ fatto (4/12/2026)

ADR-010 · Dipende da: 0.1 · Stima: 0,5 giorni

**Esito.** Lo step aggiunge solo test (6, da 1162 a 1168), quindi non c'è
nessun deploy da fare. I bug congelati sono 2, come da piano, e li inverte
l'1.4: lo dicono i loro `@see`.

*`OrganizerDeletePersonTest` (2 test bug, in `tests/Feature/Identity/`)*
- `test_bug_adr010_organizer_delete_keeps_pii_and_commitments`: dopo
  `DELETE /people/{id}` la riga è in soft delete ma conserva nome, telefono,
  email, password e preferenze. Restano anche l'iscrizione assegnata al turno
  futuro, il ruolo di responsabile e la sottoscrizione push. Controllo: link
  magici e token password spariscono.
- `test_bug_adr010_the_last_organizer_can_delete_themselves_via_people`:
  l'unico organizzatore si cancella da `/people` e il tenant resta senza
  organizzatori attivi.

*`ProfileUpdateTest` (1 test)*
- L'unico organizzatore, anche con la password giusta, riceve l'errore
  italiano su `password`. Resta autenticato, e la riga resta intatta.

*`ErasureTest` (3 test)*
- **Tutti i campi azzerati, con un provider sui due percorsi**,
  `DELETE /me/erase` e `DELETE /settings/profile`.
  - Nel fixture ogni campo personale ha un valore, e il test lo verifica
    prima della cancellazione.
  - Dopo: nome "Utente rimosso"; nulli telefono, email, password,
    `email_verified_at`, `link_requested_at`, `remember_token` e preferenze;
    `is_organizer` falso; soft delete.
  - Spariscono link, token password, sottoscrizioni push, ruoli e iscrizioni
    future; quelle passate restano sulla riga anonima. La persona è
    disconnessa.
- **Guardia sullo schema:** ogni colonna di `people` sta nell'elenco delle
  azzerate o in quello delle conservate (`id`, `tenant_id`, timestamp,
  `deleted_at`). Una nuova colonna fa fallire il test finché non si decide se
  `anonymize()` la azzera.

*Verifiche*
- Suite completa (1168 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **Correzioni simulate dell'1.4**, ognuna fa fallire solo il suo test bug:
  - `PersonController::destroy` chiama `anonymize()`;
  - `PersonController::destroy` rifiuta l'ultimo organizzatore.
- **Mutazioni**, ognuna provata e poi annullata:
  - `anonymize()` non azzera la password, `link_requested_at` o
    `is_organizer`, oppure lascia i token password: fallisce il test dei
    campi, su entrambi i percorsi. Prima di questo step la password e i
    token non li controllava nessun test;
  - le impostazioni senza il blocco dell'ultimo organizzatore: fallisce il
    nuovo test di `ProfileUpdateTest`;
  - le impostazioni senza logout: falliscono il test dei campi e quello
    esistente di cancellazione dell'account;
  - `/people` non revoca i link: fallisce il controllo del primo bug;
  - una colonna `nickname` aggiunta a `people`: fallisce la guardia sullo
    schema.

*Per l'1.4*
- Oggi la persona cancellata dall'organizzatore resta assegnata ai turni
  futuri, e il turno la conta ancora. L'1.4 la toglie e annuncia il posto
  liberato: il primo test bug va invertito su entrambe le cose.
- `orders.created_by` resta sulla riga anonima. Il contributo dei moduli
  all'anonimizzazione (ADR-010, ADR-006) non è in questo step.

*Deviazioni dal piano*
1. **La guardia sullo schema di `people`** non era nel piano. Rende
   verificabile "tutti i campi" anche per le colonne future.

**Il piano originale**

- `OrganizerDeletePersonTest`:
  - `test_bug_adr010_organizer_delete_keeps_pii_and_commitments`;
  - `test_bug_adr010_the_last_organizer_can_delete_themselves_via_people`.
- `ProfileUpdateTest`: l'unico organizzatore non si cancella.
- `ErasureTest`: tutti i campi azzerati, su entrambi i percorsi esistenti.

### 0.10 — Cassa, comande, forniture ✔ fatto (4/12/2026)

ADR-008 · Dipende da: 0.1 · Stima: 0,5 giorni

**Esito.** Lo step aggiunge solo test (5, da 1168 a 1173), quindi non c'è
nessun deploy da fare. I bug congelati sono 2, come da piano: il primo lo
inverte l'1.1, il secondo l'1.3, come dicono i loro `@see`.

*`CassaTest` (2 test)*
- `test_an_order_without_client_uuid_is_still_accepted`: due carrelli
  identici, inviati senza `client_uuid`, diventano due ordini (numeri 1 e 2).
  Dopo il 4.1 deve restare verde: senza UUID non si deduplica per contenuto.
- `test_bug_adr008_single_till_orders_have_no_till`: con una sola cassa,
  `/cassa` lavora su quella cassa (`currentTillId`) e nasconde il selettore.
  La vendita però legge la cassa solo dalla sessione, dove nessuno l'ha messa.
  Le conseguenze:
  - l'ordine ha `till_id` nullo;
  - l'elenco degli ultimi ordini della cassa non lo mostra;
  - il menu della cassa non viene applicato: un prodotto che la cassa non
    vende passa lo stesso.

*`SupplyAttachmentTest` (2 test nuovi)*
- `Storage::fake(SupplyAttachment::DISK)` al posto di `'local'`.
- **Forma del percorso:** `supply-attachments/{tenant}/{fornitura}/` più un
  nome casuale di 40 caratteri con l'estensione. Il nome originale, che può
  contenere dati personali, sta solo sulla riga. Il test verifica anche nome,
  mime e dimensione.
- **File mancante → 404.**

*`EventDeletionTest` (1 test bug)*
- `test_bug_d33_deleting_an_event_wipes_orders_and_orphans_invoices`:
  - `DELETE /events/{id}` porta via ordini, righe, casse, prodotti, forniture
    e righe degli allegati;
  - il PDF della fattura resta su disco senza nessuna riga;
  - l'altro evento conserva i suoi incassi.

*Verifiche*
- Suite completa (1173 test) verde su SQLite e su PostgreSQL 16 locale. Pint
  pulito.
- **Correzioni simulate.** Ognuna fa fallire solo il suo test bug:
  - 1.1: la vendita risolve la cassa come `index`, cioè dalla sessione,
    altrimenti la prima;
  - 1.3: la cancellazione rifiuta un evento con ordini;
  - un rimedio parziale, cancellare le forniture con Eloquent prima
    dell'evento: il test fallisce sul PDF.
- **Mutazioni**, ognuna provata e poi annullata:
  - la vendita deduplica i carrelli: fallisce il test senza UUID, insieme a
    quello esistente sulla numerazione;
  - l'allegato salvato con il nome originale, oppure senza il tenant nel
    percorso: fallisce la forma del percorso;
  - il download senza il controllo di esistenza: fallisce il 404.
- **Allineamento al disco.** Con `DISK` rinominato in `'public'`:
  - i test nuovi restano verdi, perché seguono il codice;
  - i test vecchi falliscono in 3 punti, e l'upload finisce sul disco reale
    (`storage/app/public`). Il file creato dalla prova è stato rimosso.

*Per l'1.3*
- `attachments:orphans` trova le righe senza file, non i file senza riga:
  nessun report vede i PDF lasciati da una cancellazione. Con la FK
  `restrictOnDelete` non se ne creano di nuovi. Quelli eventualmente già su
  disco in produzione richiedono un controllo a parte.

*Deviazioni dal piano*
1. **Anche `OrphanedAttachmentsTest` usa `SupplyAttachment::DISK`**, per la
   stessa ragione di `SupplyAttachmentTest`.
2. **Il test bug della cassa singola copre anche l'elenco degli ordini e il
   menu**, conseguenze della stessa causa. L'1.1 li inverte insieme.
3. **Il test D33 sta in un file nuovo, `EventDeletionTest`**: il piano non
   indicava dove metterlo.

**Il piano originale**

- `CassaTest`:
  - `test_an_order_without_client_uuid_is_still_accepted`, che deve restare
    verde anche dopo il 4.1;
  - `test_bug_adr008_single_till_orders_have_no_till`.
- `SupplyAttachmentTest`: `Storage::fake(SupplyAttachment::DISK)` al posto di
  `'local'` (allinea il test al codice, non cambia il comportamento); forma
  del percorso; file mancante → 404.
- `test_bug_d33_deleting_an_event_wipes_orders_and_orphans_invoices`.

### 0.11 — Infrastruttura per i test di concorrenza ✔ fatto (4/12/2026)

ADR-012 · Dipende da: 0.1 · Stima: 0,5 giorni

**Esito.** L'infrastruttura è pronta per il 4.1, il 4.2 e il 10.x. Lo step
tocca solo test e CI, quindi non c'è nessun deploy da fare. La run principale
resta di 1173 test; il gruppo `pgsql` ne ha 5 e gira a parte.

*Configurazione*
- `phpunit.xml` esclude il gruppo `pgsql`. PHPUnit lo riammette quando si
  passa `--group pgsql`: nel suo codice i gruppi passati da riga di comando
  vengono tolti da quelli esclusi.
- **CI**, nella gamba pgsql e dopo la suite principale:
  - `createdb sagra_race`;
  - `phpunit --group pgsql --fail-on-empty-test-suite` su quel database.
- `CLAUDE.md` riporta il comando locale.

*`tests/ConcurrencyTestCase.php`*
- Usa `DatabaseTruncation`.
- Prima dei trait, quindi prima di toccare il database, controlla:
  - l'attributo `#[Group('pgsql')]` sulla classe, che PHPUnit non eredita;
  - il driver PostgreSQL;
  - le estensioni `pcntl` e `posix`.

  Se uno manca, il test fallisce con il comando giusto nel messaggio. Così
  un test di concorrenza finito nella run principale la fa fallire.
- **`inParallel(n, closure, timeout)`**:
  - nel padre `DB::disconnect()` prima del fork;
  - nei figli `DB::purge()`, poi `mt_srand(getmypid())` e
    `fake()->seed(getmypid())`;
  - i figli si collegano, poi partono insieme, mezzo secondo dopo l'ultimo
    fork;
  - ogni figlio scrive il risultato, o l'eccezione con la traccia, in un file
    temporaneo, poi esce con SIGKILL. Non esegue niente del padre: niente
    buffer di output, funzioni di shutdown o distruttori;
  - il padre raccoglie i risultati per indice. Un figlio che lancia
    un'eccezione, muore senza risultato o supera il timeout (60 secondi di
    default) fa fallire il test, e i figli rimasti vengono terminati.

*`tests/Feature/Concurrency/ForkSanityTest.php` (5 test)*
- **Il test di sanità del piano:** due figli inseriscono righe con valori
  espliciti e il padre ne vede due. In più verifica che:
  - ogni figlio sia già collegato quando parte;
  - nessun figlio usi la connessione ereditata, controllato con una
    `WeakMap` sul PDO del padre;
  - il padre abbia chiuso la connessione prima del fork;
  - processi e sessioni PostgreSQL (`pg_backend_pid()`) siano distinti.
- **Il modello dei test di gara:** il padre crea tenant e organizzatore, due
  figli creano persone con `POST /people`, il padre le vede.
- **L'helper stesso:** un figlio che lancia, uno che muore e uno che resta
  appeso fanno fallire il test, con un messaggio che dice quale figlio.

*Verifiche*
- Run principale (1173 test) verde su SQLite e su PostgreSQL 16 locale,
  senza nessun test del gruppo (`--list-tests`). Gruppo `pgsql` verde in
  locale 10 volte su 10. Pint pulito.
- **Mutazioni**, ognuna provata e poi annullata:
  - senza il blocco `<groups>` la run principale su SQLite fallisce nei 5
    test, con il messaggio della guardia. Gli altri test restano verdi,
    perché la guardia scatta prima di `DatabaseTruncation`;
  - senza l'attributo `#[Group]`: la run principale fallisce, e il passo
    separato non trova test. Senza `--fail-on-empty-test-suite` PHPUnit
    uscirebbe con 0;
  - `RefreshDatabase` al posto di `DatabaseTruncation`: fallisce il test
    HTTP, perché i figli non vedono le righe del padre;
  - senza la disconnessione nel padre, senza il `purge` nei figli, o senza
    entrambi: fallisce il test di sanità;
  - errori dei figli ignorati, oppure nessun timeout: falliscono i test
    dell'helper.
- **Laravel maschera la connessione condivisa.** Senza disconnessione e
  `purge` la prima versione del test di sanità restava verde: quando il
  socket condiviso si rompe, Laravel si riconnette da solo, e le sessioni
  risultano comunque distinte. Per questo il test controlla l'oggetto PDO
  invece delle sessioni.
- **Il `purge` non è ridondante.** Dopo la disconnessione del padre, nel
  figlio `getPdo()` resta nullo fino alla prima query. Senza `purge` il
  figlio si collegherebbe solo dopo la partenza comune.

*Deviazioni dal piano*
1. **`--fail-on-empty-test-suite` nel passo CI**, oltre al comando del
   piano: un gruppo rimasto vuoto non deve risultare verde.
2. **Quattro test in più oltre a quello di sanità:** il modello HTTP e i tre
   fallimenti dell'helper. Il test di sanità controlla anche connessioni e
   sessioni.
3. **Il passo separato, su CI, si vede dal commit di questo step**: il
   criterio di completamento si verifica sul suo run.

*Criterio verificato in CI* (commit `4fa0c0e`, annotato con lo 0.12): nella
gamba pgsql la run principale esegue 1173 test, nessuno del gruppo, e il
passo "Concurrency tests (PostgreSQL)" ne esegue 5, verdi.

**Il piano originale**

- Gruppo `pgsql`, escluso dalla run principale in `phpunit.xml` ed eseguito
  in un passo CI separato, dopo la suite principale:
  `DB_DATABASE=sagra_race vendor/bin/phpunit --group pgsql`.
- `DatabaseTruncation` solo in quell'invocazione. Nella stessa run della
  suite principale non migrerebbe il database, perché `RefreshDatabase` ha già
  segnato lo schema come migrato.
- Prima del fork `DB::disconnect()`; nei figli `DB::purge()`. I figli fanno
  solo richieste HTTP su dati creati dal padre, oppure inseriscono valori
  espliciti. Se un figlio usa le factory, serve `mt_srand(getmypid())` e
  `fake()->seed(getmypid())`.
- Test di sanità: due figli inseriscono righe con valori espliciti e il padre
  ne vede due.

*Completato quando* il passo separato è verde in CI e la run principale non
esegue il gruppo.

### 0.12 — Frontend ✔ fatto (4/12/2026)

ADR-013 · Dipende da: 0.1 · Stima: 1 giorno

**Esito.** Lo step aggiunge solo test Vitest (29, da 41 a 70, in 3 file
nuovi), quindi non c'è nessun deploy da fare. Nessun bug congelato. I test
simulano Inertia (`usePage`, `router`, `useForm`), `route()` e `AppLayout`;
i componenti UI sono quelli veri.

*`AppSidebar.test.ts` (13 test)*
- **Tabella ruolo × moduli:** organizzatore e responsabile, con tutti i
  moduli, nessuno e ciascuno da solo. Per ogni caso controlla le voci dei due
  gruppi (titolo e link, in ordine) e il link del logo:
  - l'organizzatore ha "Aree" e, sotto il separatore, Volontari (`/people`),
    Eventi e Impostazioni;
  - il responsabile ha le viste `/manage/...` e solo Volontari
    (`/manage/people`);
  - le voci di modulo hanno sempre lo stesso ordine, qualunque ordine
    mandi il server;
  - senza `modules` non c'è nessuna voce di modulo.
- **Il ruolo `volunteer`** riceve il menu dell'organizzatore: il codice
  controlla solo `manager`. Un volontario arriva alla sidebar solo
  digitando un indirizzo `/settings/...`, e il server rifiuta comunque
  quelle pagine. Lo fissa un test di caratterizzazione con un commento.

*`Comande.test.ts` (7 test)*
- **Polling:** `router.reload({ only: ['items'] })` a 15 secondi esatti (a
  14,999 non parte), poi ogni 15. Con la scheda nascosta salta, e riprende
  quando torna visibile. Dopo lo smontaggio si ferma.
- **`setStatus`:** Pronto, Consegnato e Rimetti in coda chiamano
  `PUT kitchen.update` con lo stato giusto e
  `{ preserveScroll: true, preserveState: false }`. In più, coda e "pronto"
  sono elencati a parte.

*`Cassa.test.ts` (9 test)*
- **Carrello:** una riga per prodotto, i tocchi si sommano; più e meno; a
  zero la riga sparisce.
- **Totale:** prezzo × quantità, arrotondato al centesimo (3 × 0,10 =
  € 0.30).
- **`checkout`:** `POST orders.store` con
  `{ items: [{ product_id, quantity }], paid: true }` e
  `preserveScroll`. Dopo il successo il carrello si svuota. Dopo un errore
  il carrello resta e il pulsante torna attivo: è il nuovo tentativo a cui il
  4.1 dà un `client_uuid` stabile.
- **Pulsante:** disabilitato con il carrello vuoto e durante l'invio; un
  secondo tocco non invia niente.

*Verifiche*
- `npm run test` (70 test), `lint:check` e `format:check` puliti.
- **Mutazioni**, 16, ognuna provata e poi annullata. Ognuna fa fallire
  almeno un test:
  - sidebar: Forniture sempre visibile, "Aree" al responsabile, Comande
    prima di Cassa, logo sempre su `/dashboard`;
  - comande: polling a 30 secondi, anche a scheda nascosta, senza `only`,
    timer mai fermato, `setStatus` senza `preserveState: false`;
  - cassa: totale senza quantità o senza arrotondamento, `checkout` senza
    `paid`, carrello non svuotato dopo il successo, pulsante bloccato dopo un
    errore, pulsante attivo durante l'invio, righe a zero che restano.
- `vue-tsc --noEmit` non parte per il `tsconfig` (problema già noto, step
  13), quindi i nuovi test non hanno un controllo dei tipi. La CI non lo
  esegue.

*Note*
- In `Comande.vue` la variabile `paused` non diventa mai vera: il polling
  dipende solo dalla visibilità della scheda. Da togliere nello step 13.

*Deviazioni dal piano*
1. **I prototipi dello scratchpad del piano non erano disponibili** in
   questa sessione: i test sono scritti da zero.
2. **Test in più:** il ruolo `volunteer` nella sidebar; nelle comande la
   separazione tra coda e "pronto"; nella cassa il carrello che resta dopo un
   errore.

**Il piano originale**

Esistono già prototipi verificati nello scratchpad.

- `AppSidebar.test.ts`: voci per ruolo × moduli.
- `Comande.test.ts`: polling a 15 secondi solo con la scheda visibile;
  `setStatus`.
- `Cassa.test.ts`: carrello, totale, payload di `checkout`, pulsante
  disabilitato.

### 0.13 — Smoke dell'immagine in CI ✔ fatto (4/12/2026)

ADR-011 · Dipende da: 0.1, S.3 · Stima: 1 giorno

**Esito.** Il job `image-smoke` costruisce l'immagine vera a ogni push e la
prova con tre script. Lo step tocca solo CI e script di prova, quindi non c'è
nessun deploy da fare.

*Job `image-smoke` (in `tests.yml`, accanto a backend e frontend)*
- Controlla che Compose sia almeno 2.24.4. Il confronto è fatto con
  `sort -V`, ed è stato provato anche con una versione più vecchia, che viene
  rifiutata.
- `docker build` con il nome in `SMOKE_IMAGE` (`sagra:smoke`).
- Poi tre passi: `boot.sh`, `storage-persistence.sh` e `backup-restore.sh`.
- Il controllo dei requisiti di piattaforma resta fuori, come da piano.

*Nuovo `scripts/smoke/boot.sh`*
- Usa la stessa `lib.sh` degli script di S.3: `.env` generato da
  `.env.docker.example` con segreti usa e getta, progetto Compose isolato,
  pulizia e ultimi log in caso di errore.
- Controlla:
  - `compose up -d --wait` di db, app, worker e scheduler;
  - `/up` risponde 200, letto come codice HTTP dentro il container;
  - `migrate:status --pending=1` esce con 0. Senza valore, `--pending` non
    fa fallire niente (verificato nel codice di Laravel);
  - worker e scheduler restano in esecuzione, senza nuovi riavvii, nei 30
    secondi dopo che l'app è pronta.

*Trovato: il worker si riavvia una volta su un database nuovo*
- Worker e scheduler partono insieme all'app, non dopo. Il worker legge
  `illuminate:queue:restart` dalla cache, che sta su database, prima che
  l'app abbia creato la tabella `cache`. Muore, e Docker lo riavvia.
- È una corsa, ma quasi sistematica: in locale 12 avvii su 13, e in CI
  anche con l'immagine vera. Dopo il riavvio resta su.
- Il 2.2b lo risolve già, perché fa dipendere worker e scheduler dall'app
  healthy. Fino ad allora `boot.sh` controlla che restino su una volta che
  l'app è pronta, e stampa il riavvio iniziale come `NOTE`.

*Verifiche (in locale)*
- La build vera qui non si può fare: il proxy blocca `deb.debian.org`, come
  in S.3. Gli script sono girati sull'immagine sostitutiva di S.3
  (Ubuntu e PHP 8.3, stessi passi di runtime e stesso entrypoint),
  ricostruita dal codice attuale:
  - `boot.sh` verde a ogni giro: 3 volte con la finestra di 15 secondi e
    una con quella definitiva di 30;
  - `storage-persistence.sh` con 4 controlli e `backup-restore.sh` con 22,
    tutti verdi.
- Il sostituto non ha l'healthcheck di FrankenPHP, quindi in locale
  `--wait` aspetta solo che i container siano avviati. Con l'immagine vera,
  in CI, aspetta anche l'app healthy.
- Shellcheck pulito sugli script eseguibili.
- **Mutazioni**, con modifiche temporanee all'override Compose, ognuna
  provata e poi annullata:
  - migrazioni all'avvio spente: fallisce `migrate:status`, e il worker va
    in crash ciclico;
  - worker che esce dopo 3 secondi: fallisce "resta su";
  - scheduler che esce dopo 20 secondi: fallisce "resta su". Con la prima
    finestra, di 15 secondi, passava: per questo è diventata di 30;
  - app con un healthcheck che fallisce: fallisce `up --wait`.
- Il 200 di `/up` non ha una mutazione sua: senza `/up`, `wait_for_app`
  (già in `lib.sh`) fa fallire lo script prima.

*Per il 2.2b* (✔ fatto nel 2.2b)
- Quando worker e scheduler aspettano l'app healthy, in `boot.sh` il
  controllo diventa "mai riavviati" e la `NOTE` sparisce.

*Deviazioni dal piano*
1. **Uno script nuovo, `boot.sh`, invece di passi inline nel job**: così
   si lancia anche a mano e usa la stessa `lib.sh` degli altri.
2. **Worker e scheduler nel controllo**, oltre ad app e db; il servizio di
   backup resta a `backup-restore.sh`, che ne controlla già l'healthcheck.
3. **Il controllo "resta su" tollera il riavvio iniziale del worker**, fino
   al 2.2b (vedi sopra).
4. **La prova con l'immagine vera è il primo run del job in CI**: in locale
   non si può costruire.

*Verificato in CI* (commit `ce2787e`, annotato dopo il run): il job
`image-smoke` è verde con l'immagine FrankenPHP vera.
- Compose 5.1.3; build in 72 secondi, job intero in circa 3 minuti e mezzo.
- `boot.sh` passa tutti i suoi 5 controlli, e stampa la `NOTE` del worker
  riavviato una volta.
- `storage-persistence.sh` (4 controlli) e `backup-restore.sh` (22) sono
  verdi.

**Il piano originale**

- Job `image-smoke`:
  - `docker build`;
  - `compose up --wait` con un `.env` generato;
  - `/up` risponde 200;
  - `migrate:status` senza pending;
  - gli script di S.3. Non costruiscono l'immagine: il job la costruisce e
    passa il nome in `SMOKE_IMAGE`. Serve Compose 2.24.4 o successivo
    (`!override`, `!reset` in `scripts/smoke/compose.smoke.yml`).
- Il controllo dei requisiti di piattaforma **non** entra qui, perché oggi
  fallirebbe: arriva con il 2.1.

---

## 7. Traccia A — prima della stagione

### 1 — Correzioni puntuali

Ognuna è un commit piccolo che inverte test "bug" dello step 0.

**1.1 — Autorizzazione su ordini e fornitori, cassa registrata ✔ fatto
(4/12/2026)** · ADR-005, ADR-008 · Dipende da: 0.3, 0.10 · Decisione: D29 ·
Stima: 1 giorno

**Esito.** Tre comportamenti cambiano, più una migrazione correttiva.
La suite passa da 1173 a 1215 test e Vitest da 70 a 75. Il deploy resta da
fare (vedi *Completato quando*).

*Codice*
- **Cassa registrata.** `OrderController` sceglie la cassa in un solo metodo,
  usato da `index` e da `store`: quella in sessione, altrimenti la prima
  dell'evento, ordinate per nome e poi per id. Con una cassa sola, quindi,
  l'ordine registra `till_id`, compare tra gli ordini recenti della cassa e
  rispetta il suo menu.
- **Una cassa con ordini non si cancella.**
  - La migrazione `2026_12_04_000001_restrict_deleting_tills_with_orders`
    cambia la FK `orders.till_id` da `nullOnDelete` a `restrictOnDelete`.
    Il `down` la riporta a `nullOnDelete`.
  - `TillController::destroy` controlla prima e risponde con un errore di
    validazione sulla chiave `till` (D35): «La cassa «…» ha già degli
    ordini, quindi non si può eliminare: ogni ordine resta legato alla cassa
    che l'ha battuto.». La FK resta come ultima difesa, se una vendita arriva
    tra il controllo e la cancellazione.
- **Stato di pagamento (`PUT /orders/{id}`).** Dopo `authorizeTenant` (404
  per gli altri tenant) passano:
  - l'organizzatore;
  - per una cassa con area, il responsabile di quell'area;
  - per una cassa senza area, solo l'organizzatore;
  - per un ordine senza cassa, chi ha un ruolo nell'evento dell'ordine.

  Tutti gli altri ricevono 403. Vendere resta di tutto lo staff, a qualunque
  cassa.
- **Fornitori.** `update` e `destroy` rispondono 403 a chi non è
  organizzatore, dopo il 404 per gli altri tenant. `store` resta aperto a
  tutto lo staff.
- **Interfaccia.**
  - `/cassa` passa `canChangePayment` per ogni ordine, calcolato una volta
    per cassa. Chi non può cambiarlo vede lo stato come etichetta, non come
    pulsante.
  - La cancellazione di una cassa mostra l'errore `till`. La conferma non
    dice più «Gli ordini già battuti restano».
  - `/forniture` passa `canManageSuppliers`, e Modifica ed Elimina compaiono
    solo all'organizzatore.
- `dominio-e-decisioni.md`: precisazioni nelle righe Ordini/Cassa e
  Forniture del §8.

*Test invertiti* (rinominati senza `bug`; il nome di prima è nel docblock)
- **Matrice:** le 10 celle `bug(…, '1.1')`. Sono 6 su modifica e
  cancellazione dei fornitori (cucina, bar, ex) e 4 su `PUT orders` (cucina
  sull'ordine passato, bar su entrambi, ex sull'ordine corrente). Ora sono
  tutte 403.
- **Nella matrice:**
  - `test_a_past_role_cannot_toggle_paid_on_current_orders`;
  - `test_a_past_role_cannot_edit_suppliers`;
  - `test_only_the_manager_of_the_tills_area_toggles_paid`;
  - `test_only_the_organizer_edits_and_deletes_suppliers` (aggiungere resta
    aperto allo staff).
- **`CassaTest`:** `test_a_single_till_records_its_orders`. Con una cassa
  sola, l'ordine registra la cassa, compare tra gli ordini della cassa, e un
  prodotto fuori menu viene rifiutato.
- **`TillTest`:** `test_deleting_a_till_keeps_its_orders` diventa
  `test_a_till_with_orders_cannot_be_deleted`, con il messaggio e la cassa
  che resta sull'ordine.

*Test nuovi*
- **Righe della matrice** (12 celle ciascuna):
  - `PUT orders/{eventOrder}`, cassa senza area: solo l'organizzatore;
  - `PUT orders/{looseOrder}`, ordine senza cassa: cucina e bar sull'ordine
    corrente, ex su quello passato `bug(302, 403, '9.4')`;
  - `DELETE tills/{till}`, cassa con ordini: `invalid:till` per chi la può
    gestire, 404 per gli altri, ex sulla propria cassa passata
    `bug('invalid:till', 403, '9.4')`.
- **Nella matrice:**
  - `test_the_payment_without_an_area_or_a_till`;
  - `test_a_till_with_orders_stays`.
- **`TillTest`:**
  - `test_a_till_without_orders_is_deleted`;
  - `test_the_database_keeps_a_till_with_orders`: la FK da sola, con la query
    che fallisce come ultima azione (§4);
  - `test_the_page_says_who_changes_the_payment`.
- **`FornitureTest`:** `test_only_the_organizer_manages_the_suppliers_on_the_page`.
- **Vitest:**
  - `Cassa.test.ts`: pulsante o etichetta per lo stato, messaggio della cassa
    con ordini (3 test);
  - `Forniture.test.ts`, nuovo: Modifica ed Elimina solo all'organizzatore
    (2 test).
- **404 per gli altri tenant:** lo tengono le righe `stranger` della matrice
  e `CrossTenantMatrixTest`.

*Verifiche*
- Suite completa (1215 test) verde su SQLite e su PostgreSQL 16 locale.
  Gruppo `pgsql` (5 test) verde. Pint, ESLint, Prettier e Vitest (75 test)
  puliti.
- **Migrazione** provata su un database di test PostgreSQL e su un file
  SQLite: `up` dà RESTRICT, `down` SET NULL, un nuovo `up` di nuovo
  RESTRICT. Su SQLite Laravel ricrea la tabella, e le altre 3 FK di `orders`
  restano.
- **Cancellazione di un evento (D33).** Con il RESTRICT, la cascata
  dall'evento funziona ancora su tutti e due i motori: gli ordini se ne vanno
  prima delle casse. `test_bug_d33_…` resta invariato e verde fino all'1.3.
- **Mutazioni**: 18, tutte uccise. Ognuna è stata provata e poi annullata.
  - La vendita legge la cassa solo dalla sessione, oppure senza il ripiego
    sulla prima cassa: fallisce `test_a_single_till_records_its_orders`.
  - Sul pagamento fallisce sempre la matrice, nelle celle indicate:
    - controllo tolto: `PUT orders/{order}`;
    - l'organizzatore non più privilegiato: `PUT orders/{eventOrder}`;
    - ordine senza cassa aperto a tutti, o a un ruolo in qualunque edizione:
      `PUT orders/{looseOrder}`, cucina sull'ordine passato;
    - cassa senza area aperta a tutti: `PUT orders/{eventOrder}`;
    - cassa con area aperta a tutti: `PUT orders/{order}`.
  - Il flag della pagina sempre vero: fallisce
    `test_the_page_says_who_changes_the_payment`.
  - Il controllo sugli ordini tolto dalla cancellazione della cassa: fallisce
    `DELETE tills/{till}`.
  - La FK di nuovo `nullOnDelete`: fallisce
    `test_the_database_keeps_a_till_with_orders`.
  - Fornitori:
    - modifica o cancellazione aperte allo staff: le righe della matrice;
    - senza il controllo di tenant, che il ruolo non sostituisce: la cella
      `stranger`, perché l'organizzatore di un'altra associazione modifica
      il fornitore;
    - `canManageSuppliers` sempre vero: il test di `FornitureTest`.
  - Frontend:
    - stato sempre pulsante: «shows the others the state, not a button»;
    - errore della cassa ignorato: «shows why a till with orders stays»;
    - pulsanti dei fornitori sempre visibili: il test di `Forniture.test.ts`.

*Completato quando*
- **Test elencati verdi in CI e test bug invertiti nello stesso commit:
  fatto.** Sul commit `2cf9106` sono verdi tutti e 5 i job: backend su
  SQLite, backend su PostgreSQL con il gruppo `pgsql`, frontend, quality e
  image-smoke.
- **Deploy e `/up`: da fare (maintainer).** Il deploy porta una migrazione:
  `php artisan migrate`, poi `/up`.
- **Compatibilità all'indietro.** Nella finestra di deploy, la versione N-1
  che cancella una cassa con ordini riceve un 500 dalla FK, invece di
  azzerare il collegamento. La produzione è vuota (S.1), quindi il caso non
  si presenta. Al contrario, la versione N accetta gli ordini senza cassa
  scritti dalla N-1: valgono per loro le regole dell'ordine senza cassa.

*Deviazioni dal piano*
1. **Una riga in più nella matrice, «ordine senza cassa»**, perché la regola
   è nel piano ma non aveva una riga.
2. **La riga `DELETE tills` già presente passa su una cassa senza ordini**
   (`spareTill`), così continua a provare chi può cancellare. La riga sulla
   cassa con ordini è quella nuova. Nella fixture ogni area ha ora una cassa
   di riserva. Le due Cucine hanno in più una cassa senza area con il suo
   ordine e un ordine senza cassa. Anche `TwoTenants` ha una cassa di
   riserva, e la riga `DELETE tills` di `CrossTenantMatrixTest` punta lì:
   la protezione tra tenant si prova senza che il controllo sugli ordini la
   copra.
3. **Nella matrice, ogni cella vende alla cassa del suo set (sessione).**
   Senza scelta la vendita ora va alla prima cassa dell'evento, «Cassa Bar»,
   che non vende il panino della Cucina. Per la stessa ragione
   `test_bug_adr005_past_role_creates_orders` (9.4) mette la cassa in
   sessione e conta gli ordini in modo relativo: resta un test bug.
4. **Interfaccia** (non era nel piano): etichetta al posto del pulsante di
   pagamento, errore della cassa con ordini, pulsanti dei fornitori. Senza,
   chi non ha il permesso avrebbe pulsanti che rispondono 403.
5. **I test invertiti cambiano nome** e perdono `bug`. Il nome di prima resta
   nel docblock.
6. **Messaggio comprensibile** come errore di validazione sulla chiave
   `till`, mostrato dalla pagina Cassa. La chiave generica `domain` e il
   componente globale arrivano con l'1.2.

**Il piano originale**

- *Cosa:*
  - `OrderController::store` risolve la cassa come fa `index`: dalla
    sessione, altrimenti la prima cassa dell'evento. Così con una sola cassa
    l'ordine registra `till_id`;
  - una cassa con ordini non si cancella: `orders.till_id` passa a
    `restrictOnDelete`, con un messaggio comprensibile;
  - `PUT /orders/{id}`:
    - ordine con una cassa che ha un'area: lo possono fare l'organizzatore o
      il responsabile di quell'area;
    - cassa senza area: solo l'organizzatore;
    - ordine senza cassa (evento senza casse, o dati storici): basta un ruolo
      nell'evento dell'ordine;
  - fornitori: chiunque sia staff può crearli; modificarli e cancellarli
    resta all'organizzatore.
- *Test:*
  - si invertono le righe "bug" della matrice e
    `test_bug_adr008_single_till_orders_have_no_till`;
  - nuove righe: "cassa senza area", "cassa con ordini non cancellabile";
  - il 404 si mantiene per gli altri tenant.

**1.2 — Errori di dominio come errori di validazione ✔ fatto (5/12/2026)** ·
ADR-002 · Dipende da: 0.5 · Decisione: D35 · Stima: 1 giorno

**Esito.** Una regola di dominio violata arriva come errore sul modulo, in
italiano. La suite passa da 1215 a 1222 test e Vitest da 75 a 81. Il deploy
non porta migrazioni.

*Codice*
- **`App\Exceptions\DomainRuleException`**, sottoclasse di
  `DomainException`. La lanciano le quattro regole dei modelli, con messaggi
  in italiano:
  - `Shift`: «Un turno non può finire prima di iniziare.»;
  - `Phase`: «Una fase non può finire prima di iniziare.» e «Le fasi non
    possono sovrapporsi.»;
  - `PersonRole`: «Un responsabile deve avere un'area.».
- **`withExceptions`** la trasforma con `map()` in una `ValidationException`
  sulla chiave `domain`: redirect indietro con l'errore, come ogni errore di
  validazione. Non la segnala nei log (`dontReport`).
- **`FlashMessages`** nel layout (`AppLayout`), sopra ogni pagina:
  - `errors.domain` come avviso rosso (`role="alert"`) e `flash.success` come
    esito verde (`role="status"`), ognuno con un pulsante per chiuderlo;
  - un messaggio chiuso resta chiuso finché una visita nuova non porta props
    nuove. Così la ricarica parziale delle comande non lo riapre;
  - gli errori dei campi restano vicino ai campi.
- **`flash.success`** condiviso da `HandleInertiaRequests`. La notifica di
  prova manda «Notifica di prova inviata: arriva a momenti.», al posto di
  `testNotificationSent`, che nessuna pagina riceveva. La pagina
  Organizzazione perde il suo messaggio locale, che sarebbe un doppione.
- **`validateEvent`** ordina e confronta le date delle fasi con Carbon.
- **`App\Support\ShiftSchedule::moveByDays`** sposta un turno di N giorni
  conservando gli orari. Se un orario non esiste nel giorno di arrivo, dà un
  errore di dominio: «Il turno 02:30–03:00 non si può copiare al
  28/03/2027: quel giorno le 02:30 non esistono, perché scatta l'ora
  legale.». L'helper legge gli orari come ora locale (D36), perché
  PostgreSQL li restituisce etichettati UTC: è quello che farà il cast
  dell'1.8.
- **`replicateDay`** usa l'helper dentro una transazione: o tutti i turni del
  giorno, o nessuno. Anche la replica dell'edizione usa l'helper.
- `dominio-e-decisioni.md`: la riga D35 dice com'è implementata.

*Test invertiti* (rinominati; il nome di prima è nel docblock)
- `test_overlapping_phases_without_leading_zeros_are_refused_by_the_form`:
  errore su `phases`, nessuna fase scritta.
- `test_replicating_a_day_onto_the_dst_day_is_refused`: errore su `domain`
  con il messaggio dell'ora legale, nessun turno copiato.
- `test_replicating_an_edition_onto_the_dst_day_is_refused`: errore su
  `domain`. Nessun evento, fase o turno in più.

*Test nuovi*
- **In `DomainErrorsTest`:**
  - fasi senza zeri iniziali che non si sovrappongono: accettate;
  - un turno che solo con la fine cade nell'ora che salta: rifiutato
    anche lui;
  - un giorno che non si può copiare tutto non viene copiato per niente;
  - un giorno normale si copia con gli stessi orari;
  - una `DomainRuleException` lanciata da una rotta del test diventa un
    errore su `domain` e non viene segnalata;
  - una `DomainException` generica resta 500 e viene segnalata.
- **I test dei modelli** in `tests/Feature/Core` controllano classe e
  messaggio italiano delle quattro regole.
- **`OrganizationSettingsTest`:** `test_the_test_notification_says_it_went`.
  Il flash arriva alla pagina una volta sola.
- **Vitest:**
  - `FlashMessages.test.ts` (5 test): niente senza messaggi, avviso,
    errori dei campi esclusi, esito, chiusura che resiste alla ricarica
    parziale;
  - `AppLayout.test.ts`: i messaggi stanno sopra la pagina.

*Verifiche*
- Suite completa (1222 test) verde su SQLite e su PostgreSQL 16 locale.
  Gruppo `pgsql` verde. Pint, ESLint, Prettier e Vitest (81 test) puliti.
- **Mutazioni**: 16, tutte uccise, ognuna provata e poi annullata. Due erano
  sopravvissute al primo giro e hanno portato due test:
  - **ordinamento delle fasi come testo:** il caso che si sovrappone lo
    prendeva comunque. Ora c'è il caso che non si sovrappone;
  - **messaggio del modello in inglese:** nessun test lo fissava. Ora lo
    fissano i test dei modelli.

  Le altre:
  - senza `map()`: 500;
  - senza `dontReport`: segnalata;
  - `map()` su ogni `DomainException`: il 500 generico sparisce;
  - confronto come stringhe;
  - helper senza controllo dell'ora legale, o senza la lettura come ora
    locale (che fallisce solo su PostgreSQL);
  - replica del giorno senza transazione;
  - replica dell'edizione senza helper;
  - `success` non condiviso;
  - `PersonRole` con una `DomainException` generica;
  - nel componente: errori dei campi mostrati, chiusura per sempre,
    `FlashMessages` tolto dal layout.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `158fe42` sono verdi tutti e 5 i job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione.

*Deviazioni dal piano*
1. **Una sottoclasse invece di `DomainException`.** Symfony ne lancia un paio
   al suo interno. Convertirle tutte in errori per l'utente nasconderebbe un
   bug, che invece deve restare un 500 nei log.
2. **La chiave del flash è `success`, non `status`.** Le pagine di
   autenticazione e delle impostazioni usano `status` per i loro codici
   (`verification-link-sent`): il componente globale li mostrerebbe grezzi.
3. **L'helper serve anche la replica dell'edizione, non solo
   `replicateDay`.** Il piano lo lasciava al 5.4. Senza, la replica
   dell'edizione sull'ora legale darebbe il messaggio generico del modello.
4. **L'helper controlla l'ora legale da sé**, invece di lasciar fare
   all'invariante del modello. Il messaggio è chiaro, e prende anche il caso
   in cui solo la fine cade nell'ora che salta: lì il modello non direbbe
   niente e il turno finirebbe un'ora dopo.
5. **L'helper legge gli orari come ora locale**, anticipando per i soli turni
   copiati il cast dell'1.8. Senza, su PostgreSQL il controllo non vede il
   cambio d'ora.

**Il piano originale**

- *Cosa:*
  - `withExceptions` trasforma un `DomainException` in un redirect `back()`
    con un errore sulla chiave `domain`, con messaggi in italiano;
  - un componente globale di errori e flash nel layout (corregge anche il
    flash `testNotificationSent`, che oggi non arriva);
  - confronto delle date in `EventController::validateEvent` fatto con
    Carbon, non sulle stringhe;
  - un unico helper per spostare i turni di N giorni, usato da `replicateDay`
    (e poi da 5.4). La replica del giorno e dell'edizione sull'ora legale
    diventa un errore di dominio: nessun 500 e nessun evento creato.
- *Test:* si invertono i tre test bug di `DomainErrorsTest`; un test Vitest
  mostra l'errore globale.

**1.3 — Cancellazione dell'evento protetta ✔ fatto (5/12/2026)** · D33 ·
Dipende da: 0.10, 1.2 · Decisione: D33, D35 · Stima: 0,5 giorni

**Esito.** Un evento con ordini o forniture non si cancella più: si riceve un
errore che dice perché. Un evento senza ordini né forniture si cancella come
prima, e la conferma dice cosa porta via. La suite passa da 1222 a 1230 test
e Vitest da 81 a 84. C'è una migrazione correttiva.

*Codice*
- **Il rifiuto lo danno i moduli, non il core.**
  - `OrdersServiceProvider` e `SuppliesServiceProvider` ascoltano
    `Event::deleting`. Se l'evento ha ordini o forniture lanciano una
    `DomainRuleException`, che l'1.2 trasforma in un errore sulla chiave
    `domain`: «L'evento «Sagra 2027» ha già 3 ordini, cioè un incasso: per
    questo non si può eliminare.» e «… ha già 2 forniture, cioè delle spese:
    …».
  - Il controllo non guarda il flag del modulo. Spegnere un modulo nasconde i
    dati ma non li cancella, quindi un evento con il modulo spento resta
    protetto.
  - Gli allegati appartengono a una fornitura, quindi basta contare le
    forniture.
  - I due provider stanno in `bootstrap/providers.php` e nella mappa dei
    moduli (`Tests\Feature\Architecture\Modules`): il core non nomina
    nessuna classe di modulo, e `CoreModuleBoundaryTest` resta com'era.
- **L'ultima difesa è nel database.** La migrazione
  `2026_12_05_000001_restrict_deleting_events_with_orders_or_supplies` porta
  `orders.event_id` e `supplies.event_id` da `cascadeOnDelete` a
  `restrictOnDelete`. Il `down` le riporta a `cascadeOnDelete`. Provata su
  PostgreSQL avanti, indietro e di nuovo avanti.
- **La conferma dice cosa si cancella davvero.**
  - `EventController::show` passa `event.deletes`, con il numero di turni,
    iscrizioni e responsabili (persone distinte) dell'evento.
  - `Events/Show.vue` costruisce il messaggio: le fasi, N aree, N turni, N
    iscrizioni (disponibilità e assegnazioni) e N responsabili, insieme al
    listino e alle casse; non si può annullare; un evento con ordini o
    forniture invece non si elimina.
  - Se il server rifiuta, l'errore compare nell'area messaggi del layout
    (1.2).

*Test invertiti*
- `EventDeletionTest::test_bug_d33_deleting_an_event_wipes_orders_and_orphans_invoices`
  → `test_an_event_with_orders_and_invoices_is_not_deleted`. Ora l'evento,
  gli ordini, la fornitura, la riga dell'allegato e il file su disco restano,
  e la risposta torna alla pagina con l'errore `domain`.

*Test nuovi*
- In `EventDeletionTest`:
  - un evento con un ordine e il modulo spento è rifiutato, con il messaggio
    al singolare;
  - un evento con sole forniture è rifiutato;
  - il messaggio conta gli ordini (3) e dice «una fornitura» al singolare;
  - un evento senza ordini né forniture si cancella con fasi, aree,
    sotto-aree, turni, iscrizioni, responsabili, listino e casse. Un altro
    evento conserva i suoi, compresi i suoi ordini e le sue forniture;
  - la pagina dell'evento conta turni, iscrizioni e responsabili del solo
    evento, e conta una volta sola un responsabile con due aree;
  - le chiavi esterne rifiutano da sole: una cancellazione di massa salta gli
    eventi del modello, e la query che fallisce è l'ultima azione (§4). Un
    test per gli ordini e uno per le forniture.
- Vitest, `Events/Show.test.ts`: il messaggio di conferma con i numeri e
  l'avviso su ordini e forniture, il singolare, e nessuna richiesta se la
  conferma è annullata.
- Fixture cross-tenant: `TwoTenants` ha uno `spareEvent` vuoto. Il controllo
  positivo di `DELETE events/{event}` lo usa, perché l'evento del fixture ha
  ordini e forniture.

*Verifiche.* 18 mutazioni, tutte uccise. Una era sopravvissuta al primo giro:
le forniture contate su tutti gli eventi. Nel test dell'evento cancellabile
l'altro evento non aveva né ordini né forniture; ora li ha, e lo stesso test
uccide anche la mutazione gemella sugli ordini.

Le altre:
- un provider non registrato (una per modulo);
- il controllo degli ordini solo con il modulo acceso;
- il listener che annulla in silenzio (`return false`) invece di lanciare;
- il singolare sbagliato, per ordini e per forniture;
- una FK lasciata a `cascadeOnDelete` (una per tabella);
- i conteggi della conferma su tutti gli eventi (turni, iscrizioni), i
  responsabili non distinti, i conteggi tolti;
- nel componente: la conferma ignorata, le iscrizioni tolte dal messaggio,
  il singolare sbagliato, l'avviso su ordini e forniture tolto.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `4dbca71` sono verdi tutti e 5 i job.
- **Un evento vuoto resta cancellabile: fatto**, con il test dello scheletro.
- **Deploy e `/up`: da fare (maintainer).** Il deploy porta una migrazione:
  `php artisan migrate`, poi `/up`. La produzione è vuota (S.1), quindi
  nessun evento con ordini da correggere.

*Deviazioni dal piano*
1. **Il rifiuto sta nei moduli, non in `EventController`.** Il piano diceva
   solo «rifiuto con un errore di validazione». Contare ordini e forniture dal
   controller avrebbe fatto nominare al core due classi di modulo, contro
   ADR-006 e `CoreModuleBoundaryTest`. Un listener su `Event::deleting` in un
   provider per modulo tiene la dipendenza nel verso giusto, senza introdurre
   ancora il contratto `ModuleDefinition`.
2. **Se l'evento ha sia ordini sia forniture, il messaggio ne nomina uno
   solo**, quello del primo provider registrato (gli ordini). Basta per dire
   perché l'evento resta; unire i due messaggi richiederebbe un registro
   comune.
3. **La conferma conta solo i dati del core** (aree, turni, iscrizioni,
   responsabili). Listino e casse sono nominati senza numeri, per la stessa
   ragione della deviazione 1.

**Il piano originale**

- *Cosa:*
  - rifiuto con un errore di validazione se l'evento ha ordini, forniture o
    allegati;
  - migrazione: `orders.event_id` e `supplies.event_id` diventano
    `restrictOnDelete` (nessun dato da correggere);
  - un messaggio di conferma che dice cosa si cancella davvero.
- *Test:* si inverte il test bug D33; un evento vuoto resta cancellabile.

**1.4 — Un solo percorso di cancellazione delle persone e indici parziali ✔
fatto (5/12/2026, dry-run in produzione da fare)** · ADR-010, ADR-004 ·
Dipende da: 0.4, 0.9, 1.2 · Decisione: D23, D34, D35, D41 · Stima: 1 giorno

**Esito.** Cancellare una persona vuol dire anonimizzarla, da qualunque
parte la si cancelli. Un contatto lasciato da una riga cancellata non blocca
più nessuno. La suite passa da 1230 a 1254 test e Vitest da 84 a 86. Ci sono
una migrazione e un comando da eseguire in produzione (vedi *Completato
quando*).

*Codice*
- **`App\Actions\ErasePerson`** (D23, D34), la prima Action del progetto.
  Riceve l'attore e la persona, e fa nell'ordine:
  - **controllo d'ingresso:** la persona stessa, o un organizzatore della
    stessa associazione, altrimenti `AuthorizationException` (403);
  - **ultimo organizzatore:** `DomainRuleException` «Sei l'unico
    organizzatore: nomina prima un altro organizzatore.»;
  - **anonimizzazione in una transazione:** prima raccoglie i turni futuri su
    cui la persona era *assegnata*, poi chiama `anonymize()`;
  - **posti liberati:** dopo il commit, per ognuno di quei turni,
    `SeatFreedNotifier` con l'attore come mittente. Un turno ancora coperto,
    uno passato o uno per cui la persona si era solo offerta non vengono
    annunciati.
- **I tre ingressi passano dall'Action.**
  - `PersonController::destroy` anonimizza al posto del soft delete, e
    risponde «Hai eliminato Mario Rossi: nome e contatti sono cancellati, i
    suoi turni passati restano anonimi.». L'organizzatore che cancella sé
    stesso viene disconnesso, come da `/me/erase`.
  - `/me/erase`: il rifiuto dell'ultimo organizzatore è un errore `domain`,
    che il layout mostra.
  - Impostazioni: il rifiuto resta sul campo `password` del dialogo, perché è
    lì che lo si legge.
  - Chi cancella sé stesso passa all'Action l'istanza autenticata. Così il
    logout trova il `remember_token` già vuoto e non ne scrive uno nuovo
    sulla riga anonima.
- **`Person::anonymize()`** prende i campi da una costante `ERASED`. Su una
  riga già cancellata non tocca `deleted_at`. Lo scope `withPersonalData`
  trova le righe in cui almeno uno di quei campi non è ancora svuotato.
- **Indici parziali.** La migrazione
  `2026_12_05_000002_make_people_contacts_unique_among_active_people`
  ricrea `people_tenant_id_phone_unique` e `people_tenant_id_email_unique`
  con `WHERE deleted_at IS NULL`, con SQL grezzo valido su PostgreSQL e su
  SQLite. Il `down` torna agli indici pieni, e fallisce se una riga
  cancellata e una attiva condividono un contatto. Provata avanti, indietro e
  di nuovo avanti su entrambi i motori.
- **Impostazioni:** la regola di unicità dell'email ha `withoutTrashed()`,
  come gli altri ingressi.
- **`people:anonymize-trashed {--dry-run}`.** Conta le righe cancellate che
  hanno ancora dati personali. Senza `--dry-run` le anonimizza una per una,
  ciascuna nella sua transazione, e conserva la data di cancellazione. Toglie
  anche i turni futuri, i ruoli, i link e le sottoscrizioni push rimasti, e
  non manda notifiche. È idempotente.
- **Conferma di `/people`:** dice che nome, contatti e accessi vengono
  cancellati, che la persona lascia i turni futuri (e che l'area viene
  avvisata), che i turni passati restano senza nome, e che non si può
  annullare.

*Prima del cambio.* `ErasureSideEffectsTest` non esisteva, e lo scrive
questo step. Prima della modifica i quattro test giravano verdi sul codice di
allora, compreso il test bug sul vecchio `/me/erase`. Con il nuovo percorso il
test bug fallisce, e si inverte.

*Test invertiti*
- `ErasureSideEffectsTest::test_bug_adr010_self_erasure_frees_the_seat_silently`
  → `test_self_erasure_tells_the_area_a_seat_is_free`.
- `OrganizerDeletePersonTest`:
  - `test_bug_adr010_organizer_delete_keeps_pii_and_commitments` →
    `test_organizer_delete_anonymizes_and_frees_the_seat`. Campi svuotati;
    iscrizione futura, ruolo, push, link e token spariti; l'area avvisata,
    l'organizzatore che ha agito no; il messaggio di esito;
  - `test_bug_adr010_the_last_organizer_can_delete_themselves_via_people` →
    `test_the_last_organizer_cannot_delete_themselves_via_people`.
- `ContactUniquenessTest`:
  - `test_bug_adr004_readding_a_deleted_phone_is_a_500` →
    `test_a_deleted_persons_phone_can_be_added_again`;
  - `test_bug_adr004_settings_profile_counts_deleted_people` →
    `test_settings_profile_ignores_deleted_people`.

*Test nuovi*
- `ErasureSideEffectsTest`: la storia passata resta e conta, sulla riga
  anonima; il contatto si riusa; né un link di prima né la vecchia password
  aprono l'account; solo un turno futuro rimasto scoperto viene annunciato.
- `OrganizerDeletePersonTest`: l'organizzatore che cancella sé stesso da
  `/people` è anonimizzato e disconnesso, con `remember_token` vuoto e il
  link di prima inutile; il controllo d'ingresso dell'Action rifiuta un
  volontario e un organizzatore di un'altra associazione.
- `ContactUniquenessTest::test_a_contact_kept_by_a_deleted_row_is_accepted`:
  una riga cancellata alla vecchia maniera, con il contatto ancora sopra, non
  blocca nessuno dei 12 ingressi.
- `ErasureTest`: `/people` è il terzo percorso di cancellazione di sé, con la
  stessa verifica di tutti i campi.
- `AnonymizeTrashedCommandTest`: il dry-run conta e non cambia nulla;
  l'esecuzione anonimizza solo la riga cancellata con dati personali,
  conserva la data di cancellazione, toglie turno futuro, ruolo e push,
  lascia la storia passata e non tocca né le attive né le già anonime; un
  secondo giro trova 0; ognuno dei 9 campi, da solo, fa contare la riga.
- Vitest, `People/Index.test.ts`: il testo della conferma e nessuna
  richiesta se la si annulla.

*Verifiche.* 23 mutazioni, tutte uccise:
- `/people`: soft delete nudo, istanza sbagliata per chi cancella sé stesso,
  niente logout, niente messaggio di esito;
- Action: senza il controllo dell'ultimo organizzatore, senza annuncio,
  annuncio a nome della persona cancellata, anche i turni solo offerti,
  chiunque può cancellare, un organizzatore di qualunque associazione;
- `anonymize()` che cancella di nuovo una riga già cancellata;
- lo scope in AND, o senza i campi non nulli;
- un indice non parziale (telefono, email);
- impostazioni senza `withoutTrashed`, o con l'errore su `domain`;
- `/me/erase` sul vecchio percorso;
- comando: il dry-run che scrive, anche le righe attive, tutte le righe
  cancellate;
- nel componente: la conferma ignorata, il vecchio testo.

Per arrivarci, due test sono stati rinforzati:
- **il collega senza email non riceveva nulla anche con la notifica
  inviata:** senza canali il fake non la registra. Ora ha un'email;
- **l'organizzatore non era nel pubblico dell'area:** l'annuncio a nome della
  persona cancellata sopravviveva. Ora ha lavorato nell'area.

La transazione dell'Action non ha un test: farla fallire a metà richiede di
iniettare un errore.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `1bf23cb` sono verdi tutti e 5 i job.
- **Dry-run in produzione: da fare (maintainer).** Dopo il deploy:
  `php artisan migrate`, poi `php artisan people:anonymize-trashed --dry-run`,
  da annotare qui. La produzione è vuota (S.1), quindi il conteggio atteso è
  0. Se non lo fosse, l'esecuzione reale (`people:anonymize-trashed`) aspetta
  la tua conferma, e poi un secondo dry-run deve dare 0.
- **Deploy e `/up`: da fare (maintainer).**

*Deviazioni dal piano*
1. **`ErasureSideEffectsTest` è nato in questo step**, non prima: il piano lo
   dava per esistente. Il test bug è stato verificato sul vecchio percorso
   prima di invertirlo.
2. **`/me/erase` risponde su `domain`, non più su `erase`.** Nessuna pagina
   mostrava `erase`, quindi l'organizzatore unico non vedeva il rifiuto; ora
   lo mostra il layout. `ErasureTest` è aggiornato di conseguenza. Le
   impostazioni invece restano su `password`.
3. **L'organizzatore che si cancella da `/people` viene disconnesso.** Prima
   restava in una sessione di una riga ormai anonima.
4. **Il comando chiama `anonymize()`, non l'Action**, e non manda notifiche:
   le righe sono già cancellate e non c'è un attore. Sceglie le righe in base
   ai campi personali, non alle relazioni: una riga cancellata alla vecchia
   maniera ha sempre almeno nome e contatti.
5. **Fuori dal piano, la conferma e il messaggio di esito di `/people`**, che
   descrivevano ancora il vecchio comportamento.
6. **Il controllo dell'ultimo organizzatore sta fuori dalla transazione.**
   Due organizzatori che si cancellano a vicenda nello stesso istante
   potrebbero passarlo entrambi. È un caso remoto e non ha un lock.
7. **`test_a_deleted_persons_phone_can_be_added_again` non prova gli indici
   parziali:** la cancellazione ora svuota il telefono. Li prova il test con
   la riga cancellata alla vecchia maniera, su tutti gli ingressi.

**Il piano originale**

- *Prima del cambio:*
  - `ErasureSideEffectsTest::test_bug_adr010_self_erasure_frees_the_seat_silently`;
  - `test_past_history_still_counts_as_anonymous`;
  - `test_a_contact_can_be_reused_after_self_erasure`;
  - `test_an_erased_person_can_no_longer_get_in`.
- *Cosa:*
  - Action `ErasePerson`, usata da `PersonController::destroy`, da `/me/erase`
    e dalle impostazioni. Anonimizza, blocca la cancellazione dell'ultimo
    organizzatore e annuncia il posto liberato se la persona era assegnata a
    turni futuri;
  - migrazione: gli indici unici su `(tenant_id, phone)` e `(tenant_id, email)`
    diventano parziali `WHERE deleted_at IS NULL`;
  - la regola di unicità di settings/profile esclude le righe cancellate
    (`withoutTrashed()`), come gli altri ingressi (0.4);
  - comando `people:anonymize-trashed --dry-run` per le righe già cancellate
    che conservano dati personali. Si esegue in produzione dopo la tua
    conferma.
- *Test:*
  - si invertono i bug di 0.9, `…_readding_a_deleted_phone_is_a_500`,
    `…_settings_profile_counts_deleted_people` e
    `…_self_erasure_frees_the_seat_silently`;
  - `AnonymizeTrashedCommandTest`: `--dry-run` non modifica nulla e stampa il
    conteggio; l'esecuzione reale anonimizza solo le righe cancellate con
    dati personali, non tocca le attive ed è idempotente.
- *Completato quando:* il dry-run è annotato in produzione, l'esecuzione
  reale avviene dopo la tua conferma e il conteggio residuo è 0.

**1.5 — Recupero accesso e password dimenticata ✔ fatto (5/12/2026)** ·
ADR-004 · Dipende da: 0.4 · Stima: 3 ore

**Esito.** Il recupero da `/recover` non disconnette più nessuno, e trova
l'email anche scritta con la maiuscola. La suite passa da 1254 a 1255 test.
Nessuna migrazione.

*Codice*
- **`Person::createMagicLink()`** ha un secondo argomento, `endSessions`,
  che vale `true` di default. Senza di esso il link sostituisce quello in
  sospeso ma lascia `remember_token` com'è. La rigenerazione
  dell'organizzatore, cioè il kill switch, e la creazione di una persona da
  parte di un responsabile restano come prima.
- **`RecoveryController`:**
  - crea il link con `endSessions: false`: chi chiede il recupero può non
    essere la persona, e il link va comunque nella sua casella;
  - cerca l'email in minuscolo. Gli spazi li toglie già il middleware
    `TrimStrings`.

*Test invertiti* (in `RecoveryTest`)
- `test_bug_adr004_recovery_rotates_remember_token` →
  `test_recovery_keeps_the_remembered_devices`: il link parte e
  `remember_token` resta quello.
- `test_bug_adr004_recovery_is_case_sensitive` →
  `test_recovery_ignores_case_and_spaces`, con « Maria@Example.com »: il link
  parte.

*Test nuovi*
- `test_recovery_replaces_the_pending_link`: dopo il recupero c'è un solo
  link, e quello di prima non apre più.
- Restano verdi `test_organizer_regeneration_still_kills_sessions` e
  `test_forgot_password_ignores_case_and_spaces`.

*Verifiche.* 6 mutazioni:
- uccise: il recupero con il kill switch; il flag ignorato, che ruota
  sempre; il flag che non ruota mai; la ricerca senza minuscolo; il vecchio
  link non revocato;
- sopravvissuta: il `trim()` tolto. `TrimStrings` lo rendeva superfluo,
  quindi il `trim()` è stato tolto dal codice.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `51c6fd2` sono verdi tutti e 5 i job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione.

*Deviazioni dal piano*
1. **Niente `trim()` nel controller:** l'input arriva già senza spazi
   (`TrimStrings`), come ha mostrato la mutazione sopravvissuta. Il test con
   gli spazi resta, e copre il middleware.
2. **Un argomento di `createMagicLink`, non un metodo nuovo:** i chiamanti
   sono tre, e il default tiene il comportamento più sicuro, quello del kill
   switch, per chi non dice nulla.

**Il piano originale**

- *Cosa:*
  - il recupero crea il link senza ruotare `remember_token`;
  - `RecoveryController` normalizza l'email (trim e minuscole) prima della
    ricerca. `PasswordResetLinkController` lo fa già da S.2b, e
    `NewPasswordController` non cerca più per email (token legato alla
    persona): lo ha verificato lo 0.4.
- *Test:* si invertono i due bug di `RecoveryTest`;
  `test_organizer_regeneration_still_kills_sessions` e
  `test_forgot_password_ignores_case_and_spaces` restano verdi.

**1.6 — Notifiche coerenti con il modulo e con le pagine ✔ fatto
(5/12/2026)** · D24, ADR-009 · Dipende da: 0.6, 0.7 · Decisione: D24 ·
Stima: 0,5 giorni

**Esito.** Un'edizione con i turni spenti non manda più promemoria né «nuovi
turni». Le notifiche per chi gestisce l'area portano a Gestione turni. Un
tocco sulla notifica apre la sua pagina, o la mette in primo piano se è già
aperta. La suite passa da 1255 a 1256 test e Vitest da 86 a 88. Nessuna
migrazione.

*Codice*
- **`shifts:send-reminders`** filtra le iscrizioni con
  `Event::hasModule(Module::Shifts)`, che conosce i default. Un'iscrizione
  saltata resta senza `reminded_at`: se il modulo torna acceso in tempo, il
  promemoria parte.
- **`NewShiftsNotifier`** non fa nulla se l'evento dell'area ha i turni
  spenti. Il turno viene creato lo stesso.
- **`AvailabilityReceived` e `SubstitutionRequested`** linkano
  `route('manage.shifts')`, nel push e nel pulsante dell'email.
- **`public/sw.js`:** al tocco cerca una finestra il cui percorso coincide
  con quello del link, risolto rispetto alla finestra (il server manda URL
  assoluti), e la mette a fuoco; altrimenti apre il link. Prima metteva a
  fuoco qualunque finestra con «/me» nell'URL.

*Test invertiti*
- `ShiftReminderTest::test_bug_adr006_reminders_ignore_the_shifts_module` →
  `test_reminders_skip_an_edition_with_the_shifts_module_off`: nessun invio,
  `reminded_at` vuoto; riacceso il modulo, il promemoria parte.
- `NewShiftsNotificationTest::test_bug_adr006_new_shifts_ignore_the_shifts_module`
  → `test_new_shifts_skip_an_edition_with_the_shifts_module_off`, sui tre
  ingressi: il turno c'è, l'avviso no.
- `RenderingTest::test_bug_adr009_management_notifications_link_to_me` →
  `test_management_notifications_link_to_gestione_turni`. Nel provider le due
  notifiche hanno `/manage/shifts` sia nel push sia nell'email, dove prima
  c'era `null`.
- `sw.test.ts`, `test_bug_adr009_notification_click_focuses_me_regardless_of_url`
  → «opens the notification's page even when /me is open».

*Test nuovi*
- `test_reminders_go_for_an_edition_with_the_default_modules`:
  `enabled_modules` nullo vuol dire turni accesi.
- `sw.test.ts`: con un link assoluto mette a fuoco la finestra sulla stessa
  pagina; `/members` non vale come `/me`.

*Verifiche.* 10 mutazioni, tutte uccise:
- promemoria senza il filtro, o con `enabled_modules` nullo letto come
  spento;
- «nuovi turni» senza il controllo del modulo;
- ciascuno dei quattro link (push ed email delle due notifiche) rimesso su
  `/me`;
- nel service worker: la vecchia regola su «/me», il link non risolto, il
  confronto per prefisso.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `7bdbb71` sono verdi tutti e 5 i job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione. Il nuovo
  `sw.js` arriva ai dispositivi al prossimo aggiornamento del service worker.

*Deviazioni dal piano*
1. **Si confronta il percorso, non l'URL intero.** Il server manda URL
   assoluti, quindi un confronto diretto con il percorso della finestra non
   troverebbe mai la pagina. La query string non conta.
2. **«Si è liberato un posto» non guarda il flag.** Non è automatica: parte
   quando una persona lascia un turno. Il piano nominava solo promemoria e
   «nuovi turni».

**Il piano originale**

- *Cosa:*
  - promemoria e "nuovi turni" saltano gli eventi con `shifts` spento;
  - `AvailabilityReceived` e `SubstitutionRequested` linkano
    `/manage/shifts`;
  - il service worker mette a fuoco, o apre, la finestra con l'URL della
    notifica.
- *Test:* si invertono i bug di 0.6 e 0.7, compreso quello di
  `resources/js/sw.test.ts`; nel provider di `RenderingTest` si scrive
  `/manage/shifts` per le due notifiche di gestione.

**1.7 — Annullare turni avvisa gli assegnati ✔ fatto (5/12/2026)** ·
ADR-002 · Dipende da: 0.5, 0.7 · Decisione: D23 · Stima: 0,5 giorni

**Esito.** Chi era assegnato a un turno futuro viene avvisato quando il turno
viene annullato, da qualunque delle tre strade. Prima nessuno lo sapeva. La
suite passa da 1256 a 1270 test; Vitest resta a 88. Nessuna migrazione.

*Codice*
- **`App\Notifications\ShiftCancelled`**, nuova, in coda. Canali come le
  altre notifiche personali: push se c'è un'iscrizione, email se c'è
  l'indirizzo. Il push dice «Turno annullato» e porta a `/me`; l'email ha il
  pulsante «I tuoi turni» e la firma dell'edizione.
  - Porta solo testo (area, edizione, giorno e orario), non il turno: quando
    la coda la manda, il turno non esiste più. `ShiftCancelled::of($shift)`
    compone il testo prima della cancellazione.
- **`App\Actions\CancelShifts`**, `__invoke(Person $actor, iterable $shifts)`:
  - controllo d'ingresso (D23): l'attore gestisce l'area di ogni turno
    (`managesArea`, che tiene l'organizzatore nella sua associazione),
    altrimenti `AuthorizationException`;
  - in una transazione raccoglie gli assegnati dei turni futuri, tranne
    l'attore, e cancella i turni (le iscrizioni vanno con il turno, in
    cascata);
  - dopo il commit manda gli avvisi. Un turno passato è storia e se ne va
    senza avvisi.
- **I tre ingressi** chiamano l'Action e non cancellano più da soli:
  `ManagerShiftController::destroy` (`DELETE /me/shifts/{shift}`),
  `ShiftController::destroyDay` e `ShiftController::destroy`. I Gate delle
  rotte restano dove erano.

*Test invertiti* (in `ShiftDeletionTest`, per organizzatore e responsabile)
- `test_bug_adr002_deleting_a_day_notifies_nobody` →
  `test_deleting_a_day_tells_who_was_assigned`.
- `test_bug_adr002_deleting_a_shift_notifies_nobody` →
  `test_deleting_a_shift_tells_who_was_assigned`.

*Test nuovi*
- `ShiftDeletionTest`:
  - `test_the_organizers_route_tells_who_was_assigned_too`: anche da
    `/manage/shifts`;
  - `test_only_the_others_assigned_hear_it`: non chi annulla, non chi si era
    solo offerto;
  - `test_a_day_tells_each_shifts_people`: ciascuno riceve l'avviso del suo
    turno;
  - `test_the_notice_survives_the_shift`: l'avviso serializzato come in coda
    si riapre e si compone anche senza il turno;
  - `test_only_who_runs_the_area_may_cancel`: l'Action rifiuta chi non
    gestisce l'area, e il turno resta.
- `ChannelsTest` (8 casi) e `RenderingTest` (1 riga) includono
  `ShiftCancelled` tra le notifiche personali.
- Resta verde `test_deleting_a_past_day_never_notifies`.

*Verifiche.* 11 mutazioni:
- uccise:
  - ciascuno dei tre ingressi che cancella da solo, senza l'Action;
  - avvisi anche per i turni passati, o per chi si era solo offerto, o per
    chi annulla;
  - l'Action senza controllo d'ingresso;
  - l'edizione sbagliata nel testo;
  - la notifica che si porta dietro il turno (`public ?Shift $shift`
    dichiarata e valorizzata): la coda non la riapre più
    (`ModelNotFoundException`).
- sopravvissute, equivalenti: la stessa proprietà dichiarata ma lasciata
  vuota, e il turno attaccato come proprietà dinamica. Nel primo caso non
  c'è nessun turno da riaprire; nel secondo PHP serializza il modello intero
  e la notifica si compone con il testo, come prima. Nessuna delle due
  cambia ciò che arriva al volontario.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `87f6761` sono verdi tutti e 5 i job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione. Gli avvisi
  partono dalla coda, che in produzione deve girare (lo fa già per le altre
  notifiche).

*Deviazioni dal piano*
1. **La notifica porta testo, non il turno.** Il piano non lo diceva; con il
   turno dentro, la coda falliva su un modello cancellato e l'avviso non
   arrivava mai. L'ha mostrato la mutazione uccisa.
2. **Non si avvisa chi annulla**, anche se è assegnato a quel turno: sa già
   che il turno non c'è più.
3. **Il controllo d'ingresso è `managesArea`**, che copre anche il tenant:
   un controllo separato sul tenant sarebbe stato ridondante.

**Il piano originale**

- *Cosa:* nuova notifica `ShiftCancelled` per gli assegnati a turni futuri,
  emessa da un'unica Action usata da:
  - `ManagerShiftController::destroy` (`DELETE /me/shifts/{shift}`);
  - `ShiftController::destroyDay`;
  - `ShiftController::destroy`, finché esiste.
- *Test:* si invertono i bug di `ShiftDeletionTest`;
  `test_deleting_a_past_day_never_notifies` resta verde; `ChannelsTest` e
  `RenderingTest` includono la nuova notifica.

**1.8 — Ora locale nei timestampTz ✔ fatto (5/12/2026)** · D36 · Dipende
da: 0.1 · Decisione: D36 · Stima: 0,5 giorni

**Esito.** Su PostgreSQL gli orari letti dal database hanno il fuso dell'app,
come su SQLite. Le 19:00 di un turno restano le 19:00 di Roma, non più le
19:00 UTC, quindi i confronti in PHP con `now()` tornano giusti. La suite
passa da 1270 a 1281 test; Vitest resta a 88. Nessuna migrazione.

*Codice*
- **`App\Casts\LocalDateTime`**, nuovo:
  - in lettura tiene l'ora e ci mette il fuso dell'app
    (`shiftTimezone(config('app.timezone'))`). Su SQLite il valore non ha
    offset e non cambia nulla;
  - in scrittura converte l'istante nell'ora locale e lo scrive nel formato
    di prima (`getDateFormat()`, senza offset);
  - come il cast `datetime`, ogni lettura è un oggetto nuovo
    (`withoutObjectCaching`).
- **Il cast è su tutte e 9 le colonne timestampTz:** `shifts.starts_at` e
  `ends_at`; `shift_signups.assigned_at`, `substitution_requested_at` e
  `reminded_at`; `magic_links.expires_at` e `last_used_at`;
  `people.link_requested_at`; `order_items.ready_at`.
- **`ShiftSchedule`** (step 1.2) non reinterpreta più l'ora da sé: lo fa il
  cast.
- **Cosa cambiava su PostgreSQL**, e ora è corretto: un link magico durava
  una o due ore oltre la scadenza; «si è liberato un posto» partiva per un
  turno già iniziato; annullare un turno già iniziato avvisava gli assegnati
  (step 1.7).
- **Il frontend non cambia:** legge data e ora dalla stringa ISO. Nelle
  props l'offset passa da `+00:00` a `+02:00`, ma l'ora scritta resta la
  stessa.

*Test invertiti*
- `TimezoneConventionTest::test_bug_d36_is_past_is_shifted_on_pgsql` →
  `test_is_past_follows_the_wall_clock`: alle 18:59 il turno delle 19:00
  non è passato, alle 20:00 sì, su entrambi i motori.

*Test nuovi*
- `TimezoneConventionTest`:
  - `test_a_shift_reads_back_in_the_apps_timezone`: `Europe/Rome`,
    `2027-06-12T19:00:00+02:00`;
  - `test_an_instant_elsewhere_is_stored_as_local_time`: le 17:00 UTC sono
    scritte come 19:00;
  - `test_changing_a_time_read_leaves_the_shift_alone`;
  - `test_an_empty_time_stays_empty`;
  - `test_every_timestamptz_column_is_read_as_local_time`: le colonne
    elencate hanno il cast. Su PostgreSQL l'elenco è confrontato con
    `information_schema`, quindi una colonna nuova senza cast fa fallire il
    test.
- `SeatFreedRecipientsTest::test_a_shift_of_19_frees_a_seat_until_19`, con
  il turno riletto dal db: alle 18:59 parte l'annuncio, alle 19:30 no.
- `MagicLinkTest::test_a_link_expires_at_its_hour`: il link che scade alle
  19:00 apre alle 18:59 ed è rifiutato alle 19:30.
- `ShiftDeletionTest::test_a_shift_under_way_goes_quietly`: un turno delle
  18:00 annullato alle 17:59 avvisa, alle 19:00 no.
- Senza il cast, su PostgreSQL falliscono 7 casi: i quattro «dopo l'ora»,
  compreso il test invertito, e tre test nuovi di `TimezoneConventionTest`.
  I casi «prima dell'ora» passano già, e servono da controllo.

*Verifiche.* 10 mutazioni, tutte uccise (su PostgreSQL, dove serve):
- la lettura senza reinterpretazione, o che converte invece di
  reinterpretare;
- la scrittura senza conversione, o che reinterpreta invece di convertire;
- l'istanza in cache;
- `null` letto o scritto come «adesso»;
- `expires_at` riportato al cast `datetime`, anche su SQLite;
- una colonna nuova senza cast e fuori dall'elenco;
- `starts_at` riportato al cast `datetime`.

*Completato quando*
- **Test verdi in CI e test bug invertiti nello stesso commit: fatto.** Sul
  commit `9b35867` sono verdi tutti e 5 i job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione dei dati: la
  produzione è vuota (S.1) e i valori sono già scritti come ora locale.

*Deviazioni dal piano*
1. **In scrittura il cast converte nell'ora locale.** Il piano diceva di
   conservare il formato attuale, e il formato è conservato. Ma un istante
   in un altro fuso, scritto così com'è e riletto come ora locale, si
   sarebbe spostato di una o due ore. Il codice di oggi passa solo orari
   locali, quindi per loro non cambia nulla.
2. **Una guardia sulle colonne:** il test confronta l'elenco con il catalogo
   di PostgreSQL. Il piano non la prevedeva.
3. **Un test in più su `ShiftDeletionTest`**, per la regola «turno passato,
   nessun avviso» dello step 1.7, che su PostgreSQL sbagliava di un'ora o
   due.

**Il piano originale**

- *Cosa:*
  - un cast comune per i timestampTz (`shifts.starts_at`/`ends_at`,
    `magic_links.expires_at`, `assigned_at`, `ready_at`…), che in lettura fa
    `Carbon::parse($v)->shiftTimezone(config('app.timezone'))` e in scrittura
    conserva il formato attuale;
  - nessuna migrazione dei dati.
- *Test:*
  - si inverte `test_bug_d36_is_past_is_shifted_on_pgsql`;
  - `SeatFreedNotifier` alle 19:30 su un turno delle 19:00 non annuncia nulla;
  - scadenza di un magic link a cavallo dell'ora.

**1.9 — Responsabili con password ✔ fatto (5/12/2026)** · D26 · Dipende
da: 0.4, S.2b · Decisione: D26 · Stima: 0,5 giorni

**Esito.** Un responsabile si nomina solo con l'email, e alla nomina
l'organizzatore riceve il link per attivare il suo account. Chi ha un account
non riceve più link magici: né dall'organizzatore, né da `/recover`, né da un
link rimasto in sospeso. La suite passa da 1281 a 1313 test e Vitest da 88 a
101. Nessuna migrazione.

*Codice*
- **`Person::getsMagicLinks()`.** Vero solo per il volontario semplice;
  falso con una password, con la spunta da organizzatore o con un ruolo da
  responsabile. Usa i ruoli già caricati quando ci sono, come nel roster.
- **`App\Actions\InviteToAccount`**, nuova. È l'unico modo di invitare a un
  account (D23, due ingressi):
  - controllo d'ingresso: un organizzatore della stessa associazione;
  - salva l'email se arriva, e la richiede;
  - rifiuta l'email che è già di un altro account;
  - crea il token per la password (7 giorni) e restituisce l'URL.

  La usano `PersonController::accountInvite`, che ora delega a lei, e la
  nomina.
- **`AreaManagerController::store`:**
  - l'email è obbligatoria per una persona nuova o per chi non ne ha una.
    L'email di chi ne ha già una resta, e quella mandata con la richiesta
    viene ignorata;
  - persona, ruolo e invito nascono in una sola transazione: un'email già di
    un altro account non lascia indietro né la persona né il ruolo;
  - chi non ha ancora una password riceve l'invito (`flash.accountInvite`);
    chi ce l'ha non riceve niente.
- **`PersonController::magicLink`** rifiuta chi ha un account con un errore
  di dominio, che indica «Invita account».
- **`/v/{token}` e lo switch** rifiutano il link di chi ha un account. La
  pagina «Link non valido» ha il motivo `account`, che porta al login.
- **`/recover`.** A chi ha un account non manda link:
  - chi ha una password riceve `SignInWithPassword`, un'email che porta al
    login e ricorda il link per scegliere una password nuova;
  - il responsabile invitato che non ha ancora scelto la password viene
    segnalato all'organizzatore (`link_requested_at`), che gli rimanda
    l'invito;
  - la risposta resta neutra.
- **`people:managers-without-email`**, comando nuovo: elenca associazione,
  persona, telefono e aree dei responsabili senza email.
- **Il roster** ha `getsLinks`. Le props della pagina Aree dicono chi ha
  un'email (`hasEmail`), ma non l'indirizzo.
- **Frontend:**
  - `PersonPicker` ha `withEmail`: il modulo «nuova persona» chiede l'email,
    e la scelta di una persona senza email la chiede prima di associarla;
  - nella pagina Aree l'errore compare sotto l'area, e il dialog
    dell'invito si apre dopo la nomina;
  - `AccountInviteDialog` è estratto da Volontari e usato da tutte e due le
    pagine. Il testo diceva «scade tra un'ora», ma il link vale sette
    giorni;
  - in Volontari chi ha un account non ha il pulsante del link. Il suo stato
    è «Attivo», oppure «Account da attivare» se manca la password.

*Test invertiti.* Nessun test `bug_` era legato a questo step.

*Test nuovi*
- `ManageAreaManagersTest`:
  - `test_naming_a_manager_hands_over_the_account_invite`;
  - `test_a_new_manager_without_an_email_is_refused`: nessuna persona,
    nessun ruolo;
  - `test_a_known_person_without_an_email_needs_one`: rifiutata, poi
    nominata con l'email;
  - `test_a_known_email_is_kept`;
  - `test_someone_with_a_password_gets_no_invite`;
  - `test_an_email_of_another_account_leaves_nothing_behind`;
  - `test_the_invite_leads_to_a_password_and_the_login`: dalla nomina al
    login con la password scelta;
  - `test_the_areas_page_tells_who_has_an_email`.

  I test di nomina che c'erano mandano ora l'email.
- `AccountAccessTest` (nuovo), per un responsabile, un organizzatore e un
  volontario con password:
  - `test_the_organizer_cannot_make_a_link_for_an_account`;
  - `test_a_link_from_before_no_longer_opens`, anche dallo switch;
  - `test_a_plain_volunteer_still_gets_a_link`;
  - `test_recovery_tells_an_account_to_use_its_password`;
  - `test_recovery_flags_a_manager_who_has_not_set_a_password`;
  - `test_the_roster_offers_no_link_to_an_account`;
  - `test_only_an_organizer_of_the_association_may_invite` e
    `test_an_account_needs_an_email`, sull'Action.
- `ManagersWithoutEmailCommandTest` (2 test): esclude chi ha l'email, le
  persone cancellate e i volontari.
- `ContactUniquenessTest`: la nomina con l'email entra nella tabella degli
  ingressi, come ingresso che dà un account.
- `ChannelsTest` e `RenderingTest` includono `SignInWithPassword`.
- Resta verde `ManagerPowersTest::test_a_manager_can_add_a_volunteer_and_gets_their_link`.
- Vitest: `PersonPicker.test.ts` (4), `Areas.test.ts` (4) e
  `LinkInvalid.test.ts` (2), nuovi; un caso in `PeopleRoster.test.ts` e due
  in `People/Index.test.ts`.
- Sul codice di prima falliscono 15 dei 23 casi che allora avevano
  `AccountAccessTest` e `ManageAreaManagersTest`. Gli altri sono i test di
  prima e i controlli che devono restare veri.

*Verifiche.* 31 mutazioni, tutte uccise; una solo dopo un test aggiunto:
- `getsMagicLinks` che ignora la password, la spunta da organizzatore, i
  ruoli o i ruoli già caricati;
- la generazione, il consumo e lo switch senza il controllo;
- il recupero: con i link agli account, che segnala chi ha una password,
  che manda l'email a chi non l'ha ancora scelta;
- la nomina: senza l'email, fuori dalla transazione, con l'invito anche a
  chi ha una password, senza mai l'invito, con l'email della richiesta al
  posto di quella nota;
- l'Action: senza il controllo sull'account, senza il controllo d'ingresso,
  senza l'email;
- il comando che elenca tutti o anche i volontari;
- il roster che offre sempre il link;
- `hasEmail` sempre vero nelle props di Aree: sopravvissuta, uccisa da
  `test_the_areas_page_tells_who_has_an_email`;
- frontend: il pulsante del link per tutti; lo stato senza il ramo degli
  account; il picker senza la richiesta dell'email, che crea senza email o
  la perde; la pagina Aree senza `with-email`, che perde l'email o mostra
  l'errore su ogni area; la pagina del link che manda gli account al
  recupero.

*Completato quando*
- **Test verdi in CI: fatto.** Sul commit `8932aca` sono verdi tutti e 5 i
  job.
- **Deploy e `/up`: da fare (maintainer).** Nessuna migrazione.
- **`people:managers-without-email` in produzione: da fare (maintainer).**
  La produzione è vuota (S.1), quindi non dovrebbe elencare nessuno.

*Deviazioni dal piano*
1. **Il consumo rifiuta i link degli account.** Il piano chiudeva la
   generazione e il recupero. Un volontario nominato responsabile aveva però
   ancora il suo link in sospeso, valido sette giorni.
2. **Il responsabile invitato, senza password, non viene mandato a
   «password dimenticata»**, che raggiunge solo chi ha già una password
   (S.2b). La sua richiesta va all'organizzatore, come per chi ha solo il
   telefono.
3. **`ManagerPeopleController` resta com'è.** Crea solo persone nuove, senza
   password né ruolo: il link lo ricevono sempre.
4. **L'invito è un'Action**, `InviteToAccount`, perché gli ingressi sono
   due (D23).
5. **L'email di `SignInWithPassword` porta al login, non direttamente a
   «password dimenticata».** Il link per sceglierne una nuova è nella pagina
   di accesso, che però è ancora in inglese.
6. **Corretto il testo del dialog dell'invito:** «un'ora» → «sette giorni».
7. **Le sessioni di chi viene nominato restano aperte.** Si chiudono i link
   magici, non i dispositivi già entrati.

**Il piano originale**

- *Cosa:*
  - nominare un responsabile (`AreaManagerController::store`, anche con
    persona nuova) richiede l'email e genera l'invito account;
  - `PersonController::magicLink` e `ManagerPeopleController` non generano
    link magici per chi ha una password o un ruolo da responsabile o
    organizzatore;
  - un comando elenca i responsabili attuali senza email, da sistemare a mano
    con l'organizzatore;
  - **anche il recupero** (`RecoveryController`, `/recover`) non manda link
    magici a chi ha una password o un ruolo, ma lo rimanda al login e a
    "password dimenticata". Lacuna trovata dallo step D: oggi il recupero
    manda un link magico a chiunque abbia quell'email o quel telefono.
  - **Deciso con S.2b (3/12/2026):** "password dimenticata" raggiunge solo
    chi ha già una password. Un volontario non può darsi una password da
    solo: un account nasce solo da un invito.
- *Test:* nominare un responsabile senza email → errore di validazione; il
  link magico per un responsabile → rifiutato, anche da `/recover`; un
  volontario semplice lo riceve ancora; l'invito porta a scegliere la
  password e poi al login.

### 2 — Rilascio affidabile

**2.1 — Runtime PHP 8.4 ✔ fatto (5/12/2026)** · ADR-011 · Dipende da:
0.13 · Decisione: D37 · Stima: 0,5 giorni

**Esito.** L'immagine gira su PHP 8.4, come la CI e come chiede
`composer.lock` (symfony 8.1 vuole PHP ≥ 8.4.1). Il platform check di
Composer è di nuovo attivo: su un PHP più vecchio l'app si ferma subito,
con un messaggio chiaro. Prima girava su 8.3, con il controllo spento.
Nessun test PHP o Vitest cambia; lo smoke ha 3 controlli in più.

*Codice*
- **`Dockerfile`:**
  - runtime `dunglas/frankenphp:1-php8.4`;
  - lo stage `vendor` non fa più `composer config platform-check false`.
    `dump-autoload` genera `vendor/composer/platform_check.php`, che
    controlla `PHP_VERSION_ID >= 80401`.
- **`composer.json`:** `"php": "^8.4"` al posto di `^8.2`, il vincolo che il
  lock imponeva già. Nel lock cambiano solo `content-hash` e `platform`:
  nessun pacchetto cambia.
- **`CLAUDE.md`:** «PHP 8.4+».
- **`scripts/smoke/boot.sh`**, prima di avviare lo stack, fa tre
  `docker run --rm --entrypoint …`, senza il riscaldamento delle cache
  dell'entrypoint:
  - PHP è 8.4, come la CI;
  - `vendor/composer/platform_check.php` esiste;
  - `php artisan --version` esce con 0, cioè l'autoload passa il controllo.
    L'immagine non contiene composer: il controllo lo fa l'autoload.

  Il job `image-smoke` li esegue già con `boot.sh`, senza step nuovi.

*Test.* Nessun test PHP o Vitest nuovo: il runtime si prova sull'immagine,
nello smoke.

*Verifiche (in locale)*
- L'immagine vera qui non si costruisce: il proxy blocca `deb.debian.org`,
  come in S.3 e 0.13. Ho simulato lo stage `vendor` in una copia del
  progetto:
  - `composer dump-autoload --no-dev --optimize --no-scripts` genera
    `platform_check.php` con `PHP_VERSION_ID >= 80401`;
  - con il PHP locale, 8.3.6, `php artisan --version` si ferma nel platform
    check (exit 255) e la sonda di versione dà 8.3. È la mutazione «runtime
    8.3»: falliscono due controlli su tre;
  - con `platform-check false` rimesso, `platform_check.php` non c'è più e
    il controllo `test -f` fallisce.
- Shellcheck pulito sugli script eseguibili.
- `composer validate`: il lock è allineato a `composer.json`.

*Completato quando*
- **Lo smoke passa con l'immagine vera.** Sul commit `416af6e` sono verdi
  tutti e 5 i job, compreso `image-smoke` con i 3 controlli nuovi.
- **Deploy e `/up`: da fare (maintainer).** Al prossimo deploy l'immagine
  passa da PHP 8.3 a 8.4. Nessuna migrazione.

*Deviazioni dal piano*
1. **`composer.json` chiede `^8.4`.** Il piano toccava solo l'immagine.
   Con `^8.2` il file prometteva un PHP che il lock non accetta già più.
2. **Anche la versione di PHP è controllata nello smoke**, oltre al file e
   ad artisan: una versione più nuova del lock passerebbe il platform check,
   ma non sarebbe quella della CI.
3. **`--entrypoint` nei `docker run`:** l'entrypoint scalda le cache prima
   del comando. Così il controllo riguarda solo l'autoload.

**Il piano originale**

- *Cosa:* immagine `frankenphp:1-php8.4`; togliere
  `composer config platform-check false`.
- *Test:* nello smoke, `docker run --rm <img> test -f
  vendor/composer/platform_check.php` e `docker run --rm <img> php artisan
  --version` esce con 0. L'immagine runtime non contiene composer: il
  controllo si fa con l'autoload stesso.

**2.2a — Immagine pubblicata in CI ✔ fatto (6/12/2026)** · ADR-011 ·
Dipende da: 2.1 · Decisione: D37 · Stima: 0,5 giorni

**Esito.** Dopo ogni push con lint, test e smoke verdi, la CI pubblica
`ghcr.io/antoniomuzzolini/sagra:<sha>` (sha completo, amd64). È l'immagine
stessa che lo smoke ha provato, non una ricostruzione. Compose non costruisce
più niente: usa l'immagine scelta da `SAGRA_TAG` nel `.env`. Senza
`SAGRA_TAG`, Compose si rifiuta di partire. Sul server non gira più nessuna
build, e il self-hosting usa la stessa immagine. Test PHP: 6 nuovi (1319 in
tutto).

**Il primo push è stato rifiutato, il secondo no.**
- **`01b13a7`:** lint, test e smoke verdi. `publish` ha caricato l'immagine
  e verificato sha e amd64, poi GHCR ha risposto `denied`: `:01b13a7…` non
  esiste;
- **`63132c9`**, il commit dopo, che cambia solo la roadmap: tutti e 6 i job
  verdi, e `:63132c9…` è su GHCR.

La causa del primo rifiuto non è accertata. Subito dopo, il pacchetto
risultava già esistente, pubblico e senza tag, e il codice non è cambiato
tra i due tentativi. Se si ripresenta: Package settings → Manage Actions
access → `antoniomuzzolini/sagra` con ruolo Write.

*Codice*
- **Un solo workflow, `.github/workflows/ci.yml`** (era `tests.yml`). Il job
  `quality` arriva da `lint.yml`, che non c'è più: `needs:` vede solo i job
  dello stesso file, e il lint deve fermare la pubblicazione. I nomi dei job
  non cambiano.
- **`image-smoke`:**
  - la build mette le label OCI `source`, che collega il pacchetto al
    repository su GHCR, e `revision`, lo sha;
  - dopo l'ultimo script di smoke, e solo sui push, `docker save` e upload
    dell'immagine come artifact (`image`, tenuto 1 giorno).
- **Nuovo job `publish`:**
  - `needs: [quality, backend, frontend, image-smoke]` e
    `if: github.event_name == 'push'`. Senza funzioni di stato, `if:`
    sottintende `success()`: basta un job rosso o annullato e `publish` non
    parte;
  - è l'unico job con `packages: write`, e non esegue codice del progetto:
    niente checkout e niente build;
  - carica l'artifact e controlla che la label `revision` sia lo sha del
    commit e l'architettura amd64;
  - fa login a GHCR con `GITHUB_TOKEN`, poi il push di `:<sha>`. Infine
    `docker buildx imagetools inspect` verifica che il registry ce l'abbia.
    Il riferimento finisce nel summary della run;
  - **su `main` sposta anche `:main`**, ma solo se lo sha è ancora la testa
    di `main`: una run più lenta di un commit vecchio non lo riporta
    indietro.
- **`docker-compose.yml`:**
  - niente più `build: .`. App, worker e scheduler usano
    `${SAGRA_IMAGE:-ghcr.io/antoniomuzzolini/sagra}:${SAGRA_TAG:?…}`, scritto
    una volta sola in un'ancora YAML (`x-app-image`);
  - senza `SAGRA_TAG`, ogni comando `docker compose` si ferma con «set
    SAGRA_TAG in .env, see DEPLOY.md».
- **`.env.docker.example`:** `SAGRA_TAG=main`, con il commento su quando
  fissare uno sha, e `SAGRA_IMAGE` per un'immagine costruita in locale.
- **`scripts/deploy.sh` e `deploy.ps1`:**
  - senza `build:`, `up -d --build` non avrebbe più distribuito niente.
    Adesso: `git pull`, poi `docker compose pull app worker scheduler`, poi
    `up -d`;
  - `db` e `backup` non vengono aggiornati da soli;
  - è sparita l'uscita anticipata «Up to date»: con `main` l'immagine può
    arrivare minuti dopo il commit, che il controllo su git avrebbe già
    visto.
- **`DEPLOY.md`:**
  - sezione nuova «Which image (`SAGRA_TAG`)»: sha per la produzione, `main`
    per il self-hosting, come trovare gli sha verdi, l'immagine solo amd64,
    come provare un'immagine costruita in locale;
  - primo deploy, aggiornamento (con il ritorno indietro: lo sha
    precedente), tunnel e spostamento degli allegati senza `--build`;
  - «Auto-deploy on push» diventa «Automatic updates». Avverte che con
    `main` anche le migrazioni arrivano da sole, e che nei giorni
    dell'evento conviene fissare uno sha;
  - Raspberry Pi: l'immagine pubblicata è solo amd64, su ARM si costruisce
    in locale.
- **`CLAUDE.md`** e **`docs/dominio-e-decisioni.md`** (nota su D37); commento
  di `scripts/smoke/lib.sh`.

*Test nuovi.* `tests/Unit/ReleaseGateTest.php` legge `ci.yml` e
`docker-compose.yml` con symfony/yaml:
- `publish` aspetta tutti gli altri job: un controllo aggiunto in futuro
  deve entrare nei suoi `needs`;
- la sua condizione è esattamente `github.event_name == 'push'`;
- nessun job e nessuno step ha `continue-on-error`, che farebbe sembrare
  verde un fallimento;
- solo `publish` scrive pacchetti, e non fa checkout né build;
- l'upload è l'ultimo step di `image-smoke`, dopo build e smoke;
- nessun servizio Compose ha `build`, e app, worker e scheduler usano
  l'immagine pubblicata con `SAGRA_TAG` obbligatorio.

*Verifiche (in locale)*
- **Mutazioni: 16 su 16 uccise**:
  - in `publish`: senza `quality`, senza `image-smoke`, `always()`, anche
    sulle pull request, una ricostruzione al posto di `docker tag`, un
    checkout;
  - un job nuovo fuori da `needs`;
  - `continue-on-error` su uno step dello smoke e sul job backend;
  - `packages: write` sullo smoke o su tutto il workflow;
  - lo smoke senza backup-restore, o con l'upload che non è più l'ultimo
    step;
  - in Compose: `build: .` sull'app, il worker su un'immagine locale,
    `SAGRA_TAG` facoltativo.
- **`docker compose config`** con l'env d'esempio: tre servizi su
  `ghcr.io/antoniomuzzolini/sagra:main`, nessun `build`. Senza `SAGRA_TAG`
  si ferma con il messaggio. Con `SAGRA_IMAGE=sagra` e `SAGRA_TAG=dev` usa
  `sagra:dev`. Con l'override dello smoke usa `sagra:smoke`.
- Shellcheck pulito sugli script.
- Le suite: SQLite e PostgreSQL 1319 test, concorrenza 5, Vitest 101; Pint,
  ESLint e Prettier puliti.

*Completato quando*
- **`:<sha>` esiste solo per i commit verdi:**
  - è garantito da `needs` e dalla condizione di `publish`, che il test
    tiene fermi;
  - **sul registry**, con richieste anonime: `:63132c9…` c'è, con un
    manifest amd64 (più quello di attestazione che Docker aggiunge da sé),
    e si scarica senza login, quindi è pubblico come vuole D37.
    `:01b13a7…` non c'è, perché il suo push è stato rifiutato;
  - **sul commit `682872e`**, l'ultimo dello step, sono verdi tutti e 6 i
    job, e anche `:682872e…` è su GHCR. Il 2.2b l'ha scaricata e usata come
    base per le sue prove in locale;
  - una prova con un commit rosso non l'ho fatta: avrebbe richiesto un
    push rosso sul branch.
- **Da fare (maintainer):**
  - `:main` esiste dal primo commit verde su `main` che contiene questo
    step;
  - il primo deploy con l'immagine pubblicata: aggiungere `SAGRA_TAG` al
    `.env` di produzione (lo sha di un commit verde), poi `docker compose up
    -d` e `/up`. Nessuna migrazione.

*Deviazioni dal piano*
1. **`lint.yml` confluisce in `ci.yml`.** Il piano non lo diceva, ma con due
   workflow `publish` non può aspettare il lint.
2. **Anche `:main`, oltre a `:<sha>`.** Senza un tag che si muove, chi fa
   self-hosting dovrebbe cercarsi lo sha di ogni aggiornamento. In
   produzione resta lo sha fissato (D37, deploy per tag).
3. **`SAGRA_TAG` è obbligatorio.** Così nessuna installazione segue `main`
   senza averlo scelto.
4. **`deploy.sh` e `deploy.ps1` cambiano già qui**, al minimo, perché con
   `--build` avrebbero distribuito sempre la stessa immagine senza dirlo.
   Il 2.2b li riscrive (`deploy.sh <tag>`, rollback).
5. **Un test PHPUnit sul workflow**, che il piano non chiedeva: senza, un
   job aggiunto dopo potrebbe restare fuori dal cancello.
6. **Tre commit invece di uno.** Il secondo ha corretto la roadmap dopo il
   rifiuto di GHCR, il terzo dopo che il push successivo è riuscito. Il
   codice è tutto nel primo.

**Il piano originale**

- *Cosa:*
  - un workflow pubblica `ghcr.io/…:<sha>` solo dopo test, lint e smoke
    verdi;
  - Compose usa `image:` al posto di `build:`;
  - `DEPLOY.md`, compreso il self-hosting senza build locale.
- *Completato quando* esiste un'immagine `:<sha>` solo per i commit con test,
  lint e smoke verdi.

**2.2b — Deploy per tag con rollback ✔ fatto (6/12/2026)** · ADR-011 ·
Dipende da: 2.2a · Decisione: D37 · Stima: 1 giorno

**Esito.** Ogni deploy passa da `scripts/deploy.sh <tag>`. Lo script scarica
l'immagine e migra in un passo separato. Poi avvia la versione nuova e
aspetta che `/up` risponda 200. Se l'app non diventa sana, torna da solo
all'immagine di prima. I container non migrano più all'avvio: un
`docker compose up` senza variabili parte senza toccare lo schema. Worker e
scheduler partono solo con l'app healthy, quindi sparisce il riavvio del
worker trovato nello 0.13. Il rollback è provato in locale con l'immagine
FrankenPHP vera, e lo smoke nuovo gira nel job `image-smoke`. Test PHP: 2
nuovi (1321 in tutto).

*Codice*
- **Immagine:**
  - `docker/Caddyfile` ha un secondo listener, `http://127.0.0.1:8081`, solo
    sulla loopback. Risponde a `/up` in HTTP qualunque sia `SERVER_NAME`:
    con un dominio, la porta 80 risponde 308 verso HTTPS. Dagli altri
    container non si raggiunge;
  - il `Dockerfile` ha un `HEALTHCHECK` nuovo: `curl` su `/up` di quel
    listener, ogni 5 secondi, con 20 di avvio e 3 tentativi. Quello
    dell'immagine base chiedeva solo all'API admin di Caddy, quindi era sano
    anche con l'app rotta;
  - `docker/entrypoint.sh` non migra all'avvio. `RUN_MIGRATIONS=true` resta
    per le prove in locale: era già facoltativo, ma Compose lo accendeva.
- **`docker-compose.yml`:**
  - niente più `RUN_MIGRATIONS: 'true'` sull'app;
  - worker e scheduler hanno `depends_on: app: condition: service_healthy`.
- **`scripts/deploy.sh`, riscritto:**
  1. rifiuta i tag con caratteri fuori da `[A-Za-z0-9_.-]`;
  2. la versione in esecuzione è la label `revision` del container `app`.
     Se è uno sha, lo script ritagga l'immagine con quello sha, così il
     rollback la trova anche se il tag sparisce. Se no, usa `SAGRA_TAG` del
     `.env`;
  3. `pull`. Uno sha già presente non si riscarica. Se il pull fallisce,
     usa la copia locale, se c'è. Altrimenti esce con 1 senza toccare
     niente;
  4. un tag che non è uno sha (`main`) diventa lo sha della sua label
     `revision`. Nel `.env` finisce sempre uno sha, come vuole D37;
  5. migra con `compose run --rm -T app php artisan migrate --force`. Se le
     migrazioni falliscono, esce con 1 e la versione di prima continua a
     girare;
  6. `up -d --wait --wait-timeout 180 app worker scheduler`. Se riesce:
     - scrive `SAGRA_TAG` nel `.env`;
     - avvia gli altri servizi con `up -d`;
     - toglie le immagini del repository, tranne la nuova e quella di prima;
     - esce con 0;
  7. se non riesce, riavvia la versione di prima con lo stesso `--wait`.
     Esce con 1 se torna sana, con 2 se non torna o se prima non girava
     niente.

  Le variabili: `SAGRA_ENV_FILE`, più `COMPOSE_FILE` e `COMPOSE_PROJECT_NAME`
  di Compose, che usa lo smoke.
- **Tolti `scripts/deploy.ps1` e il deploy da cron** (vedi deviazioni).
- **Smoke:**
  - `lib.sh` ha tre funzioni nuove: `deploy`, `migrate` e `set_env`;
  - lo smoke usa la riga `image:` di produzione, con `SAGRA_IMAGE` e
    `SAGRA_TAG` scritti nell'env generato. `compose.smoke.yml` non
    sovrascrive più l'immagine;
  - la pulizia toglie le immagini che lo script ha creato
    (`SMOKE_OWN_IMAGES`);
  - **`boot.sh`:**
    - avvia `db` e `app` e controlla che lo schema sia vuoto, cioè che
      l'avvio non abbia migrato;
    - poi migra e verifica `migrate:status --pending=1` e `/up`;
    - poi avvia worker e scheduler. Il controllo «resta su» diventa «mai
      riavviati»: in esecuzione e 0 riavvii dopo 30 secondi. La `NOTE`
      sparisce;
  - **`backup-restore.sh`** migra in modo esplicito dopo il primo avvio;
  - **`deploy-rollback.sh`, nuovo** (vedi i test). Le immagini hanno un
    registry che non risponde (`localhost:1`): i pull falliscono subito e
    `deploy.sh` usa le copie locali;
  - **`ci.yml`:** step «Deploy by tag, and roll back by itself» dopo
    backup-restore, prima di salvare l'immagine.
- **`DEPLOY.md`:**
  - «Deploying (`scripts/deploy.sh`)» prende il posto di «Updating» e di
    «Automatic updates». Spiega i passi, il rollback e i codici di uscita.
    Dice anche come tornare indietro a mano, e che le migrazioni devono
    essere compatibili all'indietro;
  - il primo deploy si fa con `scripts/deploy.sh main` (o uno sha);
  - **i due restore** migrano in modo esplicito prima di `up -d`, perché un
    backup può essere più vecchio della release;
  - un'immagine costruita in locale si distribuisce con `SAGRA_IMAGE=sagra`
    e `scripts/deploy.sh dev`. Con la label `revision` nella build, viene
    fissato il suo commit come per `main`, e il rollback ha a cosa tornare;
  - il tunnel va in `COMPOSE_PROFILES=tunnel` nel `.env`, così anche
    `deploy.sh` avvia `cloudflared`.
- **`.env.docker.example`, `CLAUDE.md`** (smoke e comando di deploy) e
  **`docs/dominio-e-decisioni.md`** (nota su D37).

*Test nuovi*
- **In `tests/Unit/ReleaseGateTest.php`:**
  - worker e scheduler dipendono da `app` con `service_healthy`;
  - nessun servizio Compose ha `RUN_MIGRATIONS` nell'environment, e
    l'entrypoint migra solo con `RUN_MIGRATIONS=true`;
  - `image-smoke` esegue anche `deploy-rollback.sh`, un'asserzione in un
    test esistente.
- **`scripts/smoke/deploy-rollback.sh`, 27 controlli** su quattro immagini
  derivate da quella sotto test, ognuna con la label `revision` di un commit
  finto:
  - **A sana, su un'installazione nuova:** esce con 0, migra, gira A, il
    `.env` dice A, `/up` 200;
  - **E, un tag che non esiste:** esce con 1, dice che non riesce a
    scaricarlo, gira ancora A;
  - **B, con `/up` rotto:** esce con 1, torna ad A, il `.env` dice ancora
    A, `/up` 200;
  - **D, con una migrazione additiva (una colonna nullable su `sessions`) e
    `/up` rotto:**
    - esce con 1 e la colonna resta;
    - gira A, con `/up` 200;
    - `/login` risponde 200 e scrive la sua riga in `sessions`, sullo schema
      di D;
  - **`main` che punta a C:** esce con 0, il `.env` dice lo sha di C e non
    `main`, gira C, `/up` 200. L'immagine di A resta per il rollback, B, D
    e `main` sono state tolte.

*Verifiche (in locale)*
- **Con l'immagine vera.** L'immagine pubblicata dal 2.2a (`:682872e…`) è
  stata scaricata da GHCR. Per farlo ho creato un ambiente cloud personale,
  «sagra», che lascia passare `pkg-containers.githubusercontent.com`. Sopra
  ci sono Caddyfile, entrypoint e `HEALTHCHECK` di questo step; il codice
  PHP non cambia. Tutti gli smoke sono verdi:
  - `boot.sh` 11 controlli;
  - `storage-persistence.sh` 4;
  - `backup-restore.sh` 22;
  - `deploy-rollback.sh` 27, in circa 3 minuti.
- **Il listener di prova.** Con `SERVER_NAME` impostato a un dominio,
  `http://127.0.0.1/up` risponde 308. La porta 8081 risponde 200 con e senza
  dominio, e non si raggiunge dagli altri container.
- **Mutazioni sugli smoke: 8 su 8 uccise**, ognuna con lo script vero
  sull'immagine vera:
  - in `deploy.sh`:
    - senza il ritorno indietro: esce con 2 invece che con 1;
    - `SAGRA_TAG` scritto prima dell'avvio: dopo B il `.env` non dice più A;
    - senza il passo di migrazione: fallisce `migrate:status`;
    - tolta anche l'immagine di prima: fallisce «kept, for a rollback»;
    - `main` non risolto nel suo sha: il `.env` dice `main`;
  - nell'immagine:
    - l'healthcheck della base, che chiede solo a Caddy: B risulta sano e
      `deploy.sh` esce con 0;
    - il `HEALTHCHECK` senza il listener di prova: `boot.sh` fallisce già
      su `up --wait`;
  - in Compose, `RUN_MIGRATIONS: 'true'` sull'app: `boot.sh` trova 28
    tabelle dopo l'avvio.
- **Mutazioni su `ReleaseGateTest`: 5 su 5 uccise.** Il worker senza
  `depends_on` sull'app, lo scheduler che aspetta solo `service_started`,
  `RUN_MIGRATIONS` di nuovo sull'app, l'entrypoint che migra di default e
  `deploy-rollback.sh` tolto dalla CI.
- Shellcheck pulito sugli script.
- Le suite: SQLite e PostgreSQL 1321 test, concorrenza 5, Vitest 101;
  Pint, ESLint e Prettier puliti.

*Completato quando*
- **`docker compose up` senza variabili non esegue migrazioni.**
  - `boot.sh` lo prova sull'immagine: avvia `db` e `app` e trova 0 tabelle;
  - `ReleaseGateTest` tiene `RUN_MIGRATIONS` fuori da Compose.
- **Il rollback è provato:**
  - in locale, con l'immagine vera, B e D tornano da soli ad A e `/up`
    risponde 200;
  - A gira sullo schema di D e ci scrive;
  - **in CI**, sul commit `8e59368` (annotato dal 2.3, dopo il run), sono
    verdi tutti e 6 i job. `image-smoke` passa 64 controlli sull'immagine
    FrankenPHP costruita lì: `boot.sh` 11, `storage-persistence.sh` 4,
    `backup-restore.sh` 22 e `deploy-rollback.sh` 27, in 3 minuti. B e D
    tornano ad A, come in locale, e `:8e59368…` è su GHCR.
- **Da fare (maintainer):** il primo deploy in produzione con
  `scripts/deploy.sh <sha>`, poi `/up`.

*Deviazioni dal piano*
1. **Un listener di prova sulla loopback e un `HEALTHCHECK` nuovo
   nell'immagine.** Il piano dava per scontato un `/up` da verificare. Ma
   l'healthcheck della base chiedeva solo a Caddy, e con un dominio `/up`
   sulla porta 80 risponde con un redirect.
2. **`/up` si verifica con l'healthcheck, attraverso `up --wait`,** non con
   un `curl` a parte. È la stessa condizione che fa partire worker e
   scheduler.
3. **Tolti `deploy.ps1` e il deploy da cron.**
   - Da cron, un rilascio rotto verrebbe ritentato a ogni giro, con l'app
     giù ogni volta.
   - Un rollback in PowerShell non lo proverebbe nessuno smoke.
   - Su Windows si usa Git Bash o WSL.
4. **Un tag mobile come `main` diventa lo sha della sua label `revision`.**
   Così il `.env` fissa sempre uno sha, e il rollback sa a cosa tornare.
5. **Pulizia delle immagini:** restano la nuova e quella di prima, per un
   rollback a mano.
6. **Più scenari dei due del piano:** il tag inesistente, `/login` che
   scrive sullo schema nuovo e `main` risolto nel suo sha.
7. **Lo smoke usa la riga `image:` di produzione** invece di un override:
   così il test copre anche quella.
8. **Nei restore di `DEPLOY.md` c'è la migrazione esplicita,** perché i
   container non migrano più da soli.

**Il piano originale**

- *Cosa:*
  - `deploy.sh <tag>`: `pull`, poi `run --rm app php artisan migrate --force`
    come passo separato, poi `up -d`, poi verifica di `/up`. Se fallisce,
    rollback automatico al tag precedente;
  - `worker` e `scheduler` dipendono da `app` healthy;
  - migrazioni all'avvio spente di default.
- *Test:* `scripts/smoke/deploy-rollback.sh` nel job `image-smoke`. Con un tag
  A sano e un tag B con `/up` rotto, `deploy.sh B` torna da solo ad A e `/up`
  risponde 200. Un tag con una migrazione additiva lascia l'app N-1 a 200 sullo
  schema N.
- *Completato quando:* `docker compose up` senza variabili non esegue
  migrazioni, e il rollback è stato provato.

**2.3 — Freeze calcolato ✔ fatto (6/12/2026)** · ADR-011 · Dipende da:
2.2b · Decisione: D37 · Stima: 0,5 giorni

**Esito.** `scripts/deploy.sh` non distribuisce niente mentre
un'associazione è in servizio, né il giorno prima o dopo. Lo decide
`php artisan deploy:allowed`, che fallisce se una qualunque associazione ha
una fase di servizio che tocca l'intervallo da ieri a domani. Per un hotfix
c'è `--force`: il controllo gira lo stesso e lascia traccia nel log, poi il
deploy va avanti. Ogni deploy finisce con uno smoke: oltre a `/up`, anche
`/login` deve rispondere 200, altrimenti lo script torna da solo
all'immagine di prima. Test PHP: 10 nuovi (1331 in tutto).

*Codice*
- **`App\Console\Commands\CheckDeployAllowed`**, il comando
  `deploy:allowed`:
  - cerca le fasi di tipo `service` con `starts_on` fino a domani e
    `ends_on` da ieri in poi, in tutte le associazioni. Un'installazione le
    serve tutte, quindi ne basta una in servizio per bloccare;
  - ieri e domani sono date nel fuso dell'app (`Europe/Rome`): il giorno
    cambia a mezzanotte di Roma;
  - le date vanno alla query come date, non come stringhe: su SQLite una
    colonna `date` contiene anche l'ora, e `2027-06-11 00:00:00` viene dopo
    `2027-06-11`;
  - se trova fasi esce con 1 ed elenca associazione, evento e date. Se no,
    esce con 0 e dice quale intervallo ha controllato;
  - un database senza la tabella `phases` permette il deploy: è quello del
    primo deploy, che controlla prima di migrare.
- **`scripts/deploy.sh [--force] <tag>`:**
  - il controllo gira dopo il pull e prima delle migrazioni, con
    `compose run` sull'immagine nuova: decide il codice che si sta per
    distribuire, quando ancora non è cambiato niente;
  - se rifiuta, lo script esce con 1 («nothing changed») e suggerisce lo
    stesso comando con `--force`;
  - con `--force` il controllo gira lo stesso, la sua risposta resta nel
    log, e il deploy prosegue;
  - lo smoke dopo l'avvio è un `curl` di `/login` sul listener di prova,
    dentro il container `app`. Se la risposta non è 200, il deploy conta
    come «non sano»: si torna all'immagine di prima, come per `/up`.
- **`deploy-rollback.sh`:** due scenari nuovi e uno cambiato (vedi i test).
  Ho corretto anche il controllo «the other images are gone»: con
  `! docker image inspect a b c`, bastava che ne mancasse una.
- **`DEPLOY.md`:** il freeze, come vedere a che punto si è
  (`deploy:allowed`), l'hotfix con `--force` e lo smoke nei passi del
  deploy. Aggiornati anche **`CLAUDE.md`** e la nota su D37.

*Test nuovi*
- **`tests/Feature/Release/DeployAllowedCommandTest.php`**, 10 test. Nei
  test oggi è giovedì 10 giugno 2027:
  - nessuna fase: permesso, e il messaggio dice l'intervallo;
  - una fase di servizio oggi: bloccato, con associazione, evento e date in
    tabella;
  - una che inizia domani, o che è finita ieri: bloccato;
  - una che inizia dopodomani, o che è finita l'altroieri: permesso;
  - preparazione e smontaggio oggi: permesso;
  - due associazioni, una in servizio oggi e l'altra a luglio: bloccato, e
    la tabella nomina solo quella in servizio;
  - con una fase dall'11: alle 23:30 del 9 giugno permesso, alle 00:30 del
    10 bloccato. A quell'ora, in UTC, è ancora il 9;
  - senza la tabella `phases`: permesso.
- **`deploy-rollback.sh`, 38 controlli** (erano 27):
  - **F, un'immagine senza `public/build/manifest.json`:** `/up` risponde
    200 e `/login` 500. Lo script esce con 1, dice che `/login` non
    risponde e torna ad A, dove `/login` risponde 200;
  - **`main` durante una fase di servizio**, inserita nel database da oggi
    a dopodomani: esce con 1, nomina l'evento, non migra, gira ancora A e il
    `.env` dice A;
  - **`main` con `--force`:** esce con 0 e dice che è andato oltre il
    freeze. Poi va come prima: fissato a C, gira C, A tenuta e le altre
    tolte.

*Verifiche (in locale)*
- **L'immagine.** Qui la build vera non si fa: nel container di build
  Composer non si fida della CA del proxy. L'immagine di prova è quella del
  2.2b (`:682872e…`, più Caddyfile, entrypoint e `HEALTHCHECK`), con in più
  il comando nuovo. `deploy-rollback.sh` passa tutti i 38 controlli.
- **Lo smoke con un dominio:** con `APP_DOMAIN` impostato, `/login` sul
  listener di prova risponde 200, mentre la porta 80 risponde 308.
- **Mutazioni sul comando: 10 su 10 uccise su SQLite**:
  - gli estremi dell'intervallo esclusi, o allargati di un giorno da una
    parte o dall'altra;
  - ogni tipo di fase;
  - le date in UTC;
  - senza il controllo sullo schema;
  - le date passate come stringhe;
  - esce con 0 anche quando blocca;
  - guarda una sola associazione.

  Su PostgreSQL sono 9 su 10: lì le date passate come stringhe funzionano,
  perché PostgreSQL le confronta come date. La CI gira su entrambi.
- **Mutazioni su `deploy.sh`: 4 su 4 uccise**, con `deploy-rollback.sh`
  sull'immagine di prova:
  - senza il controllo: il deploy durante la fase di servizio esce con 0;
  - il controllo dopo le migrazioni: fallisce «it migrated nothing»;
  - `--force` ignorato: il deploy forzato esce con 1;
  - senza lo smoke: F risulta sano ed esce con 0.
- Shellcheck pulito.
- Le suite: SQLite e PostgreSQL 1331 test, concorrenza 5, Vitest 101;
  Pint, ESLint e Prettier puliti.

*Completato quando*
- **Il comando ha i suoi test, con fase di servizio sì e no:** verdi su
  SQLite e PostgreSQL, in locale e in CI.
- **`deploy.sh` lo chiama**, con `--force` documentato in `DEPLOY.md` e lo
  smoke dopo l'avvio. Lo prova `deploy-rollback.sh`, in locale e in CI.
- **In CI**, sul commit `5eb8287` (annotato dal 5.1, dopo il run), sono
  verdi tutti e 6 i job. `image-smoke` passa 75 controlli sull'immagine
  costruita lì: `boot.sh` 11, `storage-persistence.sh` 4,
  `backup-restore.sh` 22 e `deploy-rollback.sh` 38, in 4 minuti. F torna ad
  A, il deploy durante la fase di servizio è rifiutato e `--force` passa.
  `:5eb8287…` è su GHCR.
- **Da fare (maintainer):** il deploy in produzione, poi `/up`.

*Deviazioni dal piano*
1. **Lo smoke gira a ogni deploy**, non solo dopo un `--force`, e se
   fallisce si torna indietro. Il percorso è uno solo, e una release con
   `/up` sano ma le pagine rotte (per esempio senza asset) non resta in
   produzione.
2. **Il controllo usa l'immagine nuova, non quella in esecuzione.** Decide
   il codice che si distribuisce, e funziona anche al primo deploy, quando
   non gira niente. Di conseguenza, per tornare a mano a un'immagine di
   prima del 2.3, che non ha il comando, serve `--force`.
3. **Un database senza schema permette il deploy:** senza questo, il primo
   deploy si fermerebbe sulla tabella mancante.
4. **I test sono feature e non unit,** perché il comando legge il
   database. Stanno in una cartella nuova, `tests/Feature/Release`.
5. **Corretto un controllo del 2.2b** in `deploy-rollback.sh`: quello sulle
   immagini tolte.

**Il piano originale**

- *Cosa:*
  - comando `deploy:allowed`, che fallisce se un tenant ha una fase di
    servizio tra ieri e domani;
  - `deploy.sh` lo chiama, con un `--force` documentato per gli hotfix,
    seguito da uno smoke.
- *Test:* unit test del comando, con fase di servizio sì e no.

### 3 — Osservabilità minima (prima di T2)

**3.1 — Errori e salute dei processi ✔ fatto (8/12/2026)** · Dipende da:
2.2b · Stima: 1,5 giorni

**Esito.** Ogni errore che l'app registra arriva anche per mail a un
indirizzo tecnico, al massimo una volta l'ora per lo stesso errore.
Scheduler e worker battono ogni minuto. `/health`, protetto da token, lo
dice a un monitor esterno: 503 se uno dei due tace da più di 5 minuti.
`fieste:test-alert` prova la catena della mail. I log dei container
ruotano. Test PHP: 19 nuovi (1399 in tutto). Lo smoke dell'immagine
verifica i battiti dal vivo.

*Scelta: la mail, non GlitchTip o Sentry.* Il piano lasciava la scelta. La
mail non aggiunge servizi da far girare sul server di casa, né un
sub-responsabile: i messaggi d'errore possono contenere dati personali, e
Sentry entrerebbe nell'elenco dello step 8. GlitchTip resta possibile più
avanti.

*Codice*
- **`App\Support\ExceptionAlerts`**, agganciato al gestore delle eccezioni
  in `bootstrap/app.php`. Ogni errore che Laravel registra (quindi non i
  404, le validazioni, gli errori di dominio) va anche per mail a
  `ALERT_EMAIL`.
  - **Throttle:** uno stesso errore, cioè stessa classe, file e riga, va
    al massimo una volta ogni 60 minuti. Il messaggio non conta, perché
    spesso contiene degli id.
  - **Dove sta il throttle:** in uno store di cache a parte, i file locali
    (`ALERT_THROTTLE_STORE`, `file` di default). Così funziona anche con il
    database giù, e non scrive dentro una transazione.
  - **Un invio fallito** diventa un warning nel log e non rompe la
    risposta.
  - **Senza `ALERT_EMAIL`** resta tutto come prima: solo il log.
- **`App\Mail\ExceptionAlert`**, inviata subito, non in coda (la coda
  potrebbe essere proprio ciò che si è rotto). In testo semplice:
  - classe, messaggio, file e riga, 20 righe di stack;
  - la rotta come schema (`GET /m/{token}`), mai l'URL, che per link
    magici, inviti e reset contiene il token;
  - l'id della persona, se c'è; il comando artisan, se l'errore viene da
    lì.
- **Battiti:**
  - tabella `heartbeats` (migrazione nuova, nessun dato toccato);
  - `fieste:heartbeat`, schedulato ogni minuto, registra il battito dello
    scheduler e mette in coda `RecordWorkerHeartbeat`, che registra
    quello del worker. Il battito del worker prova così tutta la catena:
    scheduler, coda, worker.
- **`/health`** (`HealthController`):
  - registrata fuori dal gruppo web, quindi un controllo ogni pochi
    minuti non crea sessioni;
  - risponde 404 senza `HEALTH_TOKEN` o con un token sbagliato o vuoto.
    Il token va in query (`?token=`) o come Bearer;
  - restituisce `status`, `problems`, `last_heartbeat` (scheduler e
    worker), `oldest_job_age` (i secondi del job scaduto più vecchio; i
    job ritardati contano da quando scadono) e `failed_jobs`;
  - risponde 503 se un battito manca o ha più di 5 minuti.
- **`fieste:test-alert`:** manda subito una mail di prova, senza throttle,
  e dice se è partita o perché no. Avvisa se `MAIL_MAILER` è `log`.
- **`docker-compose.yml`:** tutti i servizi tengono al massimo 3 file di
  log da 10 MB.
- **Smoke dell'immagine (`boot.sh`)**, tre controlli nuovi:
  - entro due minuti scheduler e worker battono e `/health` risponde 200;
  - senza token risponde 404;
  - i container hanno la rotazione dei log.
- **Documentazione:**
  - `DEPLOY.md`, sezione «Monitoring»: gli avvisi, la prova, il token, il
    monitor esterno, cosa vuol dire un 503, i log;
  - `.env.docker.example` e `.env.example`.

*Test nuovi* (in `tests/Feature/Observability`):
- **`HealthEndpointTest`** (6):
  - 404 senza token, con un token sbagliato, passato come array o vuoto
    (anche un Bearer vuoto con `HEALTH_TOKEN` vuoto), e senza token
    configurato;
  - con il token, in query o come Bearer, il JSON esatto: i job ritardati
    restano fuori, i fallimenti si contano;
  - una coda con soli job ritardati non ha un job più vecchio;
  - un processo zitto da 5 minuti e 1 secondo, o che non ha mai battuto,
    dà 503 con il motivo;
  - nessun cookie di sessione.
- **`HeartbeatTest`** (3): il comando aggiorna lo scheduler e mette in coda
  il job, senza aggiornare il worker; il job aggiorna il worker; lo
  schedule lo lancia ogni minuto.
- **`ExceptionReportingTest`** (6):
  - la mail arriva all'indirizzo, con oggetto, schema della rotta e
    persona, e senza i token dell'URL;
  - lo stesso errore con messaggi diversi va una volta sola, e di nuovo
    dopo l'ora;
  - errori diversi, anche della stessa classe da un'altra riga, vanno
    ognuno;
  - 404, errori di dominio e di validazione non vanno;
  - senza indirizzo non va niente;
  - una mail che fallisce lascia la pagina d'errore e un warning nel log.
- **`TestAlertCommandTest`** (4): manda ogni volta; avvisa con il mailer
  `log`; senza indirizzo fallisce; con un errore SMTP dice perché.

Sul codice di prima falliscono 17 test su 19. Passano solo i due che
chiedono l'assenza di mail: senza indirizzo, e per ciò che Laravel non
registra.

*Verifiche (in locale)*
- **Mutazioni: 32 su 32 uccise, su SQLite e su PostgreSQL:**
  - negli avvisi:
    - nessun controllo sull'indirizzo;
    - nessun throttle, o un throttle per sempre;
    - l'impronta fatta dalla sola classe, o con il messaggio;
    - nessun `catch`;
    - l'URL al posto dello schema della rotta, la persona tolta;
    - la mail in coda, l'oggetto senza messaggio;
    - nessun aggancio al gestore delle eccezioni;
  - in `/health`:
    - nessun controllo del token, o un token vuoto accettato;
    - il token letto solo dalla query, o solo dall'header;
    - la soglia a 10 minuti, un battito mancante non contato;
    - i job ritardati contati, i fallimenti non contati;
    - sempre 200;
    - la rotta nel gruppo web;
  - nei battiti:
    - il comando senza il job, o che registra lui il worker;
    - il job che registra lo scheduler;
    - un battito che non si aggiorna;
    - lo schedule ogni ora, o assente;
  - in `fieste:test-alert`:
    - nessun controllo sull'indirizzo;
    - l'avviso sul mailer mai, o sempre;
    - il throttle;
    - il successo anche quando l'invio fallisce.
- **Smoke dell'immagine:** qui non c'è un daemon Docker. I tre controlli
  nuovi di `boot.sh` li esegue la CI (job `image-smoke`).
  `docker compose config` accetta la rotazione dei log, e `shellcheck -x`
  è pulito.
- Le suite: SQLite e PostgreSQL 1399 test, concorrenza 8, frontend 103.
  Pint, ESLint e Prettier puliti.

- **In CI**, sul commit `289381e` (annotato dal 3.3, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1399 test e gli 8 di
  concorrenza. Nello smoke dell'immagine sono passati i tre controlli
  nuovi:
  - i battiti, con `/health` a 200;
  - `/health` a 404 senza token;
  - la rotazione dei log di app, worker, scheduler e db (`10m x 3`).

  `:289381e…` è su GHCR.

*Completato quando*
- **I test del piano ci sono e sono verdi:** vedi sopra. La suite è verde
  in locale e in CI.
- **Da fare (maintainer):**
  1. il deploy con la migrazione (`heartbeats`, una tabella nuova);
  2. in `.env`: `ALERT_EMAIL`, la posta (`MAIL_MAILER=smtp` e i `MAIL_*`)
     e `HEALTH_TOKEN`;
  3. `fieste:test-alert` in produzione, e controllare che la mail arrivi;
  4. il monitor esterno gratuito su `/health?token=…`, ogni 5 minuti;
  5. fermare il worker (`docker compose stop worker`) e controllare che
     l'avviso arrivi entro 10 minuti.

*Deviazioni dal piano*
1. **Un battito diventa vecchio dopo 5 minuti, non 10.** Con un monitor
   gratuito che controlla ogni 5 minuti, una soglia di 10 manderebbe
   l'avviso del worker fermo dopo 10-15 minuti. Il criterio di
   completamento chiede «entro 10».
2. **Il battito del worker passa dalla coda.** Il piano diceva «battito
   dello scheduler e dei worker». Il worker non batte da solo: esegue un
   job che mette in coda lo scheduler. Un worker vivo con la coda ferma
   risulta quindi fermo, ed è giusto così.
3. **`fieste:test-alert` manda la mail direttamente, senza throttle e
   senza passare dal gestore delle eccezioni.** Con il throttle, una
   seconda prova dopo aver sistemato la posta non partirebbe. Il passaggio
   dal gestore lo coprono i test. Il comando dice anche se l'invio è
   fallito, e perché.
4. **`failed_jobs` è solo un numero, non dà 503.** Un job fallito manda
   già la sua mail, e resta in tabella finché qualcuno non la pulisce: con
   il 503 il monitor resterebbe rosso per giorni. Lo stesso vale per
   `oldest_job_age`: un arretrato più lungo di 5 minuti ferma anche il
   battito del worker, che è in coda dietro gli altri job.
5. **Lo smoke dell'immagine verifica i battiti dal vivo.** Il piano non lo
   chiedeva.

**Il piano originale**

- *Cosa:*
  - segnalazione delle eccezioni: una mail con throttle a un indirizzo
    tecnico, oppure GlitchTip/Sentry se lo preferisci;
  - battito dello scheduler e dei worker;
  - `/health`, protetto da token, con l'età del job più vecchio in coda,
    `failed_jobs` e l'ultimo battito;
  - comando `fieste:test-alert` per provocare un avviso senza rotte di
    debug;
  - un monitor esterno gratuito su `/health`;
  - rotazione dei log Docker.
- *Test:*
  - `HealthEndpointTest`: senza token 404; con token un JSON con
    `oldest_job_age`, `failed_jobs` e `last_heartbeat`; battito più vecchio di
    10 minuti → 503;
  - `HeartbeatTest`: il comando schedulato aggiorna il timestamp;
  - `ExceptionReportingTest`: con `Mail::fake`, due eccezioni uguali nella
    finestra di throttle producono una sola mail.
- *Completato quando* `fieste:test-alert` in produzione genera un avviso, e un
  worker fermo genera un avviso entro 10 minuti.

**3.2 — Strumentazione di cassa e cucina ✔ fatto (12/12/2026)** · ADR-008 · Dipende da: 0.12, 4.1,
4.3 · Decisione: D31 · Stima: 1 giorno

**Esito.**
- **Cassa e comande contano come arrivano al server.** Ogni pagina conta
  le sue richieste e, tra queste, quelle che:
  - non arrivano, perché manca la rete;
  - ci mettono più di 10 secondi;
  - trovano la sessione scaduta (419);
  - ricevono un errore del server (5xx).

  Conta e basta: quello che la pagina fa dopo un errore non cambia.
- **I conteggi restano nel browser** (`localStorage`), divisi per evento,
  pagina e cassa o area, finché non partono per `POST /telemetry/pos`:
  - quando torna la rete;
  - al primo caricamento di pagina successivo, che è quello che arriva
    dopo un 419;
  - ogni 5 minuti.

  Se un invio fallisce, i conteggi tornano indietro e si sommano a quelli
  nuovi.
- **Il server li salva e li scrive nel log**, una riga per invio, nella
  tabella nuova `pos_telemetry_reports`. Ogni riga ha l'intervallo
  contato, secondo l'orologio del server, e un id casuale del dispositivo;
  la persona non c'è.
- **L'organizzatore li scarica per evento** dal riepilogo della cassa:
  «Scarica i dati di connessione (CSV)», `/cassa/connessione.csv`. È il
  formato del rendiconto, con la serata.
- **La cucina dice quando si è aggiornata l'ultima volta.** Dopo 45
  secondi senza aggiornamenti (tre giri persi) avvisa: «Lo schermo non si
  aggiorna da …», con l'invito a controllare la connessione.
- **Test.**
  - Nuovi: 27 PHP, 30 Vitest e 12 celle della matrice d'accesso;
    aggiornati il menu dei moduli, le matrici tra associazioni e i test
    di cassa, comande e riepilogo.
  - Le suite: SQLite e PostgreSQL 1560 test, concorrenza 10, frontend
    199.

*Codice*
- **`resources/js/lib/posTelemetry.ts`:** `usePosTelemetry(pagina,
  dove)`, chiamata da `Cassa.vue` (evento e cassa) e da `Comande.vue`
  (evento e area).
  - **Ascolta** gli eventi globali di Inertia sul `document`
    (`inertia:start`, `finish`, `exception`, `invalid`), senza passare da
    `router.on`. Così i listener della cassa per il 419 (4.3) restano
    com'erano.
  - **Una richiesta lenta** è una richiesta ancora aperta dopo 10
    secondi, comunque finisca.
  - **Un errore di rete** è un errore di axios senza risposta. Un bug in
    una callback della pagina arriva allo stesso evento, ma non conta.
  - **Un prefetch** non conta.
  - **L'invio** è una `fetch` con `keepalive` e il token
    `X-XSRF-TOKEN`, letto dal cookie al momento dell'invio: dopo una
    ricarica è quello nuovo. Parte una richiesta per ogni gruppo (evento,
    pagina, cassa o area).
  - **Gli errori dell'invio:**
    - un invio fallito (nessuna rete, 401, 419, 429, 5xx) ferma il giro,
      e i gruppi tornano nello storage;
    - un rifiuto definitivo (gli altri 4xx: un evento di un'altra
      associazione, una cassa cancellata) scarta il gruppo.
  - **Gli invii** si fanno un giro alla volta.
  - **I tempi** vanno come «secondi fa», così l'orologio sbagliato di un
    tablet non sposta l'intervallo.
  - **Il caricamento di pagina** si riconosce da un id del modulo, che
    cambia solo con un caricamento vero. La cucina rimonta la pagina a ogni
    cambio di stato, e questo da solo non fa partire un invio.
  - **Senza storage** (navigazione privata, spazio finito) la pagina
    funziona e non conta nulla.
- **`Comande.vue`:**
  - «La pagina si aggiorna da sola ogni 15 secondi: l'ultima volta alle
    HH:MM:SS.»: l'ora arriva dalla risposta del ricaricamento;
  - l'avviso `role="alert"` dopo 45 secondi, con un orologio che avanza
    ogni 5 secondi;
  - quando lo schermo torna visibile (un tablet che si risveglia) ricarica
    subito, invece che entro 15 secondi.
- **Il server, nel modulo Ordini** (in `Modules.php`):
  - `PosTelemetryReport` e la migrazione additiva di
    `pos_telemetry_reports`. La riga resta se la cassa o l'area vengono
    cancellate, e se ne va con l'evento. Gli orari sono ora locale (D36);
  - `PosTelemetryController@store`, rotta `telemetry.pos`, dietro `auth`,
    `staff` e `module:orders`, con `throttle:30,1`.
    - **Valida** l'evento dell'associazione, la cassa o l'area di
      quell'evento (la cassa solo per la cassa, l'area solo per le
      comande), un id di dispositivo esadecimale e i conteggi tra 0 e
      100.000, con gli errori mai più delle richieste.
    - **Accetta solo intervalli sensati:** al più di 30 giorni fa, e che
      non finiscono prima di cominciare.
    - **Risponde** 204 e scrive `POS telemetry` nel log;
  - `PosTelemetryController@export`, rotta `telemetry.export`
    (`cassa/connessione.csv`), dell'organizzatore. Ha una riga per invio,
    dalla più vecchia, con queste colonne: serata, dal, al, pagina, cassa
    o area, dispositivo, richieste e i quattro conteggi. Senza evento
    risponde 404.
- **Il core:** `App\Support\SpreadsheetCsv`, estratto da `StatementCsv`
  (4.6). Ha il BOM, il punto e virgola, il CRLF e l'apostrofo davanti a un
  testo che comincia come una formula. Ora lo usano il rendiconto e
  l'export della connessione.
- **`CassaSummary.vue`:** la sezione «Connessione di cassa e comande», che
  dice a cosa servono i dati e ha il link al CSV.

*Test nuovi*
- **`PosTelemetryTest`** (27):
  - **l'invio:**
    - un invio della cassa e uno delle comande, e uno senza cassa;
    - l'intervallo secondo l'orologio del server;
    - la riga del log, con il contesto esatto e senza la persona;
    - senza sessione 401; un volontario 403, l'organizzatore sì;
    - il throttle: 30 invii passano, il trentunesimo riceve 429, e un altro
      account ha i suoi;
    - un evento di un'altra associazione, una cassa o un'area di un'altra
      edizione e un'area sulla cassa vengono rifiutati;
    - dieci casi senza senso: la pagina, la cassa sulle comande, zero
      richieste, più errori che richieste, un conteggio negativo o
      assurdo, un intervallo al contrario o più vecchio di un mese, l'id
      del dispositivo;
    - con il modulo Ordini spento, 404;
    - la riga resta senza la cassa cancellata, e se ne va con l'evento;
  - **l'export:**
    - il file esatto: intestazione, colonne, righe in ordine di tempo, la
      serata di una riga dopo mezzanotte, pagina, cassa o area;
    - restano fuori un'altra edizione e un'altra associazione;
    - il nome dell'evento e quello della cassa, scritti come formule,
      restano testo;
    - un evento senza invii ha solo l'intestazione;
    - è dell'organizzatore;
    - senza evento 404.
- **`posTelemetry.test.ts`** (23):
  - **il caso del piano:** dopo un 419 e il caricamento successivo i
    conteggi partono e lo storage si svuota;
  - un nuovo mount nello stesso caricamento non invia;
  - **cosa conta:**
    - errore di rete, richiesta lenta, errore del server;
    - non contano una richiesta finita in tempo, un bug in una callback,
      un 403, un prefetch, una pagina senza evento;
    - un gruppo per cassa;
    - smette quando la pagina se ne va, anche per una richiesta ancora
      aperta;
  - **quando invia:** quando torna la rete; ogni 5 minuti, e non più dopo
    che la pagina se ne va;
  - **cosa manda:**
    - i «secondi fa»;
    - con l'orologio spostato indietro, mai un intervallo che il server
      rifiuterebbe;
    - il token del cookie decodificato, `keepalive` e lo stesso id del
      dispositivo;
  - **quando l'invio va male:**
    - i conteggi restano dopo nessuna rete, 419, 429, 502 e 401, sommati
      a quelli nuovi e con l'inizio giusto;
    - un 422 li scarta;
    - il primo fallimento ferma il giro;
    - un giro alla volta;
    - dopo un invio fallito al caricamento, i gruppi vecchi aspettano il
      giro successivo e non ripartono a ogni mount;
  - **senza storage** non si rompe nulla.
- **`Comande.test.ts`** (5):
  - l'ora dell'ultimo aggiornamento;
  - l'avviso a 45 secondi, con «meno di un minuto», «1 minuto» e «2
    minuti», che sparisce con l'aggiornamento;
  - il ricaricamento al risveglio;
  - niente senza evento;
  - i conteggi per l'area.
- **`Cassa.test.ts`** (1): i conteggi per la cassa.
- **`CassaSummary.test.ts`** (1): il link al CSV, con o senza vendite.
- **`ModuleAccessMatrixTest`** (12 celle):
  - `POST telemetry/pos`: lo staff 204, il volontario 403, un'altra
    associazione rifiutata dalla validazione;
  - `GET cassa/connessione.csv`: l'organizzatore 200, gli altri 403;
    un'altra associazione senza evento 404.

*Test aggiornati*
- **`Modules.php`:** controller e modello nuovi nel modulo Ordini.
- **`TwoTenants` e `CrossTenantMatrixTest`:** ogni associazione ha un
  invio della sua cassa, e lo snapshot controlla anche
  `pos_telemetry_reports`.
- **`ListingIsolationTest`:** l'organizzatore deve aprire anche
  `cassa/connessione.csv`, e il controllo sui dati dell'altra
  associazione vale anche lì.
- **`Comande.test.ts`:** il ricaricamento passa anche `onSuccess`. I
  test di cassa e comande smontano la pagina alla fine
  (`enableAutoUnmount`): prima le pagine dei test precedenti restavano
  montate, e i loro listener avrebbero contato nei test successivi.
- **`CassaSummary.test.ts`:** il titolo della sezione nuova; senza evento
  il link non c'è.

- **Sul codice di prima** (il codice messo da parte con `git stash`, i test
  di adesso):
  - `PosTelemetryTest`: falliscono 25 test su 27. Passano i due 404 (modulo
    spento, nessun evento), perché senza la rotta la risposta è 404
    comunque;
  - le 12 celle nuove della matrice d'accesso falliscono, tranne quella
    del 404 di un'altra associazione, per lo stesso motivo;
  - `CrossTenantMatrixTest` e `ListingIsolationTest` falliscono: la
    fixture scrive in una tabella che non c'è;
  - Vitest: `posTelemetry.test.ts` non trova il modulo. Falliscono tutti
    i casi nuovi di comande, cassa e riepilogo, tranne «niente senza
    evento»: senza indicatore, prima non c'era nulla da nascondere.

  Verificato.

*Verifiche (in locale)*
- **La migrazione** su PostgreSQL (`migrate:fresh` del database di
  prova), poi tutte le suite.
- **Mutazioni: 85 su 85 uccise**, le PHP su SQLite e PostgreSQL:
  - nell'invio (19):
    - l'evento di qualunque associazione, la cassa o l'area di qualunque
      evento;
    - la cassa sulle comande o l'area sulla cassa; qualunque pagina o
      dispositivo;
    - zero richieste, nessun limite ai conteggi o all'età, più errori che
      richieste, errori negativi, un intervallo al contrario;
    - l'inizio o la fine adesso, la fine uguale all'inizio;
    - il log come debug o con la persona; 200 al posto di 204;
  - nelle rotte (2): senza throttle, o con 31;
  - nell'export (12): tutta l'associazione; non ordinato; il giorno di
    calendario al posto della serata; senza i secondi; la pagina grezza;
    cassa o nome dell'evento non neutralizzati; senza l'area; due colonne
    scambiate; il nome del file; niente 404; senza la riga che spiega;
  - nel modello (1) e nella migrazione (2): lente oltre 15 secondi; la
    riga cancellata con la cassa; l'evento che non si cancella;
  - nel CSV del core (5): senza BOM, con la virgola, con `\n`, niente
    neutralizzazione o anche a metà testo;
  - nel conteggio del client (10):
    - un prefetch o una pagina senza evento contati; un conteggio doppio;
    - il caricamento non aggiornato;
    - `finish` ignorato; la soglia a 11 secondi;
    - qualunque eccezione come errore di rete;
    - il 419 perso; i 4xx come errori del server; il 500 perso;
  - nell'invio del client (23):
    - i conteggi rimessi senza sommarli, o con l'inizio sbagliato;
    - l'id del dispositivo non conservato;
    - il token non decodificato o assente; senza `keepalive`;
    - secondi negativi; un intervallo al contrario;
    - 401, 419, 429 o 5xx scartati; i 4xx tenuti;
    - senza il blocco dei giri; il giro che continua dopo un fallimento;
    - senza `online`, senza i 5 minuti o con 6;
    - nessun invio al caricamento, o uno a ogni mount;
    - listener, intervallo o timer delle richieste lente che restano dopo
      lo smontaggio;
  - nelle pagine (11):
    - in cucina: l'ora non aggiornata, l'avviso a 60 secondi, l'orologio
      fermo, nessun ricaricamento al risveglio, «1 minuti», l'avviso
      senza evento, i conteggi come cassa o senza area;
    - in cassa: senza la cassa;
    - nel riepilogo: il link senza evento o sbagliato.
- **Correzioni ai test prima e durante le mutazioni:**
  - «stesso caricamento, nessun invio» non provava nulla: contava dopo lo
    smontaggio, quando non ascoltava più. Ora conta prima;
  - i test usavano le costanti del modulo (10 secondi, 5 minuti), quindi
    cambiarle non rompeva niente. Ora i valori sono scritti nei test: 10
    secondi sono anche nell'export;
  - «un giro alla volta» passava anche senza il blocco: lo storage era
    già vuoto al secondo invio. Ora si conta in mezzo;
  - l'intervallo dopo lo smontaggio, l'inizio dopo un invio fallito,
    l'orologio spostato e «1 minuto» non erano coperti;
  - due sopravvissuti alla prima passata. I «secondi negativi» non avevano
    un test con l'orologio spostato indietro prima dell'invio. «Avviso
    senza evento» aveva un test che guardava il DOM senza aspettare il
    render. Corretti tutti e due, e le due mutazioni rifatte.
- **Nel browser** (Chromium, `php artisan serve` su un database di prova
  PostgreSQL, con il CSRF attivo):
  - una vendita offline conta un errore di rete. Tornata la rete, parte
    l'invio: il server risponde 204, cioè accetta il token dal cookie, e
    la riga è nel database;
  - un cookie XSRF rotto fa un 419: la cassa ricarica, e il caricamento
    nuovo manda il conteggio della sessione scaduta;
  - una vendita ritardata di 11 secondi conta una richiesta lenta;
  - in cucina, offline per 45 secondi, a 390 px: l'avviso compare, la
    pagina non scorre in orizzontale, e l'avviso sparisce quando torna la
    rete. I tre ricaricamenti falliti arrivano come conteggi dell'area;
  - dal riepilogo, «Scarica i dati di connessione (CSV)» scarica
    `connessione-sagra-qa-2027.csv` restando sulla pagina. Le righe sono
    quelle del database, e la cassa `=Cassa 1` è testo;
  - nel log, una riga `POS telemetry` per invio, senza la persona.
- **Le suite:** SQLite e PostgreSQL 1560 test, concorrenza 10, frontend
  199. Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `d923ddf` (annotato dal 4.2, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1560 test e i 10 di
  concorrenza; `:d923ddf…` è su GHCR.

*Completato quando* (il piano non lo diceva: sono i suoi test e D31)
- **Dopo un 419 simulato e un nuovo mount il contatore viene inviato e
  azzerato:** `sends the counts after a 419 and the next page load, then
  clears them`, e nel browser.
- **L'endpoint richiede la sessione, ha un throttle e rifiuta un evento di
  un altro tenant:** `test_it_needs_a_session`,
  `test_it_is_throttled_per_account` e
  `test_an_event_of_another_association_is_refused`.
- **L'export per evento ha le colonne attese:**
  `test_the_export_has_a_row_per_report_with_the_expected_columns`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - il deploy con la migrazione, fuori dalle fasi di servizio e **prima
    del primo evento piccolo** con la cassa di Fieste: D31 vuole la
    strumentazione attiva da quello;
  - dopo ogni evento piccolo, scaricare il CSV dal riepilogo della
    cassa. Le righe `POS telemetry` del log ruotano con i log Docker
    (3.1): il CSV è la fonte;
  - a ottobre 2027, la decisione su D31 (punto 15 di «Dopo», step 4.5).

*Deviazioni dal piano*
1. **«Timeout» è «più di 10 secondi».** Inertia non ha un timeout: una
   richiesta resta aperta finché il browser non la chiude. Conto quelle
   ancora aperte dopo 10 secondi, comunque finiscano: è il tempo dopo cui
   chi è in cassa ha già notato il problema.
2. **Due conteggi in più: le richieste e gli errori del server.** Senza il
   numero delle richieste, quello degli errori non dice quanto spesso
   capitano. Un 5xx (anche un 502 o un 504 di un proxy) è l'altra ragione
   per cui la cassa si ferma.
3. **Si invia anche ogni 5 minuti.** Con «quando torna la rete» e «al
   caricamento successivo» soltanto, un tablet che non perde mai la rete
   manderebbe i conteggi alla riapertura successiva, magari giorni dopo, o
   mai. Proprio i dati di chi non ha problemi servono a D31.
4. **«Al caricamento successivo» è un caricamento vero, non ogni mount.**
   La cucina rimonta la pagina a ogni cambio di stato: con un invio per
   mount, ogni piatto pronto farebbe partire una richiesta.
5. **Il token nuovo è il cookie XSRF.** Al momento dell'invio il token si
   legge dal cookie, che dopo la ricarica è quello nuovo: non serve
   altro. I test PHP non controllano il CSRF (Laravel lo salta nei test),
   e infatti l'ho provato nel browser.
6. **Un id casuale del dispositivo, non la persona.** Basta a distinguere
   due tablet sulla stessa cassa; la persona non serve a D31 (GDPR). La
   colonna si chiama `device` ed è testo. I token dei dispositivi della
   traccia C (11.2) avranno una colonna loro.
7. **Un invio per gruppo, non uno per pagina.** Ogni gruppo (evento,
   pagina, cassa o area) è accettato o rifiutato da solo. Una cassa
   cancellata nel frattempo scarta il suo gruppo, non quelli degli altri.
8. **L'export è un CSV, senza una pagina.** La decisione si prende a
   ottobre 2027 sui dati, non durante l'evento: per contarli bastano un
   foglio di calcolo e la colonna della serata. Il formato è quello del
   rendiconto, ora nel core (`SpreadsheetCsv`).
9. **La cucina ricarica appena torna visibile.** Il piano chiedeva
   l'indicatore e basta. Senza questo, un tablet che si risveglia
   mostrerebbe per qualche secondo l'avviso di uno schermo fermo, mentre
   aspetta il giro successivo.

**Il piano originale**

- *Cosa:*
  - contatore lato client di errori di rete, timeout e 419 in `Cassa.vue` e
    `Comande.vue`, conservato in `localStorage`;
  - il contatore va a `POST /telemetry/pos` quando torna la rete **e** al
    primo caricamento di pagina successivo, con un token nuovo: un 419 non fa
    scattare l'evento `online`;
  - log lato server;
  - indicatore "ultimo aggiornamento" sullo schermo cucina;
  - export per evento.
- *Test:*
  - Vitest: dopo un 419 simulato e un nuovo mount il contatore viene inviato
    e azzerato;
  - feature test: l'endpoint richiede la sessione, ha un throttle e rifiuta
    un evento di un altro tenant; l'export per evento ha le colonne attese.

**3.3 — Portata delle notifiche ✔ fatto (8/12/2026)** · ADR-009 · Dipende
da: 0.7 · Stima: 0,5 giorni

**Esito.** La Panoramica dell'organizzatore dice quanti volontari attivi
dell'evento ricevono le notifiche automatiche, divisi per canale. Dice
anche cosa fare con chi resta fuori. È la misura che ADR-009 chiede prima
di decidere sui canali a pagamento (step 23). Test: 6 PHP nuovi (1405 in
tutto) e 3 Vitest (106 in tutto).

*Codice*
- **`App\Support\NotificationReach::forEvent()`:**
  - **i volontari attivi** sono le persone non cancellate con almeno
    un'iscrizione `available` o `assigned` su un turno dell'evento. Ognuna
    conta una volta;
  - **il canale** segue la regola che usano le notifiche (`via()`): il
    push se la persona ha una sottoscrizione, altrimenti la mail se ha
    un'email, altrimenti nessuno;
  - **restituisce** attivi, con push, solo email, senza canale, e la
    percentuale raggiunta arrotondata all'intero. Senza volontari attivi
    restituisce null.
- **`DashboardController`:** passa `reach` alla Panoramica. Senza il modulo
  turni è null, perché nessuna notifica dei turni parte (1.6).
- **`NotificationReach.vue`**, sotto la copertura delle aree:
  - la percentuale, «N su M volontari iscritti» e una barra;
  - la ripartizione: con le notifiche sul telefono, solo per email, senza
    notifiche;
  - quando qualcuno è senza canale, una riga che dice cosa fare: avvisarli
    a mano, e chiedere loro di aprire il proprio link e attivare le
    notifiche con la campanella, o di lasciare un'email.

*Test nuovi*
- **`NotificationReachTest`** (6):
  - un caso per canale: solo push, solo email, entrambi (conta come
    push), nessuno;
  - non contano un'iscrizione rifiutata, un'iscrizione a un altro evento
    e una persona cancellata. Due iscrizioni della stessa persona contano
    una volta, e un'iscrizione `available` basta;
  - l'arrotondamento (2 su 3 → 67);
  - un evento senza volontari attivi non ha metrica;
  - la Panoramica passa la metrica dell'evento corrente. È null senza
    volontari e senza il modulo turni.
- **`NotificationReach.test.ts`** (3):
  - la percentuale, i conteggi e la riga su chi non è raggiunto;
  - il singolare per un volontario;
  - nessuna riga e la barra verde quando tutti sono raggiunti.

I sei test PHP falliscono sul codice di prima (verificato).

*Verifiche (in locale)*
- **Mutazioni: 15 su 15 uccise.** Quelle PHP su SQLite e su PostgreSQL,
  quelle del componente con Vitest:
  - nel calcolo:
    - contato anche chi ha rifiutato;
    - non contato chi ha solo dato disponibilità;
    - contate le iscrizioni di ogni evento;
    - chi ha il push contato anche come email, o l'email non controllata;
    - la percentuale troncata, o calcolata sul solo push;
    - nessun controllo sull'evento senza volontari;
    - contate le persone cancellate;
  - nel controller: il modulo turni ignorato; nessuna metrica;
  - nel componente:
    - sempre il plurale;
    - la riga sempre visibile;
    - la barra mai verde;
    - «N su M» con il solo push.
- Le suite: SQLite e PostgreSQL 1405 test, concorrenza 8, frontend 106.
  Pint, ESLint e Prettier puliti.
- **In CI**, sul commit `90c2698` (annotato dal 6, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1405 test e gli 8 di
  concorrenza; lo smoke dell'immagine e la pubblicazione su GHCR sono
  passati.

*Completato quando*
- **Il calcolo è testato con un caso per canale ed è visibile in
  Panoramica:** vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy. Nessuna migrazione. Poi guardare il
  numero durante la stagione: se resta basso, decide lo step 23 (canali a
  pagamento).

*Deviazioni dal piano*
1. **Il canale è uno solo per persona**, quello che le notifiche
   scelgono. Chi ha push ed email conta come push. Così le tre voci
   sommano agli attivi, e «solo per email» dice quanti dipendono dalla
   mail.
2. **Le preferenze non contano.** Si possono spegnere solo «nuovi turni»
   e «posti liberati». Promemoria, conferme e annullamenti arrivano
   comunque, quindi chi li ha spenti resta raggiungibile.
3. **Senza il modulo turni la metrica non c'è**, e nemmeno senza
   volontari attivi. Il piano non lo diceva.
4. **La riga su chi resta fuori** aggiunge cosa fare. L'elenco «da
   avvisare» con il link `wa.me` resta allo step 12.

**Il piano originale**

- *Cosa:* metrica per evento: percentuale dei volontari attivi (persone con
  almeno un'iscrizione `available` o `assigned` nell'evento) con push o
  email. È visibile all'organizzatore in Panoramica.
- *Test:* calcolo su dati di factory, con un caso per canale.

### 4 — Cassa robusta (ADR-008, parte 8a)

Decisione: D29.

**Quando.** Alla sagra 2027 resta la cassa a noleggio (D29). Il blocco si fa
prima del **primo evento piccolo** in cui si prova la cassa di Fieste, in
quest'ordine:

1. **prima del primo evento piccolo:** 1.1, 4.1 (idempotenza), 4.3 (sessione
   scaduta), 4.4 (traccia e metodo di pagamento), 4.6 (rendiconto), 3.2
   (strumentazione, per le misure di D31). **✔ codice completo** con il 3.2
   (12/12/2026); deploy e migrazioni da fare (maintainer);
2. **prima di un evento con due o più casse:** 4.2 (numerazione sotto
   concorrenza). **✔ codice completo** (12/12/2026); deploy e migrazione da
   fare (maintainer);
3. **prima di un evento con tagliandi stampati o display:** 4.7 e 4.8, sulle
   stampanti e sul display scelti;
4. **prima di sostituire la cassa a noleggio (2028):** 4.5, la prova generale
   completa.

*Prima del cambio, per tutto il blocco (P1 dell'audit)*
- in `CassaTest`:
  - `test_an_inactive_product_cannot_be_sold`;
  - `test_an_order_can_be_left_unpaid`;
  - `test_quantity_must_be_between_1_and_999`;
  - `test_notes_and_cash_method_are_stored`;
  - `test_the_pos_props_shape`;
  - `test_the_pos_lists_the_last_30_orders_of_the_current_till`;
- in `TillTest`:
  - `test_selecting_a_till_is_kept_in_session_and_drives_the_pos`;
  - `test_a_stale_session_till_of_another_event_is_ignored_when_selling`.

*(Scritti con il 4.1, prima del suo cambio: vedi il suo Esito.)*

**4.1 — Idempotenza ✔ fatto (10/12/2026)** · Dipende da: 0.10, 0.11, 0.12,
1.1 · Decisione: D23, D41 · Stima: 1,5 giorni

**Esito.**
- **Una vendita inviata di nuovo ritrova il suo ordine.** La cassa manda con
  ogni vendita l'id del carrello (`client_uuid`). Se la risposta si perde e
  il volontario tocca di nuovo «Incassa», il server restituisce l'ordine del
  primo invio. Non nasce un secondo ordine e non c'è errore, nemmeno se nel
  frattempo un prodotto è stato disattivato.
- **Anche in contemporanea.** Quattro casse che mandano gli stessi 25
  carrelli nello stesso momento fanno 25 ordini, ognuno con le righe di un
  solo invio, e nessun 500.
- **Un solo ingresso per vendere:** l'Action `RegisterOrder` (D23), che
  controlla chi vende e valida da sé. Il controller la chiama e basta.
- **Un client di prima funziona ancora:** una vendita senza id è sempre un
  ordine nuovo.
- **Test.** 18 PHP nuovi (gli 8 «prima del cambio» del blocco 4 e 10 di
  idempotenza), 1 di concorrenza, 5 Vitest. Le suite: SQLite e PostgreSQL
  1476 test, concorrenza 9, frontend 125.

*Codice*
- **La migrazione `2026_12_10_000001_add_client_uuid_to_orders_table`:**
  `orders.client_uuid` (uuid, nullable) con un indice unico su
  `(tenant_id, client_uuid)`. È additiva: niente da riempire, e la versione
  precedente continua a vendere senza id (§4).
- **`app/Actions/RegisterOrder.php`**, `__invoke(Person $actor, Event
  $event, ?Till $till, array $input): Order`:
  - il controllo d'ingresso (D23): l'organizzatore dell'associazione o chi
    ha un ruolo nell'evento, come oggi la cassa. Altrimenti
    `AuthorizationException`;
  - valida il `client_uuid` (un UUID, se c'è) e lo porta in minuscolo;
  - **prima** del resto della validazione cerca l'ordine con lo stesso id
    nell'associazione, e se c'è lo restituisce;
  - poi le regole di prima, con gli stessi messaggi: prodotti attivi
    dell'evento e nel menù della cassa, quantità da 1 a 999, `paid`,
    `notes`;
  - nella transazione, con un id, crea con `createOrFirst` su
    `(tenant_id, client_uuid)`. Se l'indice unico scatta perché un invio
    identico è appena entrato, il savepoint lo assorbe e torna l'ordine
    dell'altro (D41). Le righe si scrivono solo se l'ordine è nuovo. Senza
    id resta `Order::create`, come prima.
- **`OrderController::store`** passa a `RegisterOrder` l'attore, l'evento
  corrente, la cassa corrente e i campi della richiesta, e torna `back()`.
- **`Order`:** `client_uuid` tra i `$fillable`.
- **Il frontend:**
  - `resources/js/lib/uuid.ts`: un UUID v4 da `crypto.getRandomValues`.
    `crypto.randomUUID()` esiste solo su HTTPS o su localhost, e
    un'installazione sulla rete locale della sagra può girare in HTTP;
  - `Cassa.vue`: l'id del carrello nasce con la pagina, parte con «Incassa»
    e si rinnova a ogni cambio del carrello (un `watch` profondo). Un nuovo
    tentativo dello stesso carrello porta lo stesso id. Dopo una vendita
    riuscita il carrello si svuota, e il prossimo ha un id nuovo.
- **Il resto:**
  - `RegisterOrder` nella lista del modulo ordini di `Modules.php`;
  - D29: lo stato;
  - D23: l'elenco delle Action. Mancavano anche `InviteToAccount` (1.9),
    `AssignDepartment` (5.2) e `ReplicateEdition` (5.4).

*Prima del cambio*
- I test «prima del cambio» del blocco 4 (P1 dell'audit) non c'erano. Li ho
  scritti ora, prima del refactor: 6 in `CassaTest` e 2 in `TillTest`, con
  i nomi del piano. Passano sul codice di prima, su SQLite e su PostgreSQL,
  e passano dopo senza modifiche. Tra questi:
  - `test_the_pos_props_shape` fissa le prop proprie della pagina (`event`,
    `canManageListino`, `tills`, `currentTillId`, `listino`, `areas`,
    `products`, `orders`) e la forma esatta delle righe;
  - `test_the_pos_lists_the_last_30_orders_of_the_current_till`: 32 ordini
    alla cassa A e 3 alla B, e la pagina mostra i numeri dal 32 al 3.
- `test_an_order_without_client_uuid_is_still_accepted` (0.10) resta com'è,
  e passa.

*Test nuovi*
- **`OrderIdempotencyTest`** (10), su entrambi i motori:
  - lo stesso id due volte → un ordine solo;
  - il nuovo tentativo dopo che il prodotto è stato disattivato → l'ordine
    esistente, senza errore;
  - un nuovo tentativo con righe diverse → l'ordine del primo invio,
    invariato;
  - l'id trovato anche scritto in maiuscolo;
  - un id che non è un UUID → «Ricarica la pagina e riprova.»;
  - lo stesso id in un'altra associazione → un altro ordine;
  - un responsabile dell'evento vende attraverso l'Action;
  - l'Action rifiuta l'organizzatore di un'altra associazione, un
    volontario semplice e chi è responsabile solo di un altro evento.
- **`OrderIdempotencyRaceTest`** (gruppo `pgsql`): 4 processi mandano gli
  stessi 25 carrelli nello stesso ordine. Ogni processo trattiene la
  transazione 50 ms dopo l'insert, così gli altri trovano l'indice occupato
  da una riga non ancora confermata. Risultato: 100 risposte 302 senza
  errori in sessione, 25 ordini con i numeri da 1 a 25, ognuno con le righe
  e il totale di un solo invio.
- **Vitest:**
  - `uuid.test.ts` (2): il formato v4, e 1000 id tutti diversi;
  - `Cassa.test.ts` (3, più il payload di «posts the lines» aggiornato): lo
    stesso id al nuovo tentativo dopo un errore, un id nuovo per il carrello
    dopo una vendita riuscita, un id nuovo se il carrello cambia dopo un
    errore.
- Sul codice di prima falliscono 9 dei 10 test di `OrderIdempotencyTest`
  (passa solo «in un'altra associazione», che già oggi fa un ordine nuovo),
  il test di concorrenza e 4 Vitest (il payload e i 3 dell'id). Verificato.

*Verifiche (in locale)*
- **Mutazioni: 16 su 16 uccise**, le PHP su SQLite e PostgreSQL con
  `CassaTest`, `TillTest` e `OrderIdempotencyTest`:
  - senza la ricerca anticipata: il prodotto disattivato;
  - la ricerca in tutte le associazioni: l'altra associazione;
  - `Order::create` al posto di `createOrFirst`, e le righe aggiunte anche
    a un ordine trovato: solo il test di concorrenza, com'è giusto (in
    sequenza la ricerca anticipata le copre);
  - senza il minuscolo: il test del maiuscolo, su SQLite (PostgreSQL
    confronta gli uuid senza badare alle maiuscole);
  - senza la regola `uuid`: l'id non valido;
  - il controllo d'ingresso tolto, senza la condizione sull'associazione,
    senza il ruolo nell'evento, o con un ruolo in un evento qualunque:
    ciascuna dal suo test;
  - il controller che non passa il `client_uuid`: tre test;
  - l'indice unico sul solo `client_uuid`: l'altra associazione;
  - nel frontend: l'id non inviato, il `watch` tolto o non profondo, un id
    nuovo a ogni «Incassa».
- **Una diciassettesima sopravviveva:** il `watch` senza `flush: 'sync'`.
  Nessun volontario cambia il carrello e tocca «Incassa» nello stesso
  microtask, quindi l'opzione non serviva: l'ho tolta.
- **Le suite:** SQLite e PostgreSQL 1476 test, concorrenza 9, frontend 125.
  Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `4c01e32` (annotato dal 4.3, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1476 test e i 9 di
  concorrenza, compreso quello nuovo; `:4c01e32…` è su GHCR.

*Completato quando*
- **Stesso UUID due volte → un solo ordine, su entrambi i motori:**
  `test_the_same_client_uuid_twice_makes_one_order`.
- **Prodotto disattivato dopo il primo invio → l'ordine esistente senza
  errore:**
  `test_a_retry_after_the_product_was_switched_off_gets_the_order_without_an_error`.
- **Ordine senza UUID ancora accettato:** il test dello 0.10, invariato.
- **4 processi × gli stessi 25 `client_uuid` → 25 ordini, nessun 500, le
  righe di un solo invio:** `OrderIdempotencyRaceTest`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy, fuori dalle fasi di servizio. La
  migrazione è additiva e non ha dati da riempire.

*Deviazioni dal piano*
1. **Unico nell'associazione, non in tutta la tabella.** L'indice è su
   `(tenant_id, client_uuid)`, e la ricerca guarda solo l'associazione
   dell'evento. Un id uguale in un'altra associazione (improbabile, ma un
   client può sbagliare) fa un altro ordine e non restituisce mai l'ordine
   altrui (isolamento, ADR-003).
2. **L'id cambia a ogni cambio del carrello.** Il piano diceva «lo conserva
   tra un tentativo e l'altro»: lo conserva finché il carrello è lo stesso.
   Se dopo una risposta persa il volontario aggiunge un prodotto, il
   carrello nuovo è un ordine nuovo. Con lo stesso id il server
   restituirebbe il primo ordine, e le righe aggiunte sparirebbero senza
   avviso. Il rischio opposto, due ordini quando il primo era passato, si
   vede nella lista degli ordini della cassa.
3. **I test «prima del cambio» del blocco scritti con il 4.1.** Non
   esistevano: sono il primo passo del blocco, scritti prima del refactor e
   verificati sul codice di prima.
4. **L'Action valida da sé** (con `Validator`, stesse chiavi e stessi
   messaggi), invece di lasciarlo al controller. La ricerca per id deve
   venire prima della validazione, e ogni ingresso futuro (i dispositivi
   del blocco 11) avrà le stesse regole.
5. **L'id in minuscolo.** PostgreSQL confronta gli uuid senza badare alle
   maiuscole, SQLite no: lo porto in minuscolo prima di cercarlo e di
   salvarlo, così i due motori si comportano allo stesso modo.
6. **Un id non valido è un errore di validazione,** «Ricarica la pagina e
   riprova.», e non un 500 su PostgreSQL, che rifiuterebbe la stringa nella
   colonna uuid.
7. **Il controllo d'ingresso è l'accesso di oggi alla cassa**
   (l'organizzatore, o un ruolo nell'evento): l'Action non stringe né
   allarga chi vende.

**Il piano originale**

- *Cosa:*
  - colonna `orders.client_uuid`, nullable e unica;
  - Action `RegisterOrder` (D23);
  - la ricerca per `client_uuid` avviene **prima** della validazione;
  - creazione con `createOrFirst` (D41);
  - il frontend genera un UUID per carrello e lo conserva tra un tentativo e
    l'altro.
- *Test:*
  - stesso UUID due volte → un solo ordine, su entrambi i motori;
  - prodotto disattivato dopo il primo invio → il nuovo tentativo restituisce
    l'ordine esistente senza errore;
  - ordine senza UUID ancora accettato (0.10);
  - gruppo `pgsql`: 4 processi inviano gli stessi 25 `client_uuid` nello
    stesso ordine → `Order::count() === 25`, nessun 500, ogni ordine con le
    righe di un solo invio.

**4.2 — Numerazione sotto concorrenza ✔ fatto (12/12/2026)** · Dipende da:
4.1, 0.11 · Decisione: D29 (✔ confermata il 16/10/2026, vedi §11) · Stima:
1 giorno

**Esito.**
- **Due casse che vendono insieme non si contendono più il numero.** Ogni
  vendita blocca il contatore del suo evento: le vendite dello stesso
  evento si mettono in fila per il tempo di scrivere l'ordine, e nessuna
  fallisce perché un'altra ha preso lo stesso numero. Sul codice di prima,
  4 casse × 25 vendite ne perdevano 6 su 100 con un errore 500, e 8 casse
  dall'11 al 14%.
- **I numeri restano contigui** e ripartono da dove l'evento era arrivato:
  contano anche gli ordini di prima della migrazione, quindi non c'è niente
  da riempire.
- **Un carrello rimandato mentre il primo invio è ancora in corso** aspetta
  il suo turno e ritrova l'ordine, senza consumare un numero.
- **Un numero non torna**, nemmeno se il suo ordine sparisse: il contatore
  ricorda l'ultimo dato.
- **Ogni ordine ha ancora un numero.** Il numero solo agli ordini con piatti
  da preparare (D29) è dello step 4.7, che userà questo contatore.
- **Test.** 8 PHP nuovi e 3 di concorrenza; aggiornate le matrici tra
  associazioni. Le suite: SQLite e PostgreSQL 1568 test, concorrenza 13,
  frontend 199.

*Codice*
- **La migrazione `2026_12_12_000003_create_event_order_counters_table`:**
  la tabella `event_order_counters`, con `event_id` come chiave primaria e
  chiave esterna in cascata sull'evento, e `last_number`. È additiva: la
  riga nasce con la prima vendita dopo la migrazione, e la versione
  precedente continua a vendere (§4).
- **`RegisterOrder`**, nella transazione:
  - `insertOrIgnore` della riga del contatore (ON CONFLICT DO NOTHING), poi
    `lockForUpdate` sulla riga;
  - di nuovo il controllo del `client_uuid`, sotto il lock: in read
    committed vede l'ordine del primo invio, appena confermato, e lo
    restituisce;
  - numero = `max(last_number, max(orders.number) dell'evento) + 1`;
  - `Order::create`, poi l'aggiornamento del contatore;
  - il `createOrFirst` del 4.1 non c'è più (deviazione 1).

*Test nuovi*
- **`tests/Feature/Manage/OrderNumberTest.php`** (8, su SQLite e
  PostgreSQL):
  - `test_an_event_without_orders_starts_from_1`;
  - `test_orders_from_before_the_counter_go_on_from_their_last_number`;
  - `test_an_order_that_bypassed_the_counter_does_not_block_the_next_sale`:
    un ordine con il massimo + 1, come lo scrive la versione di prima dopo
    la migrazione;
  - `test_a_number_never_comes_back_when_its_order_is_gone`;
  - `test_each_event_counts_its_own_orders`;
  - `test_a_refused_sale_takes_no_number`;
  - `test_the_counter_goes_with_its_event`;
  - `test_a_cart_sent_again_takes_no_number`.
- **`tests/Feature/Concurrency/OrderNumberRaceTest.php`** (3, gruppo
  `pgsql`). Ogni processo tiene aperti 20 ms tra il numero e l'inserimento
  (`Order::creating`), dove senza il lock due vendite si incontrano:
  - `test_four_tills_selling_25_carts_each_lose_no_sale`: 100 risposte 302,
    100 ordini con i loro carrelli, numeri da 1 a 100, contatore a 100;
  - `test_the_first_sales_of_an_event_at_the_same_moment_all_go_through`: 8
    prime vendite insieme, su un evento senza riga di contatore;
  - `test_the_same_cart_sent_again_while_the_first_is_running_takes_no_number`:
    il secondo invio parte mentre il primo è nella transazione, quando
    l'ordine non è ancora visibile. Un solo ordine, il numero 1, e la
    vendita dopo prende il 2.

*Test aggiornati*
- **`TwoTenants` e `CrossTenantMatrixTest`:** la fotografia di
  un'associazione comprende i contatori dei suoi eventi. La tabella non ha
  `tenant_id`, quindi la fotografia li segue dagli eventi, come il menù
  delle casse. La fixture ha una riga di contatore per associazione.
- **`OrderIdempotencyRaceTest`:** il commento spiega il meccanismo nuovo
  (il lock e il ricontrollo, non più `createOrFirst`); il test è lo stesso
  e passa.

**Sul codice di prima.**
- **Senza la migrazione**, i test nuovi falliscono per la tabella che
  manca, e con loro le matrici tra associazioni (241 test), perché la
  fixture scrive un contatore.
- **Con la migrazione e il `RegisterOrder` di prima**, cioè una versione
  precedente dopo la migrazione:
  - 4 casse × 25 vendite: 19 vendite su 100 finiscono in un 500;
  - 8 prime vendite insieme: 6 su 8 in un 500;
  - un numero torna: dopo l'ordine 2 cancellato, la vendita successiva
    prende di nuovo il 2;
  - lo stesso carrello rimandato fa un solo ordine anche prima (lo
    garantiva `createOrFirst`): il test fallisce solo sul contatore, che la
    versione di prima non scrive. Lo stesso per gli altri 5 test feature;
  - passano «una vendita rifiutata non prende un numero» e «il contatore va
    con il suo evento», che controllano quello che il codice non deve
    fare;
  - `OrderIdempotencyTest` (10) e `OrderIdempotencyRaceTest` passano prima e
    dopo.

Verificato.

*Verifiche (in locale)*
- **La migrazione** gira su SQLite e PostgreSQL. Sul database di prova
  (QA) il rollback toglie la tabella, e la migrazione successiva la rimette
  vuota: la prima vendita dopo riparte dal massimo degli ordini.
- **La misura sul codice di prima**, senza ritardi, 3 giri per caso: 4
  casse × 25 vendite ne perdono 6 su 100 ogni volta; 8 casse × 25 ne
  perdono da 22 a 28 su 200 (11-14%). Il piano diceva dal 6 al 9%, e 13%
  con 8 processi.
- **Mutazioni:** 14 su 14 uccise, su SQLite, PostgreSQL e il gruppo di
  concorrenza:
  - nel lock (2): senza `lockForUpdate`, che solo la concorrenza prende (4 ×
    25, prime vendite, idempotenza del 4.1); il lock sulla riga di un
    altro evento;
  - nella riga del contatore (3): senza la riga, `insert` al posto di
    `insertOrIgnore`, partenza da 1;
  - nel ricontrollo (2): senza, che solo la concorrenza prende (lo stesso
    carrello, l'idempotenza del 4.1); il ricontrollo in qualunque
    associazione;
  - nel calcolo (3): senza gli ordini, senza il contatore, con gli ordini
    di tutti gli eventi;
  - nell'aggiornamento (3): nessun aggiornamento, tutti i contatori
    aggiornati, il contatore uno avanti;
  - nella migrazione (1): la chiave esterna senza cascata.
- **Correzione ai test durante le mutazioni:** la chiave esterna senza
  cascata è sopravvissuta alla prima passata, perché oggi un contatore
  senza ordini non si raggiunge: gli ordini non si cancellano, e un evento
  con ordini non si cancella (D33). La cascata garantisce che il contatore
  da solo non trattenga mai un evento. Ho aggiunto
  `test_the_counter_goes_with_its_event` e rifatto la mutazione.
- **Nel browser** (Chromium, `php artisan serve` con 4 worker, cioè
  richieste davvero in parallelo, su un database di prova PostgreSQL):
  - due casse, in due sessioni a 390 px, su un evento con 3 ordini di prima
    del contatore, fanno 12 vendite ciascuna nello stesso momento;
  - 24 risposte 302 e nessun errore. I numeri vanno da 4 a 27, senza buchi
    né doppioni, alternati tra le due casse, e il contatore è a 27;
  - ogni cassa elenca i suoi ordini con gli stessi numeri del database;
  - nessun errore nella pagina e nel log, nessuno scorrimento orizzontale.
- **Le suite:** SQLite e PostgreSQL 1568 test, concorrenza 13, frontend
  199. Pint pulito; il frontend non cambia.
- **In CI**, sul commit `347c6dc` (annotato dal 9.1, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1568 test e i 13 di
  concorrenza; `:347c6dc…` è su GHCR.

*Completato quando* (il piano non lo diceva: sono i suoi test)
- **4 processi × 25 vendite: zero fallimenti, numeri unici e contigui:**
  `test_four_tills_selling_25_carts_each_lose_no_sale`.
- **Stesso UUID mentre il primo è in corso: un ordine, nessun buco:**
  `test_the_same_cart_sent_again_while_the_first_is_running_takes_no_number`.
- **Prima vendita concorrente senza riga di contatore:**
  `test_the_first_sales_of_an_event_at_the_same_moment_all_go_through`.
- **Un ordine che scavalca il contatore non blocca:**
  `test_an_order_that_bypassed_the_counter_does_not_block_the_next_sale`.
- **Ordini 1..N di prima: la vendita dopo ha N+1; un evento vuoto parte da
  1:** `test_orders_from_before_the_counter_go_on_from_their_last_number` e
  `test_an_event_without_orders_starts_from_1`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy con la migrazione, fuori dalle fasi
  di servizio e prima di un evento con due o più casse. Tra la migrazione
  e il cambio dei container la versione vecchia vende ancora con il
  massimo + 1, senza contatore; la nuova riparte dal massimo. Lo stesso
  vale dopo un rollback (2.2b).

*Deviazioni dal piano*
1. **Niente più `createOrFirst`.** Sotto il lock le vendite dello stesso
   evento sono in fila, e il ricontrollo trova l'ordine del primo invio:
   era il caso coperto dal savepoint del 4.1. Restava solo lo stesso
   carrello in due eventi nello stesso istante, che una cassa non manda,
   perché un carrello è di un evento. Se capitasse, il secondo invio
   avrebbe un errore, e il suo nuovo tentativo ritroverebbe l'ordine. Un
   meccanismo solo si legge e si prova meglio. D41 resta rispettata:
   nessun `try/catch`, e l'unico conflitto gestito è l'ON CONFLICT della
   riga del contatore.
2. **I casi senza concorrenza sono nella suite principale.** Il piano
   metteva tutti i test nel gruppo `pgsql`. Gli ordini di prima, l'evento
   vuoto e l'ordine che scavalca il contatore non hanno bisogno di
   processi in parallelo: girano su SQLite e PostgreSQL a ogni push.
3. **Cinque test in più:**
   - «un numero non torna», che è la ragione per tenere `last_number` nel
     calcolo: sotto il lock basterebbe il massimo degli ordini;
   - «il contatore va con il suo evento» (le mutazioni);
   - «ogni evento conta i suoi ordini»;
   - «una vendita rifiutata» e «un carrello rimandato» non prendono un
     numero.

**Il piano originale**

- *Cosa:*
  - tabella `event_order_counters` (`event_id` come PK, `last_number`);
  - nella transazione: `insertOrIgnore` della riga (ON CONFLICT DO NOTHING),
    poi `lockForUpdate`, poi **un nuovo controllo del `client_uuid`** (in read
    committed la riga del primo invio, già confermata, è visibile). Solo se
    l'ordine non esiste, numero = `max(last_number, max(orders.number)
    dell'evento) + 1`, calcolato dentro il lock, e aggiornamento del
    contatore;
  - nessun backfill: il calcolo si autoripara se una versione precedente ha
    venduto dopo la migrazione (§4), quindi non c'è una migrazione di dati.
- *Caso reale:* nella sagra del maintainer vendono 2 casse in contemporanea.
- *Test* (gruppo `pgsql`):
  - 4 processi × 25 vendite con UUID distinti → **zero** fallimenti, numeri
    unici e contigui. Oggi la stessa prova perde dal 6 al 9% delle vendite
    (13% con 8 processi) ✅;
  - due processi con lo **stesso** UUID, il secondo mentre il primo è ancora
    in corso → un solo ordine e nessun buco nella numerazione;
  - prima vendita concorrente su un evento senza riga di contatore → zero
    fallimenti;
  - un ordine inserito con max+1 scavalcando il contatore non blocca le
    vendite successive;
  - un evento con ordini 1..N creati prima della migrazione → la vendita
    successiva ha numero N+1; un evento senza ordini parte da 1.

**4.3 — Risposta leggera e sessione scaduta ✔ fatto (10/12/2026, la prova in
staging da fare)** · Dipende da: 4.1, 0.12 · Stima: 1 giorno

**Esito.**
- **Dopo una vendita tornano solo gli ordini.** La cassa chiede `orders` e il
  server calcola solo quelli: 13 query, con 1 cassa come con 10. Prima ne
  servivano 20 con una cassa e 38 con dieci. Anche la pagina intera non
  cresce più con le casse: 30 query con 1 e con 10, prima 30 e 48.
- **Una sessione scaduta non ferma più la vendita.** Al 419 la cassa non
  mostra il modale: tiene il carrello e il suo id in `localStorage`, ricarica
  la pagina e lo rimanda. L'ordine è uno solo, grazie all'id del 4.1.
  - Se la sessione nuova ha perso la cassa scelta, prima la riseleziona.
  - Se per entrare serve di nuovo la password, la vendita parte appena si
    torna in cassa.
- **Una vendita rifiutata non svuota più il carrello, e dice perché.**
  Nel browser, sul codice di prima, il carrello spariva senza messaggio
  (vedi le deviazioni).
- **Test.** 5 PHP nuovi e 14 Vitest. Le suite: SQLite e PostgreSQL 1481
  test, concorrenza 9, frontend 139.

*Codice*
- **`OrderController::index`:**
  - le prop sono closure: Inertia calcola solo quelle che la richiesta
    chiede. Evento, casse e cassa corrente restano calcolati prima, perché
    servono agli ordini (una query per le casse);
  - `tillRows()`: i menu di tutte le casse in una query (eager load), e le
    aree del responsabile lette una volta (`managedAreaIds()`), non una
    `managesArea()` per cassa;
  - `sellable()` e `orderRows()` raccolgono il resto, com'era. Il controllo
    sul pagamento resta uno per cassa, non per ordine.
- **`RegisterOrder`:** un messaggio italiano per un prodotto spento o tolto
  dal menù della cassa mentre si vendeva.
- **`resources/js/lib/pendingSale.ts`:**
  - `savePendingSale()` scrive evento, cassa, id, righe e ora;
  - `takePendingSale()` la legge e la toglie in ogni caso, così parte al più
    una volta. La restituisce solo se è dello stesso evento, intera e di
    meno di 10 minuti;
  - `reloadPage()` è separata per poterla sostituire nei test;
  - ogni accesso allo storage è in un try/catch: in navigazione privata, o
    a storage pieno, può lanciare.
- **`Cassa.vue`:**
  - `checkout` con `only: ['orders']` e `preserveState: true`;
  - l'errore della vendita sotto «Incassa»;
  - per la durata della vendita un listener `invalid`: su un 419 annulla il
    modale, salva la vendita e ricarica la pagina. Le altre risposte che non
    sono di Inertia (un 500) restano a Inertia;
  - al montaggio, la vendita in sospeso rimette carrello e id prima del
    `watch`, che così non li rinnova. Poi parte: subito se la cassa è la
    stessa, dopo averla riselezionata se la sessione nuova l'ha persa. Se
    la cassa nel frattempo è stata eliminata, il carrello torna ma non
    parte.

*Prima del cambio*
- I test «prima del cambio» del blocco, scritti con il 4.1, passano senza
  modifiche.
- **Nel browser, sul codice di prima** (Chromium, `php artisan serve` su un
  database di prova):
  - un prodotto spento mentre era nel carrello: «Incassa» svuota il
    carrello, nessun messaggio, nessun ordine;
  - la sessione scaduta (la sua riga cancellata da `sessions`): «Incassa»
    apre il modale con la pagina del 419, nessun ordine.

*Test nuovi*
- **`CassaReloadTest`** (4), come responsabile, con gli header di Inertia
  per il ricaricamento parziale di `orders`:
  - le prop sono esattamente `[errors, orders]`, e nessuna query legge
    prodotti, menu o aree;
  - le query sono le stesse con 1 e con 10 casse, e meno della pagina
    intera;
  - le query sono le stesse con 3 e con 30 ordini;
  - la pagina intera costa lo stesso con 1 e con 10 casse, e ha ancora i
    menu e chi configura ogni cassa.
- **`CassaTest`:** un prodotto spento, in un evento senza casse, e uno
  attivo ma fuori dal menù della cassa sono rifiutati con il messaggio
  italiano.
- **Vitest, `Cassa.test.ts`** (9):
  - `checkout` con `only: ['orders']` e `preserveState: true`;
  - una vendita rifiutata mostra il motivo, tiene il carrello, e il motivo
    sparisce al nuovo tentativo;
  - sessione scaduta: dopo un 419 simulato carrello e UUID sono in
    `localStorage`, il modale è annullato e la pagina ricaricata; la pagina
    nuova rimanda la vendita con lo stesso UUID;
  - un 500 resta a Inertia; il listener si toglie a vendita finita; si
    ricarica anche se lo storage lancia;
  - la cassa persa si riseleziona e poi la vendita parte; con la cassa
    eliminata il carrello torna e non parte; la vendita di un altro evento
    resta fuori.
- **Vitest, `pendingSale.test.ts`** (5): una volta sola; i 10 minuti, e
  niente vendite «dal futuro»; un altro evento; ciò che non è una vendita
  intera; lo storage che lancia.
- **Sul codice di prima** falliscono 3 dei 4 test di `CassaReloadTest`
  (passa quello sui 30 ordini, che protegge il controllo per cassa del
  codice di prima), il test del messaggio e 7 dei 9 Vitest della cassa
  (passano i due che chiedono di non intervenire: il 500 e il listener
  tolto). Verificato.

*Verifiche (in locale)*
- **Nel browser, sul codice nuovo**, con la sessione scaduta simulata:
  - con il cookie remember: un ordine, nessun modale, il carrello vuoto;
  - con la seconda cassa scelta: l'ordine è della seconda cassa, e la
    pagina torna su quella;
  - senza cookie remember: il 419 porta al login con la vendita salvata;
    dopo il login si torna in cassa e parte un ordine solo;
  - un prodotto spento: il carrello resta, con il messaggio;
  - dopo una vendita la GET che segue risponde con le sole `errors` e
    `orders`.
- **Mutazioni: 31 su 31 uccise**, le PHP su SQLite e PostgreSQL:
  - `tills`, `listino`, `areas` o `products` calcolate anche nel
    ricaricamento parziale: il test che non vuole letture di prodotti, menu
    o aree;
  - il menu letto cassa per cassa, le aree del responsabile lette cassa per
    cassa, o i menu senza eager load: la pagina intera con 10 casse;
  - la cache del pagamento per valore: i 30 ordini;
  - senza uno dei due messaggi italiani: il test del messaggio. Per
    `exists` ho dovuto riscriverlo: con una cassa, un prodotto spento esce
    anche dalla regola `in`, e il messaggio arrivava comunque. Ora la prima
    vendita è in un evento senza casse;
  - nel frontend (21):
    - in `Cassa.vue`: senza `only`, senza `preserveState`, senza
      `onError`, l'errore non azzerato, senza `preventDefault`, ogni stato
      al posto del solo 419, la vendita non salvata, nessun ricaricamento,
      il listener mai tolto, carrello o id non rimessi, nessun invio
      automatico, la cassa non riselezionata o riselezionata senza
      `preserveState`, una cassa eliminata riselezionata comunque;
    - in `pendingSale.ts`: senza i 10 minuti, le vendite «dal futuro», un
      evento qualunque, la vendita lasciata nello storage, un carrello
      vuoto accettato, `setItem` senza try/catch.
- **Due errori miei**, presi prima del commit:
  - nel refactor la cache del controllo sul pagamento era finita in una
    arrow function, che cattura per valore: una query per ordine. L'ha
    mostrato il confronto delle query, e ora lo copre il test dei 30
    ordini;
  - senza evento le casse erano un `collect()` semplice, senza `load()`:
    500 per un organizzatore senza eventi. L'ha preso la matrice degli
    accessi (`GET cassa · stranger`).
- **Le suite:** SQLite e PostgreSQL 1481 test, concorrenza 9, frontend
  139. Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `d2ec232` (annotato dal 4.4, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1481 test e i 9 di
  concorrenza; `:d2ec232…` è su GHCR.

*Completato quando*
- **«Incassa» dopo una sessione scaduta produce un solo ordine e nessun
  modale:** provato in locale nel browser, cancellando la riga della
  sessione, che per Laravel equivale alla sessione scaduta. Anche con due
  casse e senza cookie remember.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** la prova in staging con `SESSION_LIFETIME=1` e
  «Incassa» dopo due minuti; il deploy.

*Deviazioni dal piano*
1. **`preserveState: true` sulla vendita.** Inertia 2 rimonta la pagina a
   ogni risposta, se non glielo si chiede. Nel browser una vendita
   rifiutata svuotava il carrello, e l'id del 4.1 serviva solo per le
   risposte perse in rete. Ora il carrello resta.
2. **L'errore della vendita si vede.** La cassa non mostrava nessun errore
   della vendita, e il locale è `en` senza file di lingua: un prodotto
   spento avrebbe detto «The selected items.1.product_id is invalid.». C'è
   un messaggio italiano in `RegisterOrder`, e la cassa mostra il primo
   errore sotto «Incassa».
3. **La cassa riselezionata.** La sessione nuova torna alla prima cassa
   dell'evento. Con due casse, la vendita rimandata sarebbe finita alla
   cassa sbagliata, o rifiutata dal suo menù. Prima di rimandarla la pagina
   riseleziona la cassa salvata.
4. **I limiti della vendita salvata:** dello stesso evento, di meno di 10
   minuti, letta una volta sola. Oltre, il cliente se n'è andato o la
   vendita è stata battuta di nuovo, e rimandarla farebbe un doppio.
5. **Il ricaricamento è completo,** non un `router.reload()` di Inertia: è
   l'unica strada che copre anche il login di nuovo. Laravel ricorda
   `/cassa` e ci torna dopo il login.
6. **Tre test in più:** la pagina intera con 1 e con 10 casse (i menu senza
   una query per cassa), i 30 ordini, e nessuna lettura di prodotti, menu o
   aree nel ricaricamento parziale. Senza quest'ultimo, una sola prop
   tornata eager non cambierebbe il conteggio tra 1 e 10 casse.
7. **Solo la vendita.** Gli altri pulsanti della pagina (pagato, scelta
   della cassa, listino) mostrano ancora il modale su un 419: non perdono
   niente, e basta ricaricare.

**Il piano originale**

- *Cosa:*
  - dopo una vendita si ricaricano solo `orders` (`only: ['orders']`), e le
    props di `index` diventano closure, così un ricaricamento parziale non le
    calcola tutte;
  - menu delle casse caricati senza una query per cassa;
  - su un 419 si ricarica la pagina conservando carrello e UUID in
    `localStorage`, e si riprova.
- *Test:*
  - Vitest: `checkout` chiama `router.post` con `only: ['orders']`;
  - `GET /cassa` come responsabile con gli header di ricaricamento parziale
    (`X-Inertia`, `X-Inertia-Version`, `X-Inertia-Partial-Component:
    Manage/Cassa`, `X-Inertia-Partial-Data: orders`) → le props sono
    esattamente `[errors, orders]`, e il numero di query è uguale con 1 e con
    10 casse e minore di quello della GET completa (oggi 21 contro 31 con 3
    casse);
  - Vitest: dopo un 419 simulato carrello e UUID restano in `localStorage` e
    il nuovo tentativo usa lo stesso UUID.
- *Completato quando:* in staging con `SESSION_LIFETIME=1`, "Incassa" dopo due
  minuti di inattività produce un solo ordine e nessun modale.

**4.4 — Traccia dei pagamenti e riepilogo per cassa ✔ fatto (12/12/2026)** ·
Dipende da: 4.1, 1.1, 0.10 · Decisione: D29, D32 · Stima: 1 giorno

**Esito.**
- **Ogni pagamento ha un autore.** Un ordine pagato alla cassa registra chi
  ha incassato e quando (`paid_at`, `paid_by`). Ogni cambio dopo la vendita
  lascia una riga in `order_payment_changes` con l'autore e il pagamento
  com'è dopo il cambio: pagato o da pagare, e metodo.
- **Il metodo di pagamento.** Sopra «Incassa» si sceglie contanti, carta o
  misto; parte da contanti e ci torna dopo ogni vendita. Chi gestisce la
  cassa lo corregge dalla lista degli ordini.
- **La modalità affiancata (D32).** Un interruttore nelle impostazioni
  dell'organizzazione: se lo scontrino lo emette il registratore
  dell'associazione, la cassa chiede il suo numero, facoltativo, e lo salva
  con l'ordine.
- **Il riepilogo per cassa e per serata**, in `/cassa/riepilogo`, per
  l'organizzatore: ordini, pagato, da pagare, pagato per metodo e cambi di
  pagamento. Una tabella per serata, una riga per cassa; si stampa. Una
  serata finisce alle 5 del mattino.
- **«Documento non fiscale»** su cassa, comande e riepilogo.
- **Test.** 19 PHP nuovi, 1 di concorrenza e 23 Vitest. Le suite:
  SQLite e PostgreSQL 1506 test, concorrenza 10, frontend 162.

*Codice*
- **La migrazione** `2026_12_12_000001_track_order_payments`, additiva:
  - su `orders`: `paid_at` (`timestamp`, ora locale come `created_at`,
    D36), `paid_by` (verso `people`, `nullOnDelete`) e `receipt_number`
    (50 caratteri);
  - la tabella `order_payment_changes`: `tenant_id`, `order_id`, `paid`,
    `payment_method`, `person_id` nullable, `created_at`. La colonna
    `device_id` arriva con l'11.2.
- **`App\Enums\PaymentMethod`:** contanti, carta, misto, con le etichette.
  La colonna `payment_method` resta una stringa, com'era dallo 0.10.
- **`RegisterOrder`:** valida il metodo (l'enum) e il numero dello
  scontrino, con i messaggi italiani. Un ordine che nasce pagato ha
  `paid_at` e `paid_by` del cassiere; uno da pagare li ha vuoti.
- **`App\Actions\ChangeOrderPayment`** (D23), nuova:
  - `allows()` è la regola dell'1.1, spostata dal controller, più il
    controllo che l'ordine sia della stessa associazione;
  - `__invoke()` cambia `paid`, il metodo o entrambi. Legge l'ordine con
    `lockForUpdate()`: una richiesta che non cambia niente, come il secondo
    di due tocchi, non scrive niente. Se cambia `paid`, aggiorna `paid_at` e
    `paid_by` (adesso e l'autore, oppure vuoti); un metodo corretto lascia
    com'era chi ha incassato. Poi scrive la riga del cambio.
- **`OrderController`:** `update` passa dall'Action; `store` passa metodo e
  scontrino; le righe degli ordini hanno `paymentMethod` e `receiptNumber`;
  due prop nuove, `externalReceipts` e `paymentMethods`.
- **`OrderSummaryController`**, nuovo, e la rotta `orders.summary`, nel
  gruppo dell'organizzatore con il modulo Ordini. Conta in centesimi, così
  i totali tornano al centesimo.
- **`OrganizationController`:** l'impostazione `external_receipts`. Un
  modulo che non la manda la lascia com'è.
- **Il frontend:**
  - `Cassa.vue`: il metodo sopra «Incassa»; il numero dello scontrino se
    l'organizzazione lo usa; nella lista il metodo, un `select` per chi
    gestisce la cassa, e il numero dello scontrino; il link al riepilogo
    per l'organizzatore. Pagato, da pagare e metodo ricaricano solo gli
    ordini e tengono lo stato, come la vendita del 4.3;
  - la vendita salvata del 4.3 tiene anche metodo e scontrino;
  - `CassaSummary.vue`, nuova; `Organization.vue`, l'interruttore;
    `Comande.vue`, la scritta.
- **Il resto:** le quattro classi nuove nella lista del modulo ordini di
  `Modules.php`; D23 (l'elenco delle Action), D29 e D32: lo stato.

*Test nuovi*
- **`OrderPaymentTest`** (15):
  - una vendita pagata ha `paid_by` uguale al cassiere e `paid_at` adesso,
    e nessuna riga di cambio; una da pagare non ha né l'uno né l'altro;
  - il metodo è salvato, contanti se manca; uno sconosciuto è rifiutato con
    il messaggio italiano;
  - il numero dello scontrino è salvato, al massimo 50 caratteri;
  - la cassa mostra metodo e scontrino di ogni ordine;
  - da pagato a da pagare e di nuovo pagato: due righe, ognuna con il suo
    autore, e `paid_at`/`paid_by` che seguono;
  - un metodo corretto è un cambio, e lascia chi ha incassato;
  - `paid` e metodo insieme fanno una riga sola;
  - chiedere ciò che c'è già non scrive niente;
  - senza `paid` né metodo, o con valori sbagliati, il messaggio italiano;
  - l'Action rifiuta un organizzatore di un'altra associazione, e segue
    l'area della cassa come l'1.1;
  - l'interruttore dell'organizzazione accende e spegne il numero dello
    scontrino in cassa.
- **`CassaSummaryTest`** (4), su dati di factory: due casse, due serate e
  ordini senza cassa; un ordine alle 00:30 e uno alle 04:59 vanno nella
  serata prima, uno alle 05:00 nella sua; metodi, da pagare, cambi e somme
  al centesimo (0,10 + 0,20); un altro evento resta fuori; un evento senza
  ordini; un organizzatore senza eventi.
- **`OrderPaymentRaceTest`** (concorrenza): 4 processi segnano da pagare
  gli stessi 20 ordini. Ognuno aspetta tra la lettura e la scrittura: senza
  il lock tutti leggerebbero «pagato». Risultato: 20 righe, una per ordine.
- **Vitest:**
  - `Cassa.test.ts` (14): il metodo (contanti all'inizio, quello
    scelto nella vendita, di nuovo contanti dopo, invariato dopo un
    errore); lo stesso id del carrello se cambia solo il metodo; il numero
    dello scontrino (nascosto senza l'impostazione, pulito degli spazi,
    vuoto dopo la vendita, `null` se vuoto); metodo e scontrino attraverso
    il ricaricamento del 4.3, e una vendita salvata prima del 4.4 che parte
    in contanti; il `select` del metodo; il metodo per gli altri solo sugli
    ordini pagati; lo scontrino nella lista; pagato senza perdere il
    carrello; la scritta; il link solo per l'organizzatore;
  - `CassaSummary.test.ts` (6): le tabelle, i nomi delle serate, i totali
    dell'evento, la scritta e la stampa, nessun ordine, nessun evento;
  - `Organization.test.ts` (2), nuovo: l'interruttore;
  - `Comande.test.ts` (1): la scritta.

*Test aggiornati*
- **`CassaTest::test_the_pos_props_shape`:** le prop `externalReceipts` e
  `paymentMethods`, e metodo e scontrino nella riga dell'ordine.
- **`CassaReloadTest`:** ogni richiesta usa il responsabile riletto dal
  database (`fresh()`). Con lo stesso oggetto, dalla seconda richiesta la
  relazione `tenant` era già caricata, e la pagina intera costava una query
  in meno: 30 contro 31.
- **`Cassa.test.ts`:** il payload della vendita ha `payment_method` e
  `receipt_number`; pagato e da pagare con `only` e `preserveState`.
- **Le matrici:** la riga `GET cassa/riepilogo` in `ModuleAccessMatrixTest`
  (200 solo all'organizzatore); un cambio di pagamento nel fixture di
  `TwoTenants`, e `order_payment_changes` tra i tipi che lo snapshot deve
  avere; `cassa/riepilogo` tra le pagine che l'organizzatore di
  `ListingIsolationTest` deve aprire.

- **Sul codice di prima** (il codice messo da parte con `git stash`, i test
  di adesso):
  - falliscono 14 dei 15 test di `OrderPaymentTest`. Passa quello della
    vendita da pagare: sul codice di prima `paid_at` e `paid_by` non
    esistono, quindi sono vuoti;
  - falliscono i 4 di `CassaSummaryTest`, il test delle prop di
    `CassaTest` e le 6 righe nuove della matrice dei moduli;
  - falliscono tutti i test tra associazioni (`CrossTenantMatrixTest`,
    `ListingIsolationTest`), ma solo perché il fixture crea un
    `OrderPaymentChange`;
  - `CassaReloadTest` passa: `fresh()` serve al codice nuovo, dove la
    pagina legge l'impostazione dell'organizzazione;
  - Vitest: falliscono 13 dei 14 test nuovi della cassa (passa «nessun
    numero di scontrino senza l'impostazione») e i 2 aggiornati, i test
    nuovi di `Organization.test.ts` e di `Comande.test.ts`, e
    `CassaSummary.test.ts` non trova la pagina.

  Verificato.

*Verifiche (in locale)*
- **La migrazione** avanti, indietro e di nuovo avanti, su SQLite e su
  PostgreSQL.
- **Mutazioni: 71 su 71 uccise**, le PHP su SQLite e PostgreSQL:
  - in `RegisterOrder` (10): chi ha incassato e l'ora sempre messi o mai
    messi; il metodo ignorato o non validato; il numero dello scontrino non
    salvato o con un altro limite; senza uno dei due messaggi;
  - in `ChangeOrderPayment` (15):
    - senza il controllo dell'associazione;
    - una richiesta che non cambia niente registrata;
    - un metodo corretto che toglie il «pagato», o ignorato;
    - chi ha incassato o l'ora non aggiornati, o una correzione del metodo
      che cambia chi ha incassato;
    - nessuna riga, una riga senza autore, con il `paid` di prima o
      sempre in contanti;
    - senza il messaggio;
    - la cassa senza area o l'ordine senza cassa aperti a tutti;
    - **senza il lock**: lo prende `OrderPaymentRaceTest`;
  - in `OrderController` (6): l'impostazione sempre spenta; metodo o
    scontrino tolti dalla riga dell'ordine, dalla vendita o dal cambio;
  - nel riepilogo (9): la serata che finisce alle 4 o alle 6; il metodo
    sommato anche sugli ordini da pagare; nessun cambio; le casse non
    ordinate, o «Senza cassa» per prima; le serate non ordinate; gli ordini
    di tutta l'associazione; il pagato al posto del da pagare;
  - nelle impostazioni (4): non salvata, qualunque valore, spenta da un
    modulo che non la manda, sempre spenta nella pagina;
  - nel frontend (27): in `Cassa.vue` il metodo non inviato o non
    riportato a contanti; lo scontrino non svuotato, non pulito, inviato
    vuoto, o il campo sempre visibile; il metodo che rinnova l'id del
    carrello; metodo o scontrino persi nella vendita salvata; pagato e
    metodo senza `preserveState` o senza `only`; il `select` che manda
    `paid`, o visibile a tutti; il metodo per gli altri anche sugli ordini
    da pagare; lo scontrino non elencato; il link per tutti; senza la
    scritta. In `CassaSummary.vue`: senza la scritta, senza la stampa, la
    stampa anche senza ordini, il totale della serata con una cassa sola,
    senza «Senza cassa», i metodi dell'evento sbagliati, il pagato al posto
    del da pagare. La scritta in `Comande.vue`; l'interruttore in
    `Organization.vue`.
- **Due correzioni durante le mutazioni:**
  - «serate non ordinate» sopravviveva su SQLite. SQLite legge gli ordini
    dall'indice `(event_id, number)`, e la factory dà numeri a caso: a
    volte venerdì era già primo. Ora il test numera gli ordini nell'ordine
    in cui li crea;
  - la prima versione di «`select` per tutti» rompeva la compilazione del
    template (un `v-else-if` senza `v-if`), quindi non provava niente.
    Ora è `v-if="true"`.
- **Nel browser** (Chromium a 390 px, `php artisan serve` su un database
  di prova):
  - l'interruttore nelle impostazioni si salva;
  - una vendita con carta e scontrino « 0042-0017 » salva `card` e il
    numero senza spazi, con chi ha incassato e l'ora; poi la cassa torna su
    contanti, con il campo vuoto;
  - con un carrello in corso, la correzione a «Misto» e il badge «Pagato»
    → «Da pagare» lasciano il carrello, e scrivono due righe di cambio con
    l'autore;
  - il riepilogo, dal link, ha la riga della cassa, e la pagina non scorre
    in orizzontale: scorre solo la tabella, nel suo riquadro. L'intestazione
    «Da pagare» andava a capo; ora resta su una riga.
- **Le suite:** SQLite e PostgreSQL 1506 test, concorrenza 10, frontend
  162. Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `66ad6f7` (annotato dal 4.6, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1506 test e i 10 di
  concorrenza, compreso quello nuovo; `:66ad6f7…` è su GHCR.

*Completato quando*
- **Un ordine creato pagato ha `paid_by` uguale al cassiere:**
  `test_a_paid_sale_records_the_cashier_and_the_time`.
- **Ogni cambio di `paid` lascia una riga con l'autore:**
  `test_marking_unpaid_and_paid_again_leaves_a_row_each_with_its_author`.
- **Il metodo di pagamento è salvato e sommato nel riepilogo:**
  `test_the_payment_method_is_saved_and_cash_is_the_default` e
  `test_it_adds_up_per_serata_per_till_and_per_method`.
- **Il riepilogo su dati di factory:** `CassaSummaryTest`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy, fuori dalle fasi di servizio. La
  migrazione è additiva: gli ordini di prima restano senza `paid_at` né
  `paid_by`.

*Deviazioni dal piano*
1. **La riga del cambio tiene anche il metodo.** Il piano aveva `order_id`,
   `paid`, `person_id` e `created_at`. Ho aggiunto `payment_method` e
   `tenant_id`: una correzione del metodo cambia ciò che il riepilogo somma
   per metodo, quindi è un cambio da tracciare come `paid`. `tenant_id`,
   come tutte le tabelle dell'associazione, la fa entrare negli snapshot
   dei test tra associazioni.
2. **Un'Action per il cambio (D23).** Il piano non la chiedeva. Il cambio
   ora scrive due tabelle, e avrà un secondo ingresso con il blocco 11
   (i dispositivi). La regola dell'1.1 si è spostata dal controller
   all'Action, con un controllo in più sull'associazione dell'ordine.
3. **Il lock e i doppi tocchi.** Due tocchi insieme sul badge, o su due
   tablet, avrebbero scritto due righe per un solo cambio. L'ordine si
   legge con `lockForUpdate()`, e una richiesta che non cambia niente non
   scrive. Lo prova `OrderPaymentRaceTest`.
4. **Una serata finisce alle 5 del mattino.** Il piano non diceva dove
   finisce una serata. Un ordine alle 00:30 è della sera prima, e un ordine
   sta nella serata in cui è stato battuto, anche se pagato dopo. La costante
   `SERATA_ENDS_AT_HOUR` è nel controller, e la pagina lo scrive.
5. **Lo scontrino è un'impostazione dell'organizzazione**, spenta di
   default: chi non certifica non vede il campo. Si scrive alla vendita, e
   dopo non si corregge: per correggerlo servirebbe un'altra traccia.
6. **Misto senza importi.** Un pagamento misto non dice quanto in contanti
   e quanto con carta: nel riepilogo è una colonna sua. Dividerlo
   chiederebbe due importi alla cassa per ogni vendita mista.
7. **Gli ordini di prima.** Niente riempimento di `paid_at` e `paid_by`
   (D41): `created_at` e `created_by` dicono già quando e chi ha battuto
   l'ordine, e il riepilogo non usa `paid_at`.
8. **Il metodo non rinnova l'id del carrello.** Se la prima vendita è
   passata in contanti e il cassiere cambia in carta e ritocca «Incassa»,
   torna l'ordine in contanti, che si corregge dalla lista. Rinnovare l'id
   farebbe un secondo ordine.
9. **Pagato e da pagare tengono il carrello.** Prima il badge ricaricava
   la pagina intera e la rimontava: un carrello in corso spariva. Ora,
   come la vendita del 4.3, ricarica solo gli ordini con `preserveState`.
10. **«Documento non fiscale»** su cassa, comande e riepilogo, le
    schermate che esistono. Non ci sono altre stampe: i tagliandi sono il
    4.7.

**Il piano originale**

- *Cosa:*
  - `paid_at` e `paid_by`, valorizzati anche in `RegisterOrder` quando
    l'ordine nasce pagato;
  - tabella `order_payment_changes` (`order_id`, `paid`, `person_id`
    nullable, `created_at`); la colonna `device_id` arriva con 11.2;
  - metodo di pagamento su ogni ordine: contanti, carta o misto (per chi
    certifica è un dato che l'Agenzia incrocia con il POS);
  - per chi certifica con uno strumento esterno, un campo facoltativo con il
    numero dello scontrino emesso fuori da Fieste (modalità affiancata, D32);
  - riepilogo per cassa e per serata (ordini, totale pagato e non pagato,
    per metodo di pagamento, cambi di pagamento), visibile all'organizzatore;
  - schermate e stampe della cassa marcate "documento non fiscale".

  È indipendente dal regime fiscale. La "chiusura serata" fiscale (A2)
  aspetta la risposta del commercialista (§9).
- *Test:* un ordine creato pagato ha `paid_by` uguale al cassiere; ogni cambio
  di `paid` lascia una riga con l'autore; il metodo di pagamento è salvato e
  sommato nel riepilogo; riepilogo su dati di factory.

**4.5 — Prova generale della cassa** · ADR-008 · Dipende da: 4.1-4.4, 4.7, 3.2;
più 1.1 e 7 per la modalità di ripiego, oppure 11 per la modalità dispositivo ·
Decisione: D30, D31 · Stima: mezza giornata
- *Cosa:* simulazione in staging con 2-3 casse, le stampanti reali e lo
  schermo cucina, rete rallentata e interruzioni, con l'account dedicato di
  D30 (o con i token di dispositivo, se il blocco 11 è stato fatto). Serve
  prima di sostituire la cassa a noleggio, non per gli eventi piccoli.
- *Completato quando* esiste una checklist firmata, nessun ordine risulta
  perso o duplicato e la telemetria di 3.2 ha registrato le interruzioni
  simulate.

**4.6 — Rendiconto per evento ✔ fatto (12/12/2026)** · ADR-008 · Dipende da: 4.4 · Decisione: D32 ·
Stima: 1 giorno

**Esito.**
- **Il rendiconto dell'evento**, in `/rendiconto`, per l'organizzatore:
  le entrate della cassa per serata e per metodo di pagamento, le uscite
  delle forniture, i totali e il saldo. Si scarica in CSV e in PDF, con
  «Documento non fiscale».
- **Lo compone il core, con quello che danno i moduli (D3).** Il core
  chiede il rendiconto con l'evento `StatementRequested`: il modulo Ordini
  aggiunge le entrate, il modulo Forniture le uscite, ciascuno solo se è
  attivo sull'evento. Nessuno dei due legge l'altro. Un evento senza
  Forniture ha solo le entrate, uno senza Ordini solo le uscite; senza
  nessuno dei due la pagina dice di attivarne uno.
- **Le entrate sono gli ordini pagati**, una riga per serata e per
  metodo. Gli ordini ancora da pagare restano fuori, e una nota dice quanti
  sono e per quanto.
- **Le uscite sono le forniture con un costo**, una riga ciascuna, con
  data, descrizione, tipo e fornitore. Quelle senza costo (prestiti,
  regali) restano fuori, contate in una nota.
- **Il CSV si apre in un Excel italiano così com'è:** punto e virgola,
  virgola decimale, date gg/mm/aaaa, BOM UTF-8. Un testo che comincia come
  una formula prende un apostrofo davanti.
- **Il PDF**, A4, con `dompdf/dompdf`: importi all'italiana, i font DejaVu
  incorporati, niente risorse remote né script.
- **Test.** 15 PHP nuovi e 7 Vitest; aggiornati il menu, l'isolamento tra
  associazioni e il riepilogo del 4.4. Le suite: SQLite e PostgreSQL
  1521 test, concorrenza 10, frontend 169.

*Codice*
- **Il core**, in `app/Support/Statement/`:
  - `EventStatement::for($event)` lancia `StatementRequested`, mette le
    entrate prima delle uscite e somma entrate, uscite e saldo in
    centesimi;
  - `StatementSection` (tipo, titolo, righe, note), `StatementLine` (data,
    voce, dettaglio, centesimi) e `Kind` (entrata o uscita);
  - `StatementCsv`, e `StatementPdf` con la vista Blade `statement/pdf`;
  - `Amount` scrive i centesimi per la pagina (`1234.50`), per il foglio
    di calcolo (`1234,50`) e per la stampa (`1.234,50`).
- **`App\Events\StatementRequested`**, accanto a `EditionReplicated`:
  l'evento, e le sezioni che i moduli aggiungono.
- **I moduli:** `OrdersServiceProvider` aggiunge «Entrate della cassa»,
  `SuppliesServiceProvider` «Uscite: forniture». Ognuno controlla il suo
  flag sull'evento.
- **`StatementController`** e le rotte `statement.show`, `statement.csv` e
  `statement.pdf`, nel gruppo dell'organizzatore e senza il middleware di
  un modulo: il rendiconto è del core. Senza un evento la pagina lo dice e
  i file rispondono 404. I file si chiamano `rendiconto-<evento>.csv` e
  `.pdf`, con il nome dell'evento in minuscolo e con i trattini. Sono
  risposte normali, non in streaming.
- **La serata è di `Order`:** la regola delle 5 del mattino del 4.4 passa
  da `OrderSummaryController` al modello (`SERATA_ENDS_AT_HOUR`,
  `serataOf()`, `serata()`), perché ora la usano in due.
- **`SupplyType::label()`:** Acquisto, Noleggio, Prestito.
- **Il frontend:** `Manage/Statement.vue`, nuova: i tre totali, una
  tabella per sezione con il dettaglio sotto la voce (tre colonne, che
  stanno in un telefono), le note, «Scarica CSV» e «Scarica PDF». La voce
  «Rendiconto» nel menu dell'organizzatore, se è attivo Forniture o
  Ordini.
- **La dipendenza:** `dompdf/dompdf` 3.1.6, a versione esatta. Porta
  `dompdf/php-font-lib` 1.0.2, `dompdf/php-svg-lib` 1.0.2,
  `sabberworm/php-css-parser` 9.5.0 e `masterminds/html5` 2.12.0.
  - Verificata: il comando d'installazione è quello del README del
    progetto, e il commit che Packagist dà per la 3.1.6 è quello del tag
    v3.1.6 su GitHub.
  - `masterminds/html5` è alla 2.12.0 perché la 2.13.0 aveva 4 giorni.
  - È PHP puro: niente binari, niente servizi. Le opzioni tengono spenti
    risorse remote, PHP e JavaScript nella pagina; la cache dei font va in
    `storage/framework/cache/dompdf`.
- **Lo smoke dell'immagine** (`boot.sh`) genera un PDF nel container.
  dompdf vuole `ext-dom` e `ext-mbstring`, e il `composer install` del
  Dockerfile salta il controllo della piattaforma.

*Test nuovi*
- **`StatementTest`** (15), su dati di factory:
  - i totali: due serate con un ordine alle 00:30 nella serata prima, tre
    metodi, somme al centesimo (0,10 + 0,20, e importi come 1,15 o 19,99
    che troncati perderebbero un centesimo); due ordini da pagare nella
    nota; tre forniture con un costo, in ordine di data, quella senza data
    in fondo, con tipo e fornitore; un prestito senza costo e un regalo a
    zero nella nota; il saldo negativo;
  - le due note al singolare;
  - un evento senza Forniture ha solo le entrate, anche nel CSV; uno senza
    Ordini solo le uscite; uno senza nessuno dei due è vuoto, e i file si
    scaricano lo stesso;
  - un terzo modulo che aggiunge un'entrata dopo le Forniture la vede
    prima delle uscite;
  - un'altra edizione dell'associazione e un'altra associazione restano
    fuori, anche chiedendo per id l'evento dell'altra: nella pagina, nel
    CSV e nell'HTML del PDF;
  - il CSV: tipo, nome del file, BOM, intestazione, separatori, date,
    virgola decimale, totali e saldo. Le formule scritte dall'associazione
    (nel nome dell'evento, in una fornitura, in un fornitore; con `=`,
    `+`, `-`, `@` e la tabulazione) restano testo; un importo negativo
    resta un numero;
  - le stesse formule in una sezione di un altro modulo, nel titolo, nella
    voce, nel dettaglio e nella nota, restano testo;
  - il PDF: tipo, nome del file, `%PDF-` e il titolo con il nome
    dell'evento (il testo è compresso, il titolo no); l'HTML con la
    scritta, il nome dell'evento, le date,
    «senza data», l'escape, gli importi all'italiana e il saldo; le
    opzioni di dompdf;
  - un responsabile e un volontario ricevono 403 sulle tre rotte;
  - senza un evento la pagina lo dice e i file rispondono 404.
- **`Statement.test.ts`** (7): le tabelle con il dettaglio sotto la voce,
  e niente se manca; i totali all'italiana; il saldo in rosso solo se
  negativo; i due link; una sezione senza righe, nessun modulo, nessun
  evento.

*Test aggiornati*
- **`AppSidebar.test.ts`:** «Rendiconto» nel menu dell'organizzatore con
  Forniture o Ordini, in fondo alle voci dell'evento; mai in quello del
  responsabile, né senza quei due moduli.
- **`ListingIsolationTest`:** l'organizzatore deve aprire anche
  `rendiconto`, `rendiconto/csv` e `rendiconto/pdf`. Il CSV è testo, quindi
  il controllo sui dati dell'altra associazione vale anche lì; il PDF è
  compresso, e lo copre `StatementTest` sull'HTML.
- **`CassaSummaryTest`:** usa `Order::serataOf()` al posto del metodo del
  controller.

- **Sul codice di prima** (il codice messo da parte con `git stash`, i test
  di adesso):
  - falliscono i 15 test di `StatementTest`: rotte e classi non esistono;
  - fallisce l'organizzatore di `ListingIsolationTest`, che non apre le tre
    pagine nuove;
  - fallisce `CassaSummaryTest::test_the_serata_ends_at_five_in_the_morning`,
    ma solo perché `Order::serataOf()` non c'era: gli altri 3 passano;
  - Vitest: `Statement.test.ts` non trova la pagina; falliscono i 5 casi
    del menu dell'organizzatore con Forniture o Ordini.

  Verificato.

*Verifiche (in locale)*
- **Nessuna migrazione.**
- **Mutazioni: 87 su 87 uccise**, le PHP su SQLite e PostgreSQL:
  - nelle entrate (12): il flag del modulo ignorato; gli ordini di tutta
    l'associazione; gli ordini da pagare contati; il giorno di calendario
    al posto della serata; serate o metodi non ordinati; il metodo senza
    etichetta; i centesimi troncati; la nota assente, al singolare
    sbagliato o con la somma dei pagati; le entrate come uscite;
  - nelle uscite (12): il flag ignorato; tutta l'associazione; le
    forniture senza costo contate; quelle senza data per prime, o in ordine
    di inserimento; senza fornitore, tipo o data; i centesimi troncati; la
    nota assente o al singolare sbagliato; le uscite come entrate;
  - nel rendiconto (3) e negli importi (3): senza l'ordinamento; il saldo
    che somma; le somme che ignorano il tipo; i tre formati scambiati;
  - nel CSV (19): senza BOM, con la virgola, con `\n`, con le date ISO;
    niente neutralizzazione, oppure senza `-`, tabulazione, `@` o `+`, o
    anche a metà testo; senza la scritta, le note o il totale della
    sezione; nome, titolo, voce, dettaglio o nota non neutralizzati; il
    saldo al posto delle entrate;
  - nel PDF (6) e nella vista (6): risorse remote, PHP o JavaScript
    accesi; un altro font; la cache dei font in `vendor/`; un PDF senza la
    vista; la voce senza escape; senza la scritta, «senza data», le note o
    il nome dell'evento; il saldo al posto delle entrate;
  - nel controller (7) e nelle rotte (1): niente 404; il nome del file
    senza l'evento; il CSV come testo; il file aperto nel browser invece
    che scaricato; gli importi all'italiana nella pagina; senza le note; il
    saldo al posto delle entrate; le rotte aperte allo staff;
  - nella serata (2): finisce alle 4 o alle 6;
  - nel frontend (16): in `Statement.vue` un solo link per due file; gli
    importi senza il punto delle migliaia; il saldo mai o sempre in rosso;
    senza «Senza data», le note, il totale della sezione, «Nessuna voce.»
    o l'invito ad attivare un modulo; i link anche senza evento; il
    dettaglio nascosto, o la riga vuota quando manca. Nel menu: la voce
    per il responsabile, sempre, solo con Forniture o solo con Ordini.
- **Quattro correzioni durante le mutazioni:**
  - «centesimi troncati» sopravviveva: con gli importi del test (12,10,
    3,40…) troncare e arrotondare danno lo stesso numero. Ora ci sono
    1,15, 19,99 e 35,01, e i totali sono gli stessi di prima;
  - «`@` non neutralizzato» e «dettaglio non neutralizzato»
    sopravvivevano: il dettaglio di una fornitura comincia sempre con il
    tipo, quindi una formula non ci arriva mai in testa. Ora una fornitura
    si chiama `@SUM(A1)`, e un modulo finto mette formule in titolo, voce,
    dettaglio e nota;
  - «PDF senza la vista» sopravviveva: il test guardava solo `%PDF-`.
    Ora cerca il titolo, che dompdf scrive non compresso;
  - «senza il nome dell'evento» sopravviveva: il nome era anche nel
    `<title>`, e ora il test cerca il paragrafo. Qui è uscito anche un
    difetto dello script delle mutazioni: rimetteva il file con la data di
    modifica di prima, e Blade continuava a usare la vista compilata della
    mutazione. Ora lo script aggiorna la data; ho rifatto tutte le 87.
- **Il PDF**, aperto con `pdftotext` e come immagine: le tabelle, le
  note, i totali a destra, i font DejaVu incorporati, l'euro e le
  lettere accentate.
- **Nel browser** (Chromium, `php artisan serve` su un database di prova
  PostgreSQL):
  - una vendita fatta dalla cassa entra nel rendiconto, nella serata di
    oggi; un ordine da pagare resta nella nota;
  - la voce «Rendiconto» è nel menu; con i soli Turni sparisce, e la
    pagina dice di attivare un modulo; spento Forniture, restano le
    entrate;
  - «Scarica CSV» e «Scarica PDF» scaricano `rendiconto-sagra-qa-2027.csv`
    e `.pdf` restando sulla pagina. Nel CSV `'=SOMMA(A1:A3)` è testo; il
    PDF ha tabelle, note e totali;
  - a 390 px la pagina non scorreva in orizzontale, ma la tabella delle
    uscite sì: era più larga dello schermo, e l'importo restava fuori
    vista. Ora il dettaglio sta sotto la voce, e a 390 e a 1280 px le
    tabelle stanno nel loro riquadro.
- **Le suite:** SQLite e PostgreSQL 1521 test, concorrenza 10,
  frontend 169. Pint, ESLint, Prettier e shellcheck puliti; `npm run
  build` passa.
- **In CI**, sul commit `f7f3ba8` (annotato dal 3.2, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1521 test e i 10 di
  concorrenza; lo smoke dell'immagine genera il PDF; `:f7f3ba8…` è su GHCR.

*Completato quando*
- **Rendiconto esportabile in CSV e PDF per evento, con le entrate per
  giorno e metodo, le uscite delle Forniture e il saldo:**
  `test_it_adds_up_the_takings_the_expenses_and_the_balance`,
  `test_the_csv_opens_in_a_spreadsheet_set_to_italian` e
  `test_the_pdf_is_a_pdf_named_after_the_event`.
- **Totali su dati di factory:** lo stesso
  `test_it_adds_up_the_takings_the_expenses_and_the_balance`.
- **Un evento senza Forniture attivo esporta solo le entrate:**
  `test_an_event_without_supplies_exports_only_the_takings`.
- **Nessun dato di un altro tenant:**
  `test_only_the_current_events_and_associations_data_is_in_it` e
  `ListingIsolationTest`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - il deploy, fuori dalle fasi di servizio; non ci sono migrazioni;
  - far vedere CSV e PDF a chi tiene i conti dell'associazione, o al
    commercialista con le domande di D32. Il formato del rendiconto di una
    raccolta fondi non è fissato da Fieste: colonne e voci si cambiano
    facilmente;
  - decidere sul registro dei moduli (deviazione 2).

*Deviazioni dal piano*
1. **Un aggancio del core, non il core che legge i moduli.** Il piano non
   diceva chi legge ordini e forniture. Se li leggesse il core, nominerebbe
   le classi dei moduli, e `CoreModuleBoundaryTest` lo vieta (D3). Il core
   chiede con `StatementRequested` e i moduli rispondono, come per la
   replica con `EditionReplicated` (D42).
2. **È il secondo chiamante.** La roadmap rimanda il registro dei moduli e
   `ModuleDefinition` (punto 20 di «Dopo», D42) al «secondo chiamante
   reale». Con la replica e il rendiconto, il core chiede qualcosa a ogni
   modulo in due casi. Non ho estratto il contratto qui: è un lavoro a sé,
   fuori dalla stima del passo, e i due agganci sono piccoli. **La
   condizione del punto 20 ora è vera:** da decidere se farlo adesso o al
   terzo caso.
3. **Per serata, non per giorno di calendario.** Un ordine alle 00:30 è
   della serata prima, come nel riepilogo del 4.4. Per questo la regola è
   passata dal controller del riepilogo a `Order`.
4. **Solo gli ordini pagati sono entrate.** Un ordine da pagare non è un
   incasso. La nota dice quanti sono e per quanto, così chi chiude i conti
   li ritrova.
5. **Le forniture senza costo non sono uscite**, e una nota le conta. Una
   fornitura senza data va in fondo, «senza data».
6. **Misto resta misto**, come nel riepilogo del 4.4 (deviazione 6 del
   4.4): la cassa non sa quanto è in contanti e quanto con carta.
7. **Le uscite sono solo le forniture.** In Fieste non c'è un altro posto
   dove si registra una spesa: rimborsi, SIAE e permessi li aggiunge al CSV
   chi fa i conti.
8. **Una dipendenza nuova, dompdf.** Il piano chiedeva il PDF senza dire
   come. dompdf è PHP puro, quindi l'immagine non cambia; lo smoke ora
   prova che nel container funziona. Il PDF nasce da una vista Blade, che
   i test leggono come HTML.
9. **Il CSV è per Excel in italiano** (punto e virgola e virgola
   decimale), non con le virgole: è quello che apre chi fa il rendiconto.
   Le formule scritte dall'associazione sono neutralizzate.
10. **La voce «Rendiconto» nel menu**, per l'organizzatore con Forniture o
    Ordini attivi. Il piano non diceva dove stava la pagina.

**Il piano originale**

- *Cosa:* rendiconto esportabile (CSV e PDF) per evento: entrate della cassa
  per giorno e metodo di pagamento, uscite del modulo Forniture, saldo. È il
  documento che serve per il rendiconto delle raccolte fondi di comitati,
  parrocchie ed enti del Terzo settore (`04-fiscalita-cassa.md`).
- *Test:* totali su dati di factory; un evento senza Forniture attivo esporta
  solo le entrate; nessun dato di un altro tenant.

**4.7 — Stampa di tagliandi e numero** · ADR-008 · Dipende da: 4.1, 4.2 ·
Decisione: D29, D32 · Stima: 2-3 giorni, più la prova con le stampanti reali
- *Prima del cambio:* sapere quali dispositivi usano le casse (PC, tablet
  Android, iPad) e quali stampanti (termiche da 80 o 58 mm; USB, rete o
  Bluetooth). Da lì dipende come si stampa senza finestre di dialogo.
- *Cosa:*
  - per ogni prodotto, una modalità: **in coda** (ha un'area di preparazione,
    finisce sullo schermo cucina) oppure **a tagliandino** (nessuna coda; oggi
    sono già così i prodotti senza area);
  - `orders.number` diventa nullable: il contatore di 4.2 assegna un numero
    solo agli ordini con almeno un prodotto in coda;
  - dopo l'incasso la cassa stampa: un tagliando per ogni piatto con il punto
    di ritiro (area e sotto-reparto del prodotto); un tagliando con il numero
    d'ordine, se c'è; un tagliandino per ogni prodotto a tagliandino;
  - tutti i tagliandi riportano "documento non fiscale";
  - ristampa di un ordine con la dicitura "copia";
  - stampa dal browser con un layout per rotolo termico e stampa silenziosa
    configurata sul dispositivo (su PC, Chrome con `--kiosk-printing`; su
    Android, un servizio di stampa per stampanti termiche). Niente driver
    dentro Fieste.
- *Test:*
  - feature test: un ordine di sole bevande non consuma numeri; un ordine
    misto ha un numero; i numeri della cucina restano contigui con due casse
    che vendono insieme (gruppo `pgsql`);
  - Vitest: un ordine con 2 piatti in due punti di ritiro e 3 bevande produce
    2 tagliandi piatto, 1 tagliando numero e 3 tagliandini, con i testi
    attesi.
- *Completato quando* la stampa funziona sui dispositivi e sulle stampanti
  reali della sagra pilota (verificato nella prova generale 4.5).

**4.8 — Schermo dei numeri pronti** · ADR-008 · Dipende da: 4.7 · Decisione:
D29 · Stima: 0,5-1 giorno
- *Serve solo se Fieste sostituisce la cassa a noleggio (D29).*
- *Cosa:* una pagina a schermo pieno per il pubblico con i numeri degli
  ordini pronti in cucina, aggiornata da sola come lo schermo cucina, aperta
  con l'account dedicato delle casse (D30).
- *Test:* mostra solo i numeri con tutti i piatti pronti; nessun dato
  personale; si aggiorna con lo stesso meccanismo dello schermo cucina.

### 5 — Reparti stabili e replica completa (ADR-007)

Dipende da: 0.8 · Decisione: D28.

**5.1 — Schema e fixture, senza cambi di comportamento ✔ fatto
(7/12/2026)** · Stima: 0,5 giorni

**Esito.** Il reparto stabile esiste nello schema: la tabella `departments`
e `areas.department_id`, facoltativa e unica per edizione. Nessun
comportamento lo usa ancora: nessun controller, nessuna query e nessuna
pagina cambiano, e nessuna props lo espone. `AreaFactory` dà a ogni area un
nome suo. Test PHP: 7 nuovi (1338 in tutto).

*Codice*
- **Migrazione `create_departments_table`:**
  - `tenant_id`, cancellato insieme all'associazione;
  - `name`, senza vincolo di unicità: due aree omonime della stessa
    edizione diventano due reparti (5.2);
  - `family`, facoltativa;
  - un indice unico `(id, tenant_id)`, il bersaglio della chiave composta
    qui sotto.
- **Migrazione `add_department_id_to_areas_table`:**
  - `department_id`, facoltativa;
  - unicità `(event_id, department_id)`. I null non si scontrano in un
    indice unico, né su PostgreSQL né su SQLite, quindi la regola vale solo
    per le aree che hanno un reparto, come chiede il piano;
  - **una chiave esterna composta** `(department_id, tenant_id)` →
    `departments(id, tenant_id)`: un'area punta solo a un reparto della sua
    associazione, anche con un update in blocco che non passa dai modelli;
  - la chiave è `NO ACTION`: un reparto in uso non si cancella, e la
    cancellazione dell'associazione passa qualunque sia l'ordine della
    cascata.
- **Modelli:**
  - `App\Models\Department`, con `family` come `AreaFamily` e le relazioni
    `tenant()` e `areas()`;
  - `Area::department()`;
  - `DepartmentFactory`.

  `department_id` non è fillable: fino al 5.2 non lo scrive nessuno.
- **`AreaFactory`:** il nome di default passa da «Cucina» ad «Area N», con
  un contatore.
- **`docs/dominio-e-decisioni.md`:** «Reparto» nel glossario e nelle
  relazioni, e la nota su D28.

*Test nuovi.* `tests/Feature/Core/DepartmentSchemaTest.php`, 7 test:
- lo stesso reparto attraversa due edizioni, in entrambe le direzioni
  delle relazioni;
- un reparto compare una sola volta per edizione;
- più aree senza reparto nella stessa edizione convivono;
- un'area non può puntare al reparto di un'altra associazione, neanche
  con un update in blocco;
- un reparto mai usato si cancella; uno in uso no;
- cancellare l'associazione si porta via i suoi reparti e le sue aree, e
  lascia quelli delle altre.

Ogni violazione è l'ultima istruzione del suo test: su PostgreSQL abortisce
la transazione (§4).

*Verifiche (in locale)*
- **La chiave composta,** provata prima a mano su un database vero di
  ciascun motore: rifiuta il reparto di un'altra associazione e la
  cancellazione di un reparto in uso, e lascia passare la cancellazione
  dell'associazione. `migrate:rollback --step=2` e un nuovo `migrate`
  funzionano su entrambi.
- **Mutazioni sulle migrazioni: 6 su 7 uccise, su SQLite e su
  PostgreSQL:**
  - senza l'unicità per edizione;
  - la chiave senza `tenant_id`;
  - nessuna chiave;
  - la chiave che cancella a cascata;
  - una chiave semplice che azzera `department_id`;
  - i reparti che sopravvivono alla loro associazione.

  Sopravvive `RESTRICT` al posto di `NO ACTION`. Con l'ordine in cui oggi
  i due motori eseguono la cascata dell'associazione, anche `RESTRICT` la
  lascia passare: nessun test può distinguere le due scelte. `NO ACTION`
  non dipende da quell'ordine.
- **Nessun comportamento cambiato:**
  - in `app/` cambiano solo `Area::department()` e il modello nuovo;
  - tutte le pagine `GET` senza parametri, aperte da organizzatore,
    responsabile e volontario, non contengono «department» (prova
    temporanea, non nel repository).
- **I nomi univoci nella factory:** la suite passa senza toccare altri
  test.
  - Gli scenari tra edizioni (`CrossEditionMembershipTest`,
    `EventReplicationTest`) dichiaravano già «Cucina» in modo esplicito.
  - Nessun test voleva due aree omonime nella stessa edizione.
  - Il numero di asserzioni di `ListingIsolationTest` cambia da una run
    all'altra già prima di questo step, perché dipende dai telefoni casuali
    delle factory. Confrontati test per test, gli altri numeri sono
    identici.
- Le suite: SQLite e PostgreSQL 1338 test, concorrenza 5. Pint, ESLint e
  Prettier puliti.
- **In CI**, sul commit `bd853e3` (annotato dal 5.2, dopo il run), sono
  verdi tutti e 6 i job, compresa la concorrenza su PostgreSQL. `:bd853e3…`
  è su GHCR.

*Completato quando*
- **La suite è verde:** in locale su SQLite e PostgreSQL, e in CI
  (bd853e3): i sei job verdi, e l'immagine `:bd853e3…` è su GHCR.
- **Nessun comportamento è cambiato:** vedi le verifiche.
- **Migrazione compatibile all'indietro:** la versione N-1 ignora la
  colonna nuova, e le sue aree nascono senza reparto.
- **Da fare (maintainer):** il deploy (`scripts/deploy.sh <sha>`), poi
  `/up`. La migrazione aggiunge solo una colonna vuota, quindi niente
  `--dry-run` (D41 riguarda le migrazioni di dati, il 5.2).

*Deviazioni dal piano*
1. **La chiave esterna composta con `tenant_id`.** Il piano chiedeva solo la
   colonna. Il backfill del 5.2 può scrivere `department_id` con un update
   in blocco, e un errore lì collegherebbe aree e reparti di associazioni
   diverse: così lo impedisce il database.
2. **Un reparto in uso non si cancella** (`NO ACTION`), invece di azzerare
   `department_id`. Oggi nessun codice cancella reparti. Quando servirà,
   sarà una scelta esplicita.
3. **Nessun test da modificare per i nomi:** quelli che contano su
   «Cucina» lo dichiaravano già.

**Il piano originale**

- *Cosa:*
  - tabella `departments` (`tenant_id`, `name`, `family` nullable);
  - colonna `areas.department_id` nullable, con unicità
    `(event_id, department_id)` quando non è null;
  - `AreaFactory` con nomi univoci; i test che vogliono due "Cucina" lo
    dichiarano in modo esplicito.
- *Completato quando* la suite è verde e nessun comportamento è cambiato.

**5.2 — Backfill con report e reparto alla creazione ✔ fatto (7/12/2026)**
· Dipende da: 5.1 · Decisione: D41 · Stima: 1 giorno

**Esito.** Ogni area nuova nasce con il suo reparto, e
`departments:backfill` lo dà alle aree che c'erano già. Lo fa con la stessa
regola, in una sola Action. Prima del backfill reale c'è il dry-run, che
elenca i gruppi ambigui. La rinomina conserva il reparto e la replica lo
copia. Il test di concorrenza ha trovato un deadlock nel primo lock, ora
corretto. Test PHP: 14 nuovi (1352 in tutto); concorrenza: 2 nuovi (7).

*Codice*
- **`App\Actions\AssignDepartment` (D23), la regola unica.** L'area prende
  il reparto dell'associazione con lo stesso nome normalizzato, se la sua
  edizione non lo usa già. Tra più candidati vince il più vecchio. Se non
  ne resta nessuno, crea un reparto nuovo con il nome e la famiglia
  dell'area. Due aree omonime della stessa edizione diventano quindi due
  reparti.
  - **Normalizzazione:** `Department::normalize()` toglie gli spazi in
    testa e in coda, comprime quelli interni e passa in minuscolo.
    Contano anche gli spazi non separabili che scrivono le tastiere dei
    telefoni: con `/u`, `\s` li comprende. Il nome di un reparto nuovo è
    quello dell'area con gli spazi sistemati (`Department::tidy()`).
  - **Concorrenza:** l'Action blocca la riga dell'associazione con
    `FOR NO KEY UPDATE`. Così due aree omonime create insieme non fanno
    due reparti, e nella stessa edizione non prendono lo stesso.
    `FOR UPDATE` andava in deadlock: vedi le verifiche.
- **`AreaController::store`:** crea l'area e le assegna il reparto nella
  stessa transazione, quindi un'area non resta mai senza. `update` non
  tocca `department_id`.
- **`EventController::replicate`:** l'area copiata porta il reparto
  dell'originale. In una edizione ogni reparto compare una volta sola,
  quindi la copia non viola l'unicità.
- **Comando `departments:backfill [--dry-run]` (D41):**
  - applica l'Action a ogni area senza reparto, dalla più vecchia, in tutte
    le associazioni;
  - stampa una riga per reparto con le aree che lo prendono, i gruppi
    ambigui (più reparti con lo stesso nome normalizzato nella stessa
    associazione) e il conteggio finale delle aree rimaste senza reparto;
  - `--dry-run` fa tutto in una transazione e la annulla: il report è
    quello del run reale, prodotto dallo stesso codice;
  - il report mostra i nomi dei reparti, non gli id: quelli di un dry-run
    non durano, perché PostgreSQL consuma la sequenza anche annullando.
- **Documentazione:**
  - `DEPLOY.md`, la sezione «Departments: the backfill (once)»: dry-run,
    gruppi ambigui da rinominare in ogni edizione prima del run reale, run
    reale e controllo;
  - `docs/dominio-e-decisioni.md`: la regola nella nota su D28 e nel
    glossario.

*Test nuovi*
- **`tests/Feature/Core/DepartmentBackfillTest.php`, 7 test:**
  - lo stesso nome in due edizioni fa un reparto;
  - maiuscole, spazi in più e spazi non separabili fanno un reparto, con il
    nome dell'area più vecchia;
  - due omonimi nella stessa edizione fanno due reparti e l'avviso, nel
    dry-run e nel run reale; l'edizione dopo si unisce al più vecchio dei
    due;
  - il dry-run stampa il report e non scrive niente;
  - le aree vecchie si uniscono ai reparti che il form ha già creato dopo
    il deploy;
  - due associazioni non condividono mai un reparto;
  - un secondo run non trova niente da fare.

  I casi senza ambiguità controllano anche che l'avviso non compaia.
- **`tests/Feature/Manage/AreaDepartmentOnCreateTest.php`, 6 test:**
  - un nome già noto (« cucina ») prende quel reparto;
  - un nome nuovo crea un reparto, con il nome sistemato («Griglia
    mobile») e la famiglia dell'area;
  - il secondo omonimo nella stessa edizione prende un reparto diverso;
  - il reparto omonimo di un'altra associazione non viene mai preso;
  - `PUT /areas/{id}` con un nome nuovo lascia `department_id` com'è;
  - se l'assegnazione fallisce, l'area non viene creata.
- **`EventReplicationTest`:** le aree replicate tengono il reparto.
- **`tests/Feature/Concurrency/AreaDepartmentRaceTest.php`** (gruppo
  `pgsql`), 2 test:
  - due edizioni aggiungono insieme lo stesso nome nuovo: un solo reparto,
    due 302;
  - un'edizione aggiunge insieme due volte un nome già noto: due reparti
    diversi, di cui uno è quello noto, due 302.

  Ogni figlio dorme due volte: dopo aver inserito l'area e dopo aver
  scelto il reparto. Così la corsa si ripete a ogni run.

*Verifiche (in locale)*
- **Il deadlock.** La prima versione bloccava l'associazione con
  `FOR UPDATE`. Il test di concorrenza falliva in 4 run su 6 con un 500:
  `40P01 deadlock detected`. L'insert dell'area prende già `FOR KEY SHARE`
  sull'associazione, per la chiave esterna. `FOR UPDATE` aspetta quel
  lock, e due richieste aspettavano ciascuna quello dell'altra.
  `FOR NO KEY UPDATE` non è in conflitto con `FOR KEY SHARE` e serializza
  lo stesso le assegnazioni: 13 run di fila verdi. In più, a differenza
  di `FOR UPDATE`, non ferma per tutta l'assegnazione gli insert delle
  altre righe dell'associazione.
- **Mutazioni: 18 su 18 uccise, su SQLite e su PostgreSQL** (quelle sui
  lock nel gruppo `pgsql`):
  - ogni parte della normalizzazione: minuscole, trim, compressione, `/u`
    per lo spazio non separabile;
  - il controllo dei reparti già usati nell'edizione;
  - il filtro per associazione;
  - l'ordine dal più vecchio, nell'Action e nel comando;
  - il nome grezzo e la famiglia mancante del reparto nuovo;
  - niente lock, e `FOR UPDATE` al posto di `FOR NO KEY UPDATE` (il
    deadlock, ora deterministico);
  - il dry-run che salva;
  - ogni reparto contato come nuovo;
  - ogni reparto segnalato come ambiguo;
  - la replica che perde il reparto;
  - `store` senza transazione, e senza reparto;
  - la rinomina che riassegna il reparto.

  Una prima mutazione, l'area esclusa da sé stessa tra i reparti già usati,
  sopravviveva: l'Action lavora solo su aree senza reparto, quindi era
  codice morto. L'ho tolta.
- **Il comando su un PostgreSQL vero** (`sagra_probe`, poi cancellato), con
  due associazioni, due edizioni, nomi con spazi e maiuscole diversi e due
  «Bar» per edizione:
  - il dry-run ha mostrato 6 reparti e il gruppo ambiguo dei «Bar», e non
    ha scritto niente;
  - rinominati i «Bar» in «Bar Nord» e «Bar Sud», il nuovo dry-run era
    pulito;
  - il run reale: `select count(*) from areas where department_id is null`
    → 0;
  - un secondo run: 0 aree senza reparto, 0 reparti nuovi.
- Le suite: SQLite e PostgreSQL 1352 test, concorrenza 7. Pint, ESLint e
  Prettier puliti.
- **In CI**, sul commit `3ede5af` (annotato dal 5.3, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1352 test e i 7 di
  concorrenza, compreso `AreaDepartmentRaceTest`. `:3ede5af…` è su GHCR.

*Completato quando*
- **La regola, alla creazione e nel backfill:** vedi i test e le
  mutazioni. La suite è verde in locale e in CI.
- **Il dry-run è stato eseguito in produzione, i gruppi ambigui sono stati
  risolti, e il backfill reale ha lasciato zero aree con `department_id`
  null:** da fare (maintainer), dopo il deploy, come dice `DEPLOY.md`. La
  produzione oggi è vuota (S.1): il dry-run dirà `0 areas without a
  department`. La query da annotare è
  `select count(*) from areas where department_id is null;`, oppure il
  dry-run dopo il run reale. D41 chiede anche la prova su un dump: quello
  di produzione oggi non ha aree, quindi l'ho provata sul database di prova
  descritto nelle verifiche.
- **Nessuna migrazione:** il 5.2 non cambia lo schema. Tornando alla
  versione del 5.1, le aree create nel frattempo nascono senza reparto, e
  il backfill si può rieseguire.

*Deviazioni dal piano*
1. **La replica copia già il reparto.** Il piano lo lasciava al 5.4. Senza,
   ogni replica di febbraio-aprile creerebbe aree senza reparto, e «zero
   null» smetterebbe di valere subito dopo il backfill. Il resto della
   replica completa resta al 5.4.
2. **Il lock sull'associazione e il test di concorrenza**, che il piano non
   chiedeva. Senza lock, due aree omonime create insieme facevano due
   reparti con lo stesso nome, oppure un 500 per l'unicità nell'edizione.
   Il test ha trovato anche il deadlock di `FOR UPDATE`.
3. **Il dry-run è una transazione annullata,** non un percorso a parte che
   simula: così stampa esattamente ciò che farà il run reale.
4. **L'avviso sui gruppi ambigui dice di rinominare prima del run reale,
   in ogni edizione elencata.** Il piano diceva solo di elencarli. Dopo il
   run reale rinominare non serve più, perché la rinomina conserva il
   reparto.
5. **Il nome del reparto nuovo è quello dell'area con gli spazi
   sistemati,** non quello normalizzato: «Griglia mobile», non «griglia
   mobile».

**Il piano originale**

- *Cosa:*
  - comando `departments:backfill --dry-run`: nome normalizzato (trim,
    minuscole, spazi compressi) per tenant; due aree della stessa edizione
    non finiscono mai nello stesso reparto; elenca i gruppi ambigui;
  - alla creazione (`AreaController::store`) l'area prende il reparto del
    tenant con lo stesso nome normalizzato. Se nella stessa edizione quel
    reparto è già usato, o il nome è nuovo, si crea un reparto nuovo (la
    stessa regola del backfill). La rinomina non cambia `department_id`.
- *Test:*
  - `DepartmentBackfillTest`: stesso nome in edizioni diverse → un reparto;
    stesso nome nella stessa edizione → due reparti e un avviso; maiuscole e
    spazi diversi → un reparto;
  - `AreaDepartmentOnCreateTest`: nome normalizzato di un reparto esistente →
    stesso reparto; nome nuovo → reparto nuovo; secondo omonimo nella stessa
    edizione → reparto diverso; `PUT /areas/{id}` con un nome nuovo →
    `department_id` invariato.
- *Completato quando* il dry-run è stato eseguito in produzione, i gruppi
  ambigui sono stati risolti, e il backfill reale ha lasciato zero aree con
  `department_id` null (query annotata).

**5.3 — Appartenenza e notifiche per reparto ✔ fatto (8/12/2026)** ·
Dipende da: 5.2, 1.4, 1.6 · Stima: 1 giorno

**Esito.** L'appartenenza morbida (D18) segue il reparto. Chi ha lavorato
nella Cucina 2026 ritrova la Cucina 2027 tra le sue aree su /me, e riceve
«nuovi turni» e «si è liberato un posto». Conta il reparto, non il nome:
dei due «Bar» di un'edizione, è tuo solo quello del reparto in cui hai
lavorato. Un'area senza reparto conta per sé sola, come prima. Test PHP: 3
invertiti, 6 nuovi (1358 in tutto).

*Codice*
- **`Area::acrossEditions()`:** le aree che sono questa nelle varie
  edizioni, cioè quelle del suo reparto, oppure l'area da sola se non ha
  reparto. È l'unico punto che decide cosa vuol dire «stessa area» per
  l'appartenenza. Un reparto nullo non unisce mai due aree.
- **`NewShiftsNotifier` e `SeatFreedNotifier`:** i destinatari sono chi ha
  storia in una delle aree di `acrossEditions()`. Le altre regole restano
  com'erano: niente organizzatori nei «nuovi turni», i nuovi volontari
  senza turni sì, e il throttle resta per area.
- **`Volunteer\HomeController` (`isMyArea`):** «le tue aree» sono quelle
  dove hai lavorato o che gestisci, più ogni area dei loro reparti, in
  qualunque edizione.
- **`Manage/Organization.vue`:** le due spiegazioni delle notifiche dicono
  «anche nelle edizioni passate».
- **Fuori dal 5.3:** il roster del responsabile (`ManagerScope`) resta per
  area fino al 5.5. I ruoli restano per edizione (D28).
- **`docs/dominio-e-decisioni.md`:** la nota su D28 e il glossario.

*Test invertiti* (`CrossEditionMembershipTest`):
- `test_bug_adr007_veteran_misses_new_shifts_of_the_next_edition` →
  `test_the_veteran_hears_of_new_shifts_of_the_next_edition`;
- `test_bug_adr007_veteran_misses_seat_freed_of_the_next_edition` →
  `test_the_veteran_hears_of_a_seat_freed_in_the_next_edition`;
- `test_bug_adr007_new_edition_area_is_not_my_area` →
  `test_the_next_editions_kitchen_is_the_veterans_area`, con in più una
  persona senza storia, per cui l'area non è sua.

Prima dell'inversione il setup creava la Cucina 2026 con la factory, senza
reparto. Ora la crea dal form, come fa l'organizzatore, e la replica le
porta il reparto. Il quarto bug, il roster, resta per il 5.5. I tre test
invertiti falliscono sul codice di prima (verificato).

*Test aggiornati.* `ErasureSideEffectsTest`, il posto liberato di 1.4:
il collega che riceve l'avviso ha lavorato nella stessa area
dell'edizione dell'anno scorso, non nello stesso turno di quest'anno. Sul
codice di prima fallisce.

*Test nuovi*
- **`CrossEditionMembershipTest::test_the_replica_keeps_the_kitchens_department`:**
  le due Cucine hanno lo stesso reparto, e non nullo.
- **`tests/Feature/Membership/DepartmentMembershipTest.php`, 5 test.** Lo
  scenario: due edizioni, ciascuna con una Cucina e due «Bar», e i reparti
  assegnati dalla regola del 5.2.
  - Su /me la Cucina 2027 è del cuoco del 2026, il primo Bar del barista
    del primo Bar, e il secondo Bar di nessuno dei due.
  - Chi ha gestito la Cucina 2026 e gestisce il Bar 2027 vede la Cucina
    2027 tra le sue aree.
  - «Nuovi turni» arriva al reparto e non all'omonimo, e così «si è
    liberato un posto».
  - Un'area senza reparto conta per sé sola: un'altra area senza reparto,
    anche con lo stesso nome, non è la stessa.

*Verifiche (in locale)*
- **Mutazioni: 8 su 8 uccise, su SQLite e su PostgreSQL:**
  - `acrossEditions()` che restituisce sempre l'area sola;
  - `acrossEditions()` che confronta il reparto anche quando è nullo, e
    unisce così le aree senza reparto;
  - ciascun notificatore tornato al confronto per area;
  - `isMyArea` solo per area, e solo per reparto;
  - `isMyArea` con i reparti nulli tra i propri;
  - `isMyArea` senza i reparti delle aree gestite.

  L'ultima sopravviveva al primo giro, e il test sul responsabile nasce da
  lì. Al primo giro c'era anche un controllo esplicito sul reparto nullo
  in `isMyArea`. Era ridondante, perché l'elenco dei reparti non contiene
  mai null, e l'ho tolto.
- Le suite: SQLite e PostgreSQL 1358 test, concorrenza 7, frontend 101.
  Pint, ESLint e Prettier puliti.
- **Un fallimento non riprodotto su PostgreSQL.** La prima run completa in
  locale ha dato un fallimento, e non ne ho tenuto l'output: non so quale
  test fosse. Non si è più ripetuto: altre 5 run complete verdi, 12 run dei
  test toccati da questo step, 25 di `ListingIsolationTest`, che dipende da
  dati casuali, e la CI. Se ricompare, l'output va salvato. *(Ricomparso
  nella CI dell'8.0, con l'output: era probabilmente l'ordine di due turni
  alla stessa ora in `/me`. Vedi l'8.0.)*
- **In CI**, sul commit `8e37dc6` (annotato dal 5.4, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1358 test e i 7 di
  concorrenza. `:8e37dc6…` è su GHCR.

*Completato quando*
- **Tre dei quattro bug invertiti e il test di 1.4 aggiornato per
  reparto:** vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy. In produzione l'effetto si vede
  dopo il backfill del 5.2; fino ad allora le aree senza reparto contano
  per sé sole, come prima.

*Deviazioni dal piano*
1. **Le aree gestite contano per reparto come quelle dove hai lavorato.**
   Il piano parlava solo di `isMyArea`. Con i ruoli per edizione, l'effetto
   si vede solo per chi ha ruoli in più edizioni.
2. **I due testi delle impostazioni** («Avvisa i volontari…») dicono
   «anche nelle edizioni passate», perché ora è vero.

**Il piano originale**

- *Cosa:* `isMyArea`, `NewShiftsNotifier` e `SeatFreedNotifier` confrontano
  per `department_id`, e per `area_id` solo se il reparto manca.
- *Test:* si invertono tre dei quattro bug di `CrossEditionMembershipTest`;
  il test sul posto liberato di 1.4 si aggiorna per reparto.

**5.4 — Replica completa ✔ fatto (8/12/2026)** · Dipende da: 5.2, 1.2, 1.3
· Decisione: D23, D42 · Stima: 2 giorni

**Esito.** La replica dell'edizione passa da una sola Action e porta con sé
anche i sotto-reparti, i turni sul loro sotto-reparto, il listino e le casse
con i loro menu. Tutto punta alle copie della nuova edizione. Listino e
casse li copia il modulo Ordini, ascoltando un evento del core: il core
continua a non nominare le classi del modulo. La copia è una sola
transazione: se un modulo fallisce, non resta niente. Test PHP: 10 nuovi
(1368 in tutto), tra cui il test bug del P1, scritto e invertito in questo
commit.

*Codice*
- **`App\Actions\ReplicateEdition` (D23).**
  - Controlla l'attore in ingresso: deve essere un organizzatore
    dell'associazione dell'edizione.
  - Rifiuta una sorgente senza fasi con l'errore su `starts_on` di prima.
  - In una transazione copia l'evento con i suoi moduli, le fasi con il
    loro tipo, le aree con il loro reparto, i responsabili (tranne quelli
    cancellati), i sotto-reparti e i turni. I turni si spostano con
    `ShiftSchedule::moveByDays` (1.2) e vanno sul sotto-reparto nuovo.
  - Alla fine lancia `EditionReplicated`, dentro la transazione.
- **`App\Events\EditionReplicated`:** l'edizione di partenza, la copia, e
  le mappe vecchia → nuova area e vecchio → nuovo sotto-reparto. È l'unico
  aggancio che serve alla replica: il contratto completo di ADR-006 resta
  rinviato (D42).
- **`OrdersServiceProvider`:** ascolta l'evento e, in un metodo privato,
  copia i prodotti dell'edizione e poi le casse.
  - Ogni prodotto porta prezzo, stato attivo e area e sotto-reparto
    rimappati.
  - Ogni cassa porta l'area rimappata e il menu rimappato sui prodotti
    nuovi. Una cassa senza menu resta senza menu, quindi vende tutto il
    listino.
  - Gli ordini restano all'edizione di partenza.
- **`EventController::replicate`:** valida il form e chiama l'Action. Il
  controllo `authorizeTenant` resta prima, per il 404 a chi viene da
  un'altra associazione.
- **`Events/Index.vue`:** il dialogo «Duplica evento» dice cosa copia
  adesso, e che forniture e ordini non viaggiano.
- **`docs/dominio-e-decisioni.md`:** la nota sulla replica e il glossario.

*Prima del cambio* (in `EventReplicationTest`, verdi sul codice di prima,
su SQLite e su PostgreSQL):
- `test_bug_adr007_replication_drops_sub_areas_listino_and_tills`: 0
  sotto-reparti, `sub_area_id` null, 0 prodotti, 0 casse;
- `test_supplies_and_orders_never_travel`;
- `test_phase_types_are_kept`, con una fase di smaltimento in più;
- `test_a_source_without_phases_is_refused_and_nothing_is_made`;
- `test_a_legacy_edition_copies_as_shifts_only`;
- `test_it_replicates_into_the_past`, che non avvisa nessuno.

Più, in `DomainErrorsTest`,
`test_replicating_an_edition_across_the_dst_change_keeps_the_clock_times`:
il turno delle 18:00-22:00 di un'edizione copiata a cavallo del cambio
d'ora resta 18:00-22:00. Era già vero dal 1.2.

*Test invertiti.* `test_bug_adr007_replication_drops_sub_areas_listino_and_tills`
→ `test_replication_copies_sub_areas_listino_and_tills`. La copia ha la sua
Griglia, il turno sta sulla Griglia nuova, il panino ha prezzo, area e
sotto-reparto nuovi, la cassa ha l'area nuova e il panino nuovo nel menu.
L'edizione di partenza resta com'era.

*Test nuovi* (in `EventReplicationTest`, oltre ai sei di prima):
- una cassa senza menu, un prodotto senza area e un prodotto spento si
  copiano come sono; listino e casse di un'altra edizione restano fuori;
- un modulo che fallisce annulla tutta la copia, anche la parte del core;
- l'Action rifiuta un volontario e l'organizzatore di un'altra
  associazione.

I tre test nuovi e quello invertito falliscono sul codice di prima
(verificato).

*Verifiche (in locale)*
- **Mutazioni: 21 su 21 uccise, su SQLite e su PostgreSQL:**
  - nei turni il sotto-reparto vecchio, o nessuno; nessun sotto-reparto
    copiato;
  - il tipo di fase perso; i moduli grezzi (null per l'evento legacy);
    lo scarto in giorni preso in valore assoluto; il reparto perso;
  - nessun controllo d'ingresso, o senza l'associazione;
  - nessun evento, nessun listener, e i listener dopo il commit
    (`ShouldDispatchAfterCommit`): lo prende solo il test del modulo che
    fallisce;
  - nei prodotti l'area o il sotto-reparto vecchi, il prezzo perso, lo
    stato sempre attivo, i prodotti di ogni edizione;
  - nelle casse l'area vecchia, le casse di ogni edizione, il menu sui
    prodotti vecchi, o nessun menu.

  Una prima versione della mutazione «evento dopo il commit» spostava il
  dispatch fuori dalla transazione: moriva per una variabile mancante, non
  per la transazione. L'ho sostituita con `ShouldDispatchAfterCommit`.
- **`CoreModuleBoundaryTest` è com'era:** la lista delle violazioni note
  non cambia. L'Action e l'evento non nominano classi del modulo Ordini.
- Le suite: SQLite e PostgreSQL 1368 test, concorrenza 7, frontend 101.
  Pint, ESLint e Prettier puliti.
- **In CI**, sul commit `a1cd919` (annotato dall'8.0, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1368 test e i 7 di
  concorrenza. `:a1cd919…` è su GHCR.

*Completato quando*
- **Il test bug è invertito, la replica copia tutto ciò che il piano
  elenca:** vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy. Nessuna migrazione.

*Deviazioni dal piano*
1. **Le copie del modulo stanno nel modulo, non nell'Action.** Il piano
   voleva metodi privati per modulo dentro `ReplicateEdition`, ma il core
   non può nominare `Product` e `Till` (`CoreModuleBoundaryTest`, D42).
   Ho usato lo stesso aggancio del 1.3: il modulo ascolta un evento del
   core, e il metodo privato sta in `OrdersServiceProvider`. È anche ciò
   che chiede ADR-007: «il core passa ai moduli la mappa vecchia area →
   nuova area».
2. **L'ora legale.** Il piano diceva che il caso dell'ora legale sarebbe
   passato da errore di dominio a replica riuscita. Ma il turno delle 02:30
   copiato sul giorno del cambio d'ora non ha un'ora in cui esistere, e il
   1.2 ha deciso di rifiutarlo per intero, con un messaggio chiaro. Quel
   test resta com'è. La replica riuscita è quella dei turni a orari normali
   attraverso il cambio d'ora: era già vera dal 1.2, e ora la fissa un test
   sulla replica dell'edizione.
3. **Il dialogo «Duplica evento»** dice cosa copia adesso.

**Il piano originale**

- *Prima del cambio (P1 dell'audit):*
  - in `EventReplicationTest`, `test_bug_adr007_replication_drops_sub_areas_listino_and_tills`
    (stato attuale: 0 sotto-reparti, `sub_area_id` null, 0 prodotti, 0
    casse);
  - `test_supplies_and_orders_never_travel`;
  - tipi di fase conservati;
  - sorgente senza fasi → errore su `starts_on`, nessun evento creato;
  - evento legacy → `['shifts']`;
  - replica nel passato.
- *Cosa:* Action `ReplicateEdition`, che copia:
  - il reparto delle aree;
  - i sotto-reparti;
  - i turni con `sub_area_id` rimappato, spostati con l'helper di 1.2;
  - il listino, con area e sotto-reparto rimappati;
  - le casse con i loro menu.

  Le copie dei moduli stanno in metodi privati per modulo (il contratto
  ADR-006 resta rinviato, D42).
- *Test:* si inverte `test_bug_adr007_replication_drops_…`; il caso dell'ora
  legale passa da errore di dominio (1.2) a replica riuscita.

**5.5 — Roster con i veterani del reparto ✔ fatto (8/12/2026)** · Dipende
da: 5.3, 7 · Stima: 0,5 giorni

**Esito.** Il responsabile che apre «Volontari» trova anche chi ha lavorato
nel suo reparto nelle 3 edizioni precedenti, e non solo chi lavora nelle sue
aree di quest'anno. I veterani hanno la pill «Edizioni passate». I loro
contatti sono mascherati come quelli degli altri, e «mostra» funziona anche
per loro. Test PHP: 1 invertito, 5 nuovi (1440 in tutto). Vitest: 1 nuovo
(112).

*Codice*
- **`Event::editionsBefore($count)`:** le edizioni dell'associazione subito
  prima di questa, la più vicina per ultima. L'ordine è per data di inizio,
  poi per id. Un'edizione senza date va dopo tutte quelle con le date, come
  nel selettore dell'evento: non è mai tra le precedenti di un'edizione
  datata.
- **`ManagerScope::veteranAreaIds()`:** le aree degli stessi reparti delle
  aree gestite, nelle 3 edizioni prima della loro (`VETERAN_EDITIONS`). Un
  reparto nullo non trova niente: un'area senza reparto non ha veterani,
  come in `acrossEditions()`.
- **`ManagerScope::rosterQuery()`:** prende anche chi si è iscritto in
  quelle aree. Vale qualunque stato dell'iscrizione, come per la storia dei
  notificatori del 5.3. È la query anche di «mostra»
  (`ManagerAreaController::contact`), che così risponde per i veterani e
  per nessun altro.
- **`ManagerScope::roster()`:** aggiunge a ogni riga `veteran`. È vero per
  chi è nel roster solo per le edizioni passate: non è iscritto nelle aree
  di quest'anno e non le gestisce.
- **`PeopleRoster.vue`:** la pill «Edizioni passate» accanto al nome, con un
  `title` che la spiega. Il roster dell'organizzatore (`/people`) non ha
  `veteran`, e la pill non compare.
- **`Manage/People.vue`:** il sottotitolo dice «e chi ci ha lavorato nelle
  ultime tre edizioni».
- **`docs/dominio-e-decisioni.md`:** la nota su D28.
- **Fuori dal 5.5:** le colonne «Aree» e «Turni» del roster contano tutte
  le edizioni, come prima. Per un veterano mostrano la Cucina e i turni
  degli anni passati.

*Test invertito* (`CrossEditionMembershipTest`):
`test_bug_adr007_roster_forgets_last_years_volunteers` →
`test_the_roster_keeps_last_years_volunteers`. Il veterano della Cucina
2026 è nel roster 2027 del responsabile, con `veteran` vero, l'email
mascherata e `contactHidden`. Il collega della Cucina 2027 ha `veteran`
falso.

*Test nuovi*
- **`tests/Feature/Manage/RosterVeteransTest.php`, 5 test.** Il
  responsabile gestisce la Cucina 2027, e ogni Cucina ha il reparto che le
  darebbe il form.
  - **Tre edizioni, per data.** Le edizioni 2022-2026 sono create fuori
    ordine, quindi gli id non seguono le date. Ci sono anche due edizioni di
    un'altra associazione, subito prima del 2027. Il roster ha esattamente:
    il responsabile, chi lavora quest'anno (anche chi c'era nel 2026) e i
    cuochi 2024-2026. Solo i cuochi sono veterani.
  - **Le edizioni dopo e quelle senza date non sono precedenti:** il cuoco
    del 2028 e quello dell'edizione da fissare non ci sono.
  - **Conta il reparto, non il nome:** la Griglia 2026, con il reparto della
    Cucina (come dopo una rinomina), porta il suo volontario. La seconda
    Cucina 2026, che ha un reparto suo, non porta il suo.
  - **Un'area senza reparto non ha veterani:** il Parcheggio 2027, gestito
    e senza reparto, non porta chi ha lavorato nel Parcheggio 2026, né chi
    ha lavorato nella Pesca.
  - **«Mostra»:** il veterano del 2024 è mascherato nel roster, e
    l'endpoint dà i suoi contatti in chiaro. Il cuoco del 2023 ha 404.
- **`PeopleRoster.test.ts`:** la pill c'è solo sulle righe con `veteran`.

Il test invertito e i 5 nuovi falliscono sul codice di prima (verificato).
Il test sull'area senza reparto fallisce solo perché manca il campo
`veteran`: il comportamento che protegge c'era già. Il Vitest fallisce sul
componente di prima.

*Verifiche (in locale)*
- **Mutazioni: 16 su 16 uccise.** Quelle PHP su SQLite e su PostgreSQL,
  quelle del frontend con Vitest:
  - le edizioni: 4 o 2 invece di 3; quelle di ogni associazione; l'ordine
    per id; le edizioni senza date per prime; tutte le altre edizioni,
    comprese le successive; le prime tre invece delle ultime;
  - le aree: di qualunque reparto; per nome invece che per reparto;
  - `veteran`: sempre falso; vero anche per chi lavora quest'anno; vero per
    chi gestisce un'area senza esserci iscritto;
  - le query: «mostra» senza i veterani; il roster senza i veterani;
  - la pill: sempre, o mai.

  Nessuna mutazione tocca lo spareggio per id tra due edizioni con la
  stessa data di inizio. Rende l'ordine deterministico anche su
  PostgreSQL, ma toglierlo non cambia nulla che un test possa vedere.
- Le suite: SQLite e PostgreSQL 1440 test, concorrenza 8, frontend 112.
  Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `7229496` (annotato dall'8, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1440 test e gli 8 di
  concorrenza; `:7229496…` è su GHCR.

*Completato quando*
- **Il test bug è invertito e i contatti dei veterani sono mascherati:**
  vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy. Nessuna migrazione. In produzione i
  veterani si vedono per le aree che hanno un reparto, cioè dopo il
  backfill del 5.2.

*Deviazioni dal piano*
1. **«Le ultime 3 edizioni» sono le 3 prima di quella corrente,** in ordine
   di data di inizio. Il piano e D28 non dicevano se contare anche quella
   corrente. Contarla avrebbe lasciato solo 2 edizioni passate, perché chi
   lavora quest'anno è già nel roster per le sue aree.
2. **La pill «Edizioni passate»** e il campo `veteran`, che il piano non
   chiedeva. Senza, il responsabile non distingue chi è già nei turni di
   quest'anno da chi va richiamato, e richiamarlo è lo scopo del roster
   dei veterani.
3. **Sono veterani gli iscritti, non i responsabili delle edizioni
   passate.** Il piano parla di volontari. Chi ha gestito il reparto
   l'anno scorso ed è tornato a gestirlo è nel roster per il ruolo di
   quest'anno.

**Il piano originale**

- *Cosa:* il roster del responsabile include i volontari del reparto delle
  ultime 3 edizioni, con i contatti mascherati (step 7).
- *Test:* si inverte `…_roster_forgets_last_years_volunteers`; i contatti
  sono mascherati.

### 6 — Credenziali globali complete (ADR-004 D, corretta) ✔ fatto (8/12/2026, controllo e deploy da fare)

Dipende da: S.2b, 0.1, 0.4, 1.4 · Decisione: D25, D41 · Stima: 1,5 giorni

**Esito.** Un'email ha al massimo un account, comunque sia scritta.
L'indice `people_account_email_unique` è ora su `lower(email)`, e anche le
verifiche dell'app confrontano `lower(email)`. Così un account salvato con
maiuscole diverse dà un errore di validazione, non un 500 sull'indice. Il
comando `people:credential-conflicts` dice cosa impedirebbe la
migrazione: va eseguito in produzione prima del deploy. Test: 20 PHP nuovi
(1425 in tutto), di cui 4 di copertura prima del cambio.

*Prima del cambio*
- I quattro test P1 non esistevano. Li ho scritti per primi, e sono verdi
  sul codice di prima:
  - `AuthenticationTest::test_login_is_throttled_after_five_failures`, con
    il tempo fermo, perché il messaggio conta i secondi;
  - `test_a_soft_deleted_account_cannot_log_in`;
  - `test_a_manager_lands_on_the_overview`;
  - `PasswordResetTest::test_an_invalid_token_is_rejected`: password e
    token valido restano com'erano.

*Codice*
- **`people:credential-conflicts`** (`ListCredentialConflicts`). Legge e
  basta, su tutte le associazioni. Elenca, con associazione e persona:
  - gli account attivi che condividono `lower(email)`: su questi la
    migrazione si fermerebbe;
  - le persone attive di una stessa associazione con la stessa email in
    maiuscole diverse: normalizzarle collide con
    `people_tenant_id_email_unique`;
  - le email con maiuscole o spazi, cancellate comprese. È la query 2 di
    S.1.

  Esce con 1 se una lista non è vuota, altrimenti con 0 («No credential
  conflicts.»).
- **Migrazione `2026_12_08_000003`.** Ricrea `people_account_email_unique`
  su `lower(email)`, con la stessa condizione
  (`password IS NOT NULL AND deleted_at IS NULL`):
  - **prima conta gli account che condividono un'email.** Se ce ne sono si
    ferma senza cambiare niente e rimanda al comando. Il messaggio non
    nomina email, perché finisce nel log del deploy;
  - **il `down` torna all'email esatta.** PostgreSQL e SQLite accettano
    l'indice parziale su un'espressione;
  - **è retrocompatibile:** il codice di prima scrive email minuscole, e
    l'indice nuovo non gliene rifiuta nessuna.
- **`Person`:**
  - lo scope `holdingAccountEmail($email)` trova gli account (con password,
    non cancellati) con quell'email, confrontando `lower(email)`;
  - `uniqueAccountEmailRule()` diventa una regola sullo scope, al posto di
    `Rule::unique`, che confronta l'email esatta. Il messaggio è
    «Questa email è già usata da un altro account.», lo stesso
    dell'invito account e del link di set-password
    (`Person::ACCOUNT_EMAIL_TAKEN`);
  - anche `emailHeldByAnotherAccount()` usa lo scope.
- **Registrazione.** Aggiunge `uniqueAccountEmailRule()`.
  `unique:people,email` confronta l'email esatta: con l'indice nuovo, un
  account salvato con maiuscole diverse finiva in 500.
- **Documentazione:**
  - DEPLOY.md: «Account emails: the check before step 6»;
  - D25 e `schema-core.md`: l'indice e le verifiche su `lower(email)`.

*Test nuovi*
- **`CaseInsensitiveAccountEmailTest`** (9). Il caso di partenza è un
  account di un'altra associazione salvato come `Mario.Rossi@Example.com`,
  scritto aggirando il modello come prima della normalizzazione. Con
  `mario.rossi@example.com`, ottengono il messaggio di D25:
  - il link di set-password di un omonimo senza password;
  - l'invito all'account;
  - il cambio d'email di chi ha una password, dalle tre pagine
    (impostazioni, recapiti, modifica dell'organizzatore);
  - la registrazione con invito, che resta non usato.

  L'account stesso, invece, dalle tre pagine salva la sua email in
  minuscolo.
- **`AccountEmailIndexTest`** (3):
  - l'indice rifiuta due account che differiscono solo per le maiuscole;
  - un account cancellato e una persona senza password non contano;
  - la migrazione, sopra l'indice di S.2b, si ferma con il messaggio che
    rimanda al comando, e non conta un account cancellato con la stessa
    email. Risolto il conflitto, gira.
- **`CredentialConflictsCommandTest`** (4):
  - le tre liste, ognuna con codice 1, insieme ai casi che non contano
    (senza password, cancellati, un'altra associazione);
  - nessun conflitto → 0.

Sei casi di `CaseInsensitiveAccountEmailTest` falliscono sul codice di
prima (verificato): set-password, invito, i tre cambi d'email e la
registrazione passavano, perché l'indice confrontava l'email esatta. Gli
altri test nuovi richiedono il comando e la migrazione, che prima non
esistevano.

*Verifiche (in locale)*
- **Mutazioni: 22 su 22 uccise**, ognuna su SQLite e su PostgreSQL:
  - nelle verifiche:
    - lo scope sull'email esatta, o senza la condizione sulla password;
    - la regola che non esclude la persona stessa, o che non fallisce mai;
    - `emailHeldByAnotherAccount` sull'email esatta;
    - la registrazione senza la regola;
    - il link di set-password senza la verifica;
  - nella migrazione:
    - l'indice sull'email esatta;
    - nessun controllo prima;
    - il controllo che conta i cancellati, o le persone senza password;
  - nel comando:
    - un account che conflitta con una persona senza password, o con una
      cancellata;
    - le collisioni contate tra associazioni diverse;
    - le righe cancellate tra le collisioni;
    - le email non normalizzate senza `trim`, o solo tra le attive;
    - il comando che esce sempre con 0;
    - il conteggio delle righe al posto delle email;
  - nei test P1: il blocco dopo 6 tentativi; il responsabile mandato ai
    suoi turni; un token non valido accettato.
- Le suite: SQLite e PostgreSQL 1425 test, concorrenza 8. Il frontend non
  cambia (106). Pint pulito.
- **In CI**, sul commit `6e74aa9` (annotato dal 7, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1425 test e gli 8 di
  concorrenza; `:6e74aa9…` è su GHCR.

*Completato quando*
- **Il comando restituisce 0 in produzione prima del deploy della
  migrazione dell'indice. Da fare (maintainer):**
  `SAGRA_TAG=<sha> docker compose run --rm app php artisan people:credential-conflicts`
  con l'immagine nuova, poi `scripts/deploy.sh <sha>`. Se il comando non
  restituisce 0, la migrazione si ferma comunque, e resta la versione in
  esecuzione.
- La suite è verde in locale e in CI.

*Deviazioni dal piano*
1. **Nessuna migrazione correttiva delle email.** La query 2 di S.1 va
   ripetuta in produzione, e la ripete il comando: è la sua terza lista.
   La produzione era vuota il 3/12/2026. Da luglio ogni scrittura passa dal
   mutator che normalizza: non c'è nessun `DB::table` né `update` grezzo
   sulle email. Se il comando trova righe, la migrazione va scritta prima
   del deploy, dopo aver risolto le collisioni nello stesso tenant (la
   seconda lista).
2. **Niente `--dry-run`.** Il comando non scrive niente: è già lui il
   controllo che D41 chiede. Si chiama `people:credential-conflicts`, senza
   opzioni.
3. **La regola degli account vale per tutte le verifiche**, non solo per
   `NewPasswordController`, nominato dal piano. Con l'indice nuovo, ogni
   verifica che confronta l'email esatta finisce in 500: invito account,
   cambio d'email, registrazione.
4. **La migrazione controlla da sé i conflitti**, oltre al comando. Se il
   comando viene saltato, il deploy si ferma con un messaggio chiaro, e
   non sull'errore dell'indice, che stamperebbe l'email nel log.
5. **Il login non cambia:** cerca l'email esatta, già minuscola. Una riga
   con maiuscole (la terza lista) non accede finché non viene normalizzata.
6. **Il messaggio cambia.** Nel cambio d'email, un'email che è già di un
   altro account dà ora «Questa email è già usata da un altro account.».
   Prima dava i messaggi di `unique` («Questa email è già registrata.» e
   simili), che facevano pensare alla stessa associazione.

**Il piano originale**

*Prima del cambio (P1 dell'audit)*
- `AuthenticationTest::test_login_is_throttled_after_five_failures`;
- `test_a_soft_deleted_account_cannot_log_in`;
- `test_a_manager_lands_on_the_overview`;
- `PasswordResetTest::test_an_invalid_token_is_rejected`.

*Cosa*
- comando di controllo `people:credential-conflicts --dry-run`: elenca le
  righe con password e la stessa `lower(email)`, e le collisioni di maiuscole
  tra righe attive dello stesso tenant;
- indice unico parziale su `lower(email)` `WHERE password IS NOT NULL AND
  deleted_at IS NULL`, al posto di `people_account_email_unique` su `email`
  di S.2b. La validazione in `NewPasswordController` e l'indice
  sull'email esatta sono già fatti (S.2b, 3/12/2026);
- migrazione correttiva delle email non normalizzate, se la query 2 di S.1,
  ripetuta prima di questo step, trova casi (a dicembre 2026 la produzione
  era vuota). Gira dopo gli indici parziali di 1.4, quindi può collidere
  solo con righe attive, e le collisioni vanno risolte **prima**.

*Test*
- `CredentialConflictsCommandTest`: due righe con password e la stessa
  `lower(email)` vengono elencate ed escono con codice diverso da 0; nessun
  conflitto → 0;
- dare una password a una seconda riga con la stessa email scritta con
  maiuscole diverse → errore di validazione, non 500. Con l'email identica
  questo è già coperto da S.2b.

*Completato quando* il comando restituisce 0 in produzione prima del deploy
della migrazione dell'indice.

### 7 — Minimizzazione dei dati esposti (ADR-010, punto 4) ✔ fatto (8/12/2026, deploy da fare)

Dipende da: 0.3, 0.6 · Decisione: D26 · Stima: 1 giorno

**Esito.** Le pagine ricevono meno dati personali. `auth.user` porta solo i
quattro campi che il frontend legge: il modello `Person`, con il tenant e
il suo `invite_token` quando una pagina li ha caricati, non arriva più a
ogni pagina. Nel roster del responsabile telefono ed email arrivano
mascherati. «Mostra» li chiede per una persona alla volta, e lascia nel
log chi ha guardato e chi. Il roster dell'organizzatore resta in chiaro.
Test: 10 PHP nuovi (1435 in tutto), 2 invertiti, e 5 Vitest (111 in
tutto).

*Codice*
- **`HandleInertiaRequests::user()`:** `auth.user` è `id`, `name`,
  `email`, `email_verified_at` (in ISO 8601), oppure null per l'ospite.
  Sono i campi che leggono il menu utente, il profilo e il suo avviso di
  verifica.
- **Il tipo `User`** (`resources/js/types`) descrive le stesse quattro
  chiavi; l'email può mancare a chi entra con il link. Via `avatar`,
  `created_at` e `updated_at`, e le due `AvatarImage` che leggevano un
  avatar che il server non ha mai mandato: resta l'iniziale.
- **Il roster del responsabile** (`ManagerScope::roster`) chiede a
  `PersonRoster::rows` i contatti nascosti:
  - il telefono tiene le ultime tre cifre (`+39 333 1234567` →
    `+•• ••• ••••567`); con sei cifre o meno, nessuna;
  - l'email tiene la prima lettera e il dominio
    (`anna.ricci@example.com` → `a•••@example.com`);
  - `contactHidden` dice che c'è qualcosa da mostrare. Il roster
    dell'organizzatore lo ha sempre falso, e i contatti in chiaro.
- **`GET /manage/people/{person}/contact`**
  (`ManagerAreaController::contact`, nel gruppo `manager`):
  - risponde solo per una persona del roster dell'edizione corrente, con
    la stessa query del roster (`ManagerScope::rosterQuery`); altrimenti
    404, come per un'altra associazione;
  - restituisce `phone` ed `email` con `Cache-Control: no-store`;
  - scrive `Roster contact shown` nel log, con `actor` e `person` (gli id,
    nessun contatto).
- **Frontend:** `PeopleRoster` riceve una funzione `reveal`. Con quella,
  accanto ai contatti nascosti c'è «mostra», e la riga mostra i contatti
  ottenuti; se la richiesta fallisce dice «Non riesco a mostrare il
  contatto: riprova.». `Manage/People` la passa con una `fetch` all'endpoint.
- **Documentazione:** «Dati esposti» in `dominio-e-decisioni.md`.

*Test invertiti*
- **`test_bug_adr010_auth_user_leaks_tenant_invite_token`** diventa
  `test_auth_user_carries_no_tenant`, sulle stesse 4 pagine: niente
  `auth.user.tenant`, e il token non compare nelle props. Solo Gestione
  turni lo contiene, una volta, nel link d'invito (vedi le deviazioni).
- **`test_auth_user_is_the_person_model_minus_the_secrets`** (le 12 chiavi
  del modello, dallo 0.6) diventa
  `test_auth_user_carries_only_what_the_frontend_reads`: le quattro chiavi
  esatte e i loro valori, per ogni ruolo.

*Test nuovi*
- **`RosterContactsTest`** (6):
  - nel roster del responsabile i contatti sono mascherati, e nessuno
    compare in chiaro nella pagina; un numero corto non tiene cifre; chi
    non ha contatti non ha niente da mostrare;
  - «mostra» restituisce i contatti, senza cache, e scrive la riga di log
    con attore e persona;
  - 404, senza log, per chi è in un'altra area, per un organizzatore
    iscritto nell'area e per un'altra associazione;
  - «mostra» segue l'edizione del roster: un volontario dell'anno scorso
    è 404 finché il responsabile non sceglie quell'edizione;
  - un volontario riceve 403;
  - il roster dell'organizzatore (`/people`) resta in chiaro.
- **`CrossTenantMatrixTest`:** la rotta nuova è nella matrice (49 rotte).
- **`PeopleRoster.test.ts`** (3 nuovi): «mostra» sostituisce la maschera
  con i contatti e sparisce; un errore lo dice e lascia riprovare; senza
  `reveal` non c'è «mostra».
- **`Manage/People.test.ts`** (2): la `fetch` all'endpoint della persona,
  e la maschera che resta se il server rifiuta.

I test invertiti, e cinque dei sei di `RosterContactsTest`, falliscono sul
codice di prima (verificato). Il sesto, «404 fuori dal roster», passava
perché la rotta non esisteva: ora protegge l'endpoint. Dei Vitest, falliscono
sul componente di prima i due che premono «mostra».

*Verifiche (in locale)*
- **Mutazioni: 22 su 22 uccise.** Quelle PHP su SQLite e su PostgreSQL,
  quelle del frontend con Vitest:
  - `auth.user`: di nuovo il modello; un campo in più; la data di verifica
    come oggetto;
  - il roster: contatti in chiaro per il responsabile; il telefono con
    tutte le cifre, o con tre cifre anche se corto; l'email con tutta la
    parte prima della `@`; `contactHidden` vero senza contatti, o anche
    per l'organizzatore; gli organizzatori nel roster;
  - «mostra»: senza il controllo sul roster; sulle aree di ogni edizione;
    senza la riga di log, o senza l'attore; con la cache;
  - il componente: «mostra» che resta dopo, la maschera che resta, nessun
    messaggio d'errore, «mostra» senza `reveal` o senza contatti;
  - la pagina: la risposta d'errore ignorata; la persona sbagliata.
- Le suite: SQLite e PostgreSQL 1435 test, concorrenza 8, frontend 111.
  Pint, ESLint e Prettier puliti; `npm run build` passa.
- **In CI**, sul commit `2df5d43` (annotato dal 5.5, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1435 test e gli 8 di
  concorrenza; `:2df5d43…` è su GHCR.

*Completato quando*
- **Il test bug è invertito, `SharedPropsTest` controlla le chiavi esatte,
  `/people` resta in chiaro e `PeopleRoster.test.ts` è aggiornato:** vedi
  sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):** il deploy. Nessuna migrazione.

*Deviazioni dal piano*
1. **Il link d'invito della Gestione turni resta.** Contiene il token, ed
   è il pannello con cui il responsabile condivide il link di iscrizione
   (D16). Il piano voleva fuori dalle props il `tenant.invite_token`
   portato da `auth.user`, ed è fuori. Lo step 9.4 lo toglierà dalle
   edizioni concluse (D27).
2. **I contatti nella Gestione turni restano in chiaro**, accanto a chi è
   iscritto a un turno: servono per contattarlo, il caso in cui ADR-010
   li vuole. Il piano nominava solo il roster.
3. **«Mostra» è una `GET` con `fetch`**, non una visita Inertia: legge e
   basta (la riga di log a parte), e la pagina non si ricarica. È la prima
   chiamata JSON del frontend.
4. **La riga di log va nel log dell'applicazione**, non in una tabella: il
   piano diceva «una riga di log». Nessun dato personale, solo gli id.
5. **Tolto l'avatar** dal tipo `User` e dai due componenti che lo
   leggevano: non è mai esistito sul server.
6. **La ricerca nel roster del responsabile** trova per nome, e per
   telefono ed email solo sulla parte visibile della maschera, o su quella
   intera dopo «mostra».

**Il piano originale**

*Cosa*
- `auth.user` con campi espliciti (`id`, `name`, `email`, e solo ciò che il
  frontend legge) e un tipo TypeScript che li descrive. Fino al 13 il tipo è
  solo documentazione: la verifica è `SharedPropsTest` sulle chiavi esatte;
- nessun `tenant.invite_token` nelle props di chi non è organizzatore;
- telefono ed email mascherati nel roster del responsabile, con "mostra" che
  chiama un endpoint dedicato e scrive una riga di log (attore e persona).

*Test*
- si inverte `test_bug_adr010_auth_user_leaks_tenant_invite_token`;
- `SharedPropsTest` sulle chiavi esatte;
- nel roster dell'organizzatore (`/people`) i contatti restano in chiaro;
- `PeopleRoster.test.ts` aggiornato.

### 8 — Requisiti per un'associazione esterna

**8.0 — Ingresso su invito ✔ fatto (8/12/2026)** · Dipende da: S.2b ·
Decisione: D22 · Stima: 0,5 giorni

**Esito.** Con la registrazione chiusa, una nuova associazione entra con
un invito monouso. `tenants:invite <email>` stampa il link
`/register?invite=…`. Il link apre il form di registrazione con l'email
invitata, e vale solo per quella. L'invito si consuma nella transazione che
crea l'associazione: due registrazioni con lo stesso invito ne creano una
sola. Senza un invito valido `/register` risponde 404, come prima. Test: 11
PHP nuovi (1379 in tutto), uno di concorrenza (8 in tutto) e 2 Vitest (103
in tutto). Con l'8.0 il codice della T1 è completo.

*Codice*
- **Tabella `registration_invites`.** È una migrazione nuova e non tocca
  dati. Contiene:
  - l'email, che viene cancellata quando l'invito è usato;
  - `token_hash`, SHA-256 e unico;
  - `expires_at` e `used_at`;
  - `tenant_id`, l'associazione nata dall'invito. È null finché l'invito
    non viene usato, e torna null se l'associazione viene cancellata.

  Il nome non è `invites`, perché `tenants.invite_token` è già il link
  `/join` dei volontari.
- **`App\Models\RegistrationInvite`:**
  - `issue()` crea l'invito e restituisce il token in chiaro, solo in quel
    momento. Revoca l'invito ancora pendente per la stessa email, e
    cancella gli inviti scaduti;
  - `findValid()` trova un invito non usato e non scaduto. Un token che non
    è una stringa (`?invite[]=…`) conta come nessun invito;
  - `claim()` segna l'invito come usato, e ne cancella l'email, con un
    update condizionato. Di due richieste sullo stesso invito ne vince una
    sola.
- **`tenants:invite <email> [--days=14]`** (`InviteAssociation`):
  - mette l'email in minuscolo e la valida con le regole del form,
    `unique:people,email` compreso;
  - accetta da 1 a 90 giorni;
  - stampa il link e la scadenza.
- **`Registration::invite()`** legge l'invito dalla richiesta: in query
  sulla pagina, nel campo `invite` del form.
- **`EnsureRegistrationOpen`:** con la registrazione chiusa lascia passare
  GET e POST solo se portano un invito valido.
- **`RegisteredUserController`:**
  - la pagina riceve il token e l'email dell'invito;
  - con un invito, l'email deve essere quella invitata. Altrimenti
    l'errore è «Usa l'email a cui è arrivato l'invito.»;
  - nella transazione l'invito si consuma per primo. Poi nascono
    associazione e organizzatore, e l'invito viene collegato
    all'associazione. Se il consumo non riesce, la risposta è 404 e non si
    scrive niente;
  - il throttle sul POST (5 al minuto, da S.2a) resta.
- **`auth/Register.vue`:** il form porta il token in un campo che non si
  vede. L'email arriva già compilata e in sola lettura, e la descrizione
  dice che si tratta di un invito.
- **Documentazione:**
  - `DEPLOY.md`: la sezione «Inviting an association», e il rimando dal
    primo deploy;
  - la nota su D22 in `docs/dominio-e-decisioni.md`.

*Test nuovi* (`RegistrationInviteTest`, con un'associazione già presente,
cioè con la registrazione chiusa):
- senza invito, o con un invito vuoto, falso o passato come array, il GET
  risponde 404. Un POST con un invito falso risponde 404;
- un invito valido apre la pagina con il token e l'email;
- un invito valido crea associazione e organizzatore. L'invito risulta
  usato, senza email e collegato all'associazione, e il link non apre più;
- un invito usato o scaduto risponde 404, su GET e su POST, e non crea
  associazioni;
- un'email diversa da quella invitata viene rifiutata, e l'invito resta
  valido;
- `claim()` riesce una volta sola;
- il comando:
  - il link stampato apre la pagina;
  - nel database c'è solo l'hash;
  - la scadenza è di 14 giorni, o quella data con `--days`;
  - un nuovo invito per la stessa email revoca quello pendente, ma non
    quelli già usati né quelli di altre email. Gli inviti scaduti vengono
    cancellati;
  - un'email non valida o già di una persona, e un numero di giorni pari a
    0 o non numerico, danno errore e nessun invito.

*In concorrenza* (`RegistrationInviteRaceTest`, gruppo `pgsql`): due POST
con lo stesso invito danno un 302 e un 404. Nascono una sola associazione
nuova e un solo organizzatore, e l'invito è collegato a quell'associazione.

*Vitest* (`Register.test.ts`):
- con l'invito, il form manda il token e l'email, e l'email è in sola
  lettura;
- senza invito, l'email è libera e il campo dell'invito è vuoto.

Ho verificato i test sul codice di prima, con middleware e controller
vecchi. Falliscono i cinque test PHP che aprono la pagina o creano
l'associazione, e quello di concorrenza. I test del 404 passano anche lì:
è il comportamento di S.2a, che resta.

*Verifiche (in locale)*
- **Mutazioni: 30 su 30 uccise.** I test PHP girano su SQLite e su
  PostgreSQL. Dove indicato contano la suite di concorrenza o Vitest.
  - Nel modello:
    - il token cercato o salvato in chiaro;
    - un invito usato, o scaduto, ancora valido;
    - nessun controllo sul tipo del token;
    - la revoca degli inviti di ogni email, anche di quelli usati, o di
      nessuno; gli inviti scaduti tenuti;
    - l'email tenuta dopo l'uso;
    - il consumo senza condizione (lo prendono anche i test di
      concorrenza).
  - Nel middleware e in `Registration`: gli inviti ignorati, tutto
    lasciato passare, l'invito letto solo dalla query.
  - Nel controller:
    - nessun vincolo sull'email;
    - nessun consumo;
    - il consumo senza guardarne l'esito, o dopo aver creato
      l'associazione. Questi due li prende la concorrenza: la seconda
      richiesta finisce in un 500 sullo slug;
    - nessun collegamento all'associazione;
    - la pagina senza token o senza email.
  - Nel comando:
    - l'email non messa in minuscolo;
    - nessuna regola `unique` o `email`;
    - i giorni ignorati o non validati;
    - il successo anche con errori.
  - In `Register.vue` (Vitest): il form senza token, l'email non
    compilata, l'email modificabile.
- Le suite: SQLite e PostgreSQL 1379 test, concorrenza 8, frontend 103.
  Pint, ESLint e Prettier puliti.
- **La CI del commit `3f2c903` era rossa per un test che l'8.0 non tocca.**
  Il job PostgreSQL ha fallito
  `AreaLifecycleTest::test_renaming_an_area_changes_its_name_and_family_only`
  (`shifts.0.id`: 1427 invece di 1426). Il test ha due turni alla stessa
  ora, in Cucina e al Bar, e `/me` ordinava solo per `starts_at`.
  PostgreSQL non dà un ordine fisso alle righe a pari merito: dipende dal
  piano e da dove stanno le righe nella tabella, e una riga aggiornata va
  in fondo. Era probabilmente anche il fallimento non riprodotto del 5.3.
  - **La correzione**, nel commit successivo: `/me` ordina per
    `starts_at` e poi per id.
  - **Il test** `SignupFlowTest::test_shifts_at_the_same_time_keep_a_stable_order`
    lo riproduce sempre su PostgreSQL. Due turni alla stessa ora; il primo
    viene aggiornato, e senza correzione esce per secondo (3 run su 3).
    Con la correzione passa (3 run su 3), anche il test della CI.
  - **Ancora aperto:** il calendario, la gestione turni e `ManagerScope`
    ordinano solo per `starts_at` e hanno lo stesso difetto. Restano fuori
    da questa correzione: li ho proposti come lavoro separato.

- **In CI**, sul commit `341ff14` (annotato dal 3.1, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1380 test e gli 8 di
  concorrenza. `:341ff14…` è su GHCR. Il commit `3f2c903` non ha
  l'immagine, per il job rosso descritto sopra.

*Completato quando*
- **Senza invito → 404; invito valido → tenant creato; invito usato o
  scaduto → 404:** vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - il deploy con la migrazione (`registration_invites`, una tabella
    nuova);
  - poi `tenants:invite` per la seconda associazione del pilota.

*Deviazioni dal piano*
1. **L'invito è legato a un'email.** Il piano non lo diceva. Senza questo
   vincolo, chiunque riceva il link, perché inoltrato o finito in una
   chat, crea l'associazione con la propria email. Con il vincolo il link
   serve solo alla persona invitata, e la sua email viene poi verificata.
2. **Un nuovo invito per la stessa email revoca quello pendente**, come
   per i link magici e le password. Per un link perso o scaduto basta
   rilanciare il comando, e resta valido un solo link.
3. **Il comando rifiuta un'email che il form rifiuterebbe**, cioè già di
   una persona: quell'invito non servirebbe.
4. **L'invito si consuma per primo nella transazione.** Il piano diceva
   «alla creazione del tenant». Consumandolo dopo, due richieste parallele
   arrivano entrambe all'inserimento, e la seconda finisce in un 500
   sull'email o sullo slug. Così invece la seconda aspetta la prima e
   riceve un 404.
5. **La pagina resta in inglese**, come quella di login. È in italiano
   solo la riga sull'invito, come il campo dell'associazione. La
   traduzione delle pagine di accesso non fa parte di questo step.
6. **L'invito non tiene dati personali più del necessario (GDPR).** Un
   invito usato perde l'email: ce l'ha già l'organizzatore, e la
   cancellazione della persona (1.4) non deve lasciarne copie in giro. Gli
   inviti scaduti, che hanno l'email di chi non è entrato, vengono
   cancellati al successivo `tenants:invite`.

**Il piano originale**

- *Cosa:*
  - comando `tenants:invite <email>`, che salva un invito (hash del token,
    `expires_at`, `used_at`) e stampa l'URL `/register?invite=…`;
  - `/register` (GET e POST, con il token in un campo nascosto) è accessibile
    con `REGISTRATION_ENABLED` spento solo con un invito valido;
  - l'invito si consuma alla creazione del tenant;
  - throttle sul POST.
- *Test:* senza invito → 404; invito valido → tenant creato; invito usato o
  scaduto → 404.

**8 — Informativa, accettazione, font ✔ fatto (8/12/2026, testi e deploy
da fare)** · ADR-010 · Dipende da: 8.0 · Decisione: D22 · Stima: 1,5 giorni
di codice, più la parte non tecnica

**Esito.**
- **L'informativa.** Ogni istanza mostra ai volontari un'informativa sulla
  privacy. La linkano `/join`, il recupero dell'accesso, «I tuoi dati» su
  `/me` e la registrazione. Il titolare è l'associazione, con il contatto
  che l'organizzatore mette nelle impostazioni.
- **L'accettazione.** Su Fieste SaaS (`LEGAL_SAAS=true`) l'associazione
  accetta termini e accordo art. 28. Lo fa alla registrazione, oppure dalla
  pagina a cui viene mandato ogni organizzatore finché nessuno ha accettato.
  Versione, data e autore stanno sul tenant.
- **I font.** Li serve l'app: le pagine non caricano niente da altri host.
- **I testi.** Sono bozze: termini e accordo hanno ancora dei
  `[da completare: …]`.
- **Test.** PHP: 2 prima del cambio e 16 nuovi (1458 in tutto). Vitest: 8
  nuovi (120).

*Codice*
- **Font:** `@fontsource/instrument-sans` alla versione esatta 5.3.0,
  pesi 400, 500 e 600, importato in `app.ts`: Vite lo mette nella build.
  Da `app.blade.php` tolti i due link a `fonts.bunny.net`. Il pacchetto è
  autentico: stesso repository e stessi maintainer di tutti i pacchetti
  Fontsource. Ho scelto la 5.3.0, di luglio, invece della 5.3.1, uscita da
  due giorni.
- **I documenti, in `resources/legal/`**, in Markdown:
  - `informativa.md`: il modello per i volontari, artt. 13-14. Descrive i
    dati che l'app tratta davvero, comprese le regole di visibilità dei
    responsabili (step 7 e 5.5) e i backup di 30 giorni;
  - `termini.md`: i termini del servizio;
  - `accordo-trattamento.md`: l'accordo art. 28, con le misure di
    sicurezza (allegato A) e i sub-responsabili (allegato B).
- **`App\Support\Legal`:**
  - `saas()` legge `fieste.legal.saas`, cioè `LEGAL_SAAS`, spento di
    default;
  - `TERMS_VERSION` vale `2027-01`. Va cambiata quando cambia la sostanza
    dei termini, e allora ogni associazione accetta di nuovo;
  - `mustAccept()` è vero per un organizzatore su SaaS la cui associazione
    non ha accettato la versione corrente;
  - `render()` trasforma il Markdown in HTML togliendo l'HTML, e solo dopo
    riempie `{associazione}` e `{contatto}`, con i valori escapati. Il nome
    di un'associazione non diventa mai markup, nemmeno un link Markdown;
  - `privacyNotice()` usa il nome e il contatto dell'associazione, oppure
    dei testi generici.
- **`LegalController` e le rotte:**
  - `/informativa` mostra l'informativa dell'associazione di chi è dentro,
    e quella generica a tutti gli altri;
  - `/join/{token}/informativa` mostra quella dell'associazione
    dell'invito, e risponde 404 a un token sconosciuto;
  - `/termini` e `/accordo-trattamento` rispondono 404 se SaaS è spento;
  - `/termini/accetta` (GET e POST) è solo per gli organizzatori. Se non
    c'è niente da accettare porta alla dashboard; altrimenti salva
    versione, data e autore.
- **`EnsureTermsAccepted`**, in coda al gruppo web: manda a
  `/termini/accetta` l'organizzatore per cui vale `mustAccept()`, su
  qualunque rotta tranne `legal.*`, `privacy.*` e `logout`.
- **Migrazione `tenants`:** `terms_version`, `terms_accepted_at` e
  `terms_accepted_by` (verso `people`, a null se la riga sparisce). Sono
  colonne nuove e facoltative: niente backfill.
- **Registrazione:** con SaaS, la casella `terms` è obbligatoria, e la
  transazione salva l'accettazione sul tenant nuovo.
- **Impostazioni dell'organizzazione:** il campo facoltativo «Contatto per
  la privacy», salvato in `settings.privacy_contact`.
- **Frontend:**
  - le pagine `Legal/Document` (l'HTML del server, con stili propri) e
    `Legal/Accept`;
  - la casella con i link in `auth/Register`;
  - i link all'informativa in `Volunteer/Join`, `Volunteer/Recover`,
    `Volunteer/Home` e `auth/Register`.
- **Documentazione:**
  - `docs/legale/registro-dei-trattamenti.md`, la bozza del registro del
    responsabile (art. 30.2);
  - `DEPLOY.md`, la sezione «Fieste SaaS: terms, DPA and the privacy
    notice»;
  - `LEGAL_SAAS` in `.env.example` e in `.env.docker.example`;
  - la nota su D22 e la voce «Informativa e termini» in
    `docs/dominio-e-decisioni.md`.

*Prima del cambio* (`RegistrationTest`, scritti e verdi sul codice di
prima):
- `test_slug_collision_gets_a_suffix`: con `pro-loco-test` e
  `pro-loco-test-2` già presi, lo slug nuovo è `pro-loco-test-3`;
- `test_uppercase_email_is_rejected_not_normalized`: un'email con le
  maiuscole è un errore del form. Non nascono né associazione né persona.

Restano verdi dopo il cambio.

*Test nuovi*
- **`tests/Feature/Legal/PrivacyNoticeTest.php`, 5 test:**
  - `/join` passa il token, e l'informativa dell'invito nomina
    l'associazione e il suo contatto;
  - un invito sconosciuto non ha informativa;
  - un volontario legge quella della sua associazione, un ospite quella
    generica, senza segnaposto rimasti;
  - un nome con `<img onerror>` e un link `javascript:`, e un contatto con
    `<script>`, arrivano escapati;
  - l'organizzatore imposta il contatto, che si ritrova nelle impostazioni
    e nell'informativa.
- **`tests/Feature/Legal/TermsAcceptanceTest.php`, 8 test, con SaaS
  acceso:**
  - un organizzatore senza accettazione viene mandato alla pagina da
    `/dashboard`, `/people`, `/organization` e `/me`, e anche da una POST,
    che non crea niente. La pagina, i due documenti, l'informativa e il
    logout restano aperti;
  - l'accettazione salva versione, data e autore. Dopo, la dashboard si
    apre, e una seconda POST non cambia la data;
  - senza la casella c'è l'errore, e non si salva niente;
  - una versione nuova chiede di accettare di nuovo, con il titolo «I
    termini sono cambiati»;
  - responsabili e volontari non vengono fermati, e un responsabile non
    può accettare (403);
  - senza SaaS: niente termini (404), niente richiesta, l'accettazione
    porta alla dashboard senza salvare;
  - la registrazione con invito chiede la casella, poi salva versione,
    data e autore;
  - senza SaaS, la registrazione non chiede niente e non salva niente.
- **`tests/Feature/Architecture/NoExternalHostsTest.php`, 3 test:**
  - `app.blade.php` non nomina host;
  - gli script e i fogli di stile di `/login` vengono dall'app;
  - il CSS della build ha il `@font-face` di Instrument Sans, e non
    carica niente da altri host.

  Gli ultimi due leggono la build, come ogni test che apre una pagina: la
  CI la fa prima dei test backend.
- **Vitest (8):**
  - `Register.test.ts`, 2 test: con SaaS, la casella e i link, e la
    risposta inviata; senza SaaS, nessuna casella, ma il link
    all'informativa;
  - `Join.test.ts`: il link all'informativa con il token;
  - `Recover.test.ts`: il link all'informativa;
  - `Legal/Accept.test.ts`, 2 test: i due link e la casella inviata; il
    titolo del rinnovo;
  - `Legal/Document.test.ts`, 2 test: il documento con la versione; e
    senza la versione per l'informativa.

*Test aggiornati*
- `CrossTenantMatrixTest`: `privacy.join` va tra le rotte con un token
  invece di un id, come `join.show`.
- `AccessMatrixTest::test_organizer_routes_refuse_every_other_role` non è
  cambiato. Ha deciso il comportamento di `/termini/accetta` senza SaaS:
  porta alla dashboard invece di rispondere 404, perché nessuna rotta da
  organizzatore risponde 404 a un organizzatore.

Sul codice di prima falliscono 15 dei 16 test PHP nuovi e tutti gli 8
Vitest (verificato). I tre test architetturali falliscono sul layout e
sulla build di prima. Passa solo `test_an_unknown_invite_has_no_notice`,
perché la rotta non esisteva e rispondeva comunque 404: ora protegge la
rotta.

*Verifiche (in locale)*
- **Mutazioni: 35 su 35 uccise.** Quelle PHP su SQLite e su PostgreSQL,
  quelle del frontend con Vitest:
  - `mustAccept`: anche senza SaaS; anche per i responsabili; con
    qualunque versione accettata;
  - il middleware: senza le pagine legali o senza il logout tra le
    eccezioni; il middleware tolto;
  - l'accettazione:
    - senza autore;
    - con una versione vecchia;
    - senza la casella obbligatoria;
    - di nuovo anche se già accettata;
    - il rinnovo sempre falso;
  - le pagine: termini e accordo anche senza SaaS; l'informativa dell'invito
    di un'associazione qualunque; quella di chi è dentro sempre generica;
    il nome dell'associazione mai usato; nessun contatto di riserva; i
    valori non escapati; i segnaposto non riempiti;
  - le impostazioni: il contatto non salvato, o non mostrato;
  - la registrazione:
    - senza casella;
    - con la casella anche senza SaaS;
    - l'accettazione non salvata, o salvata anche senza SaaS;
    - la pagina senza la versione;
  - il link a `fonts.bunny.net` di nuovo nel layout;
  - Vitest:
    - il link di `/join` senza token;
    - la casella sempre presente, o non collegata al form, in
      registrazione e in accettazione;
    - la registrazione senza il link all'informativa;
    - l'accettazione senza il link all'accordo, o senza il titolo del
      rinnovo;
    - la versione sempre mostrata.

  I link all'informativa in `/me` e il campo nelle impostazioni non hanno
  un Vitest: il backend del contatto è coperto, il link è una riga.
- **Le suite:** SQLite e PostgreSQL 1458 test, concorrenza 8, frontend
  120. Pint, ESLint e Prettier puliti, compreso il Markdown dei documenti;
  `npm run build` passa.
- **Un errore mio, trovato da PostgreSQL.** Al primo giro
  `terms_accepted_at` era `timestampTz`, e la run su PostgreSQL ha dato 3
  fallimenti:
  - `TimezoneConventionTest` vuole ogni colonna `timestampTz` letta con il
    cast `LocalDateTime` (step 1.8);
  - i due test sulla data letta in UTC.

  L'ho reso `timestamp`, come gli istanti delle migrazioni recenti
  (`registration_invites`, `heartbeats`). Poi ho ripetuto le suite e tutte
  le mutazioni PHP.
- **In CI**, sul commit `578b925` (annotato dall'8.1, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1458 test e gli 8 di
  concorrenza; `:578b925…` è su GHCR.

*Completato quando*
- **I test sono verdi:** vedi sopra. La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - il deploy con la migrazione (`tenants`, tre colonne nuove e
    facoltative). Senza `LEGAL_SAAS` cambiano solo l'informativa, i link e
    i font;
  - mettere il contatto per la privacy nelle impostazioni della propria
    associazione;
  - i documenti: completare i `[da completare: …]` di `termini.md` e
    `accordo-trattamento.md` (fornitore, costi, foro, fornitori di server
    ed email) e la base del trasferimento nel registro. Poi farli rivedere
    da un consulente, prima di accendere `LEGAL_SAAS`. Le bozze non sono
    una consulenza legale.
- **Condizione per il primo tenant esterno**, come da piano: i documenti
  firmati, cioè accettati, e la produzione sulla VPS UE (8.1).

*Deviazioni dal piano*
1. **I documenti sono bozze nel repository, non documenti pronti.**
   L'informativa, i termini e l'accordo sono in `resources/legal`, perché
   l'app li mostra; il registro è in `docs/legale`. L'elenco dei
   sub-responsabili è l'allegato B dell'accordo, non un documento a parte:
   l'art. 28 lo vuole comunicato all'associazione, e così sta nel testo che
   accetta. Senza le parti da completare non sono pronti, e lo step lo dice
   nel suo stato.
2. **`LEGAL_SAAS`, spento di default.** Il piano chiedeva l'accettazione
   per ogni tenant. Ma l'immagine è la stessa per il self-hosting, dove chi
   la gestisce è titolare e non firma niente con Fieste. Il flag decide
   anche se `/termini` e `/accordo-trattamento` esistono. Con il flag
   acceso, l'accettazione vale per ogni registrazione, non solo per quelle
   su invito.
3. **Le informative sono due, dell'associazione e generica.** Il titolare
   è l'associazione, quindi l'informativa ne porta il nome. Da `/join` lo
   prende dall'invito, e per chi è dentro dalla sessione. Il recupero
   dell'accesso, dove l'associazione non si sa, mostra quella generica. Non
   ho usato lo slug nell'URL per non rendere enumerabili le associazioni.
4. **Il contatto per la privacy nelle impostazioni**, non chiesto dal
   piano. L'art. 13 vuole i dati di contatto del titolare, e un'informativa
   ospitata da Fieste non li avrebbe. Senza il contatto, l'informativa
   rimanda ai referenti dell'associazione.
5. **«La pagina del magic link» è il recupero dell'accesso**, dove si
   chiede il link. Ho messo il link anche in «I tuoi dati» su `/me`, dove
   arriva chi entra con il link, perché il link magico non ha una pagina
   sua.
6. **L'autore è l'id della persona**, senza copia del nome o dell'email.
   Se l'organizzatore si cancella, l'anonimizzazione (1.4) toglie anche il
   suo nome dall'accettazione. Resta l'associazione, che è la parte del
   contratto. Se serve una prova più forte, la soluzione va decisa con il
   consulente.
7. **Senza SaaS, `/termini/accetta` porta alla dashboard** invece di
   rispondere 404, come quando l'associazione ha già accettato. Lo chiede
   la matrice degli accessi: nessuna rotta da organizzatore risponde 404 a
   un organizzatore.

**Il piano originale**

- *Prima del cambio:* `RegistrationTest::test_slug_collision_gets_a_suffix` e
  `test_uppercase_email_is_rejected_not_normalized`.
- *Fuori dal codice:*
  - modello di accordo art. 28 (DPA);
  - modello di informativa che l'associazione fa propria;
  - registro dei trattamenti;
  - elenco dei sub-responsabili.
- *Codice:*
  - link all'informativa in `/join`, nella pagina del magic link e nella
    registrazione;
  - accettazione di termini e DPA alla registrazione su invito, con versione,
    data e autore salvati sul tenant. Un organizzatore di un tenant senza
    accettazione viene reindirizzato alla pagina di accettazione;
  - font serviti in locale, al posto di `fonts.bunny.net`.
- *Test:*
  - `/join` mostra il link all'informativa;
  - un organizzatore senza accettazione non apre `/dashboard`;
  - l'accettazione salva versione, data e autore;
  - un test architetturale: nessun host esterno in `app.blade.php`.
- *Completato quando* i test sono verdi, il deploy è fatto e i documenti sono
  pronti.
- *Condizione per il primo tenant esterno* (non per lo step): i documenti
  firmati e la produzione su una VPS in UE (8.1).

**8.1 — Trasloco della produzione sulla VPS UE ✔ fatto (9/12/2026, il
trasloco da fare)** · Dipende da: S.3, 2.2b, 2.3 · Decisione: D38 · Stima:
0,5 giorni più le operazioni

**Esito.**
- **La procedura.** `DEPLOY.md` ha una sezione «Moving to a new server»:
  prima del giorno, il giorno, le verifiche, come tornare indietro e il
  dopo. Stesso dominio e stesso `.env`. L'ultimo backup si ripristina prima
  che parta qualunque cosa. Il record DNS è «DNS only». Poi `deploy.sh`
  avvia lo sha che girava a casa.
- **La prova.** `scripts/smoke/move.sh`, nel job `image-smoke`, fa il
  trasloco tra due installazioni con i comandi di `DEPLOY.md`:
  - una volontaria entrata con un link magico resta dentro con il solo
    cookie remember;
  - una push raggiunge l'iscrizione che aveva fatto prima del trasloco.

  Le controprove mostrano che cosa farebbero una `APP_KEY` o una coppia
  VAPID rigenerate.
- **Un errore in `DEPLOY.md`.** Il primo deploy diceva di generare le chiavi
  VAPID con `webpush:vapid`. Senza `--show` il comando non le stampa: cerca
  di scriverle in un `.env` che nel container non c'è, e fallisce.
- **Il trasloco vero resta da fare (maintainer).**
- **Test.** Il codice dell'app non cambia: le suite restano quelle (1458
  PHP, 8 di concorrenza, 120 Vitest). Lo smoke nuovo ha 22 controlli.

*Codice*
- **`scripts/smoke/move.sh`**, con `lib.sh` come gli altri smoke.
  - **Il vecchio server.** Gira su una copia dell'immagine sotto test, in un
    repository suo e con un'etichetta sua, come in `deploy-rollback.sh`:
    `deploy.sh` toglie le altre immagini del suo repository, e la pulizia
    toglie la copia senza toccare `SMOKE_IMAGE`. Si installa con
    `deploy.sh`.
  - **I dati:**
    - una volontaria con il solo telefono e un link magico;
    - un evento con il servizio fra un mese, perché `deploy:allowed` lasci
      passare;
    - un allegato, con il suo file.
  - **Il telefono** è `curl` nel container dell'app, con un cookie jar. La
    volontaria apre il link e poi `/me`. Si iscrive alle push con il POST
    del browser, token CSRF compreso, e una chiave P-256 vera.
  - **Il trasloco:**
    - dal jar resta solo il cookie remember, come dopo una sessione
      scaduta;
    - app, worker e scheduler si fermano, e l'ultimo backup si fa con il
      comando di `DEPLOY.md`;
    - `compose down -v` toglie i volumi: restano lo stesso `.env` e la
      cartella dei backup;
    - poi il ripristino di «On a new machine», riga per riga: database,
      file, `attachments:orphans` e `deploy.sh` con lo stesso sha.
  - **I controlli dopo il trasloco:**
    - il cookie remember apre `/me` (200);
    - l'allegato è tornato;
    - la notifica di prova, mandata dal worker, arriva al servizio push, che
      la accetta.
  - **Le controprove:**
    - con una `APP_KEY` nuova lo stesso cookie finisce al login (302);
    - con la vecchia chiave in `APP_PREVIOUS_KEYS` riapre la pagina;
    - con una coppia VAPID nuova il servizio push rifiuta la notifica.
- **`scripts/smoke/push-service.php`** fa le veci dei servizi push dei
  browser (FCM, APNs, Mozilla). Gira con `php -S` in un container sulla rete
  dello stack. Come quelli veri, accetta una push solo se la firma VAPID va
  con la chiave dell'iscrizione:
  - `k` è la chiave dell'iscrizione;
  - la firma ES256 del JWT si verifica con quella chiave;
  - `aud` è la sua origine;
  - `exp` non è passato.

  Risponde 201, oppure 401 o 403, e scrive una riga per push.
- **CI:** il passo «Move to a new server», dopo «Backup and restore».
- **`DEPLOY.md`:**
  - la sezione nuova;
  - «On a new machine» riscritta: `up -d --wait db`, file ripristinati con
    un container usa e getta prima dell'avvio, `attachments:orphans`, e
    `deploy.sh` al posto di `migrate` e `up -d`;
  - `--show` nel primo deploy;
  - un rimando dal self-hosting a casa.
- **Il resto:**
  - `.env.docker.example`: `APP_PREVIOUS_KEYS=` con il suo commento, e
    `--show`;
  - `CLAUDE.md`: `move.sh` tra gli smoke;
  - D38: lo stato e la procedura.

*Prima del cambio*
- Il comando del vecchio `DEPLOY.md`, `docker compose run --rm app php
  artisan webpush:vapid`, sull'immagine `:578b925…` fallisce con
  `file_get_contents(/app/.env): Failed to open stream`. Con `--show`
  stampa le due chiavi (verificato).
- `move.sh` è nuovo: non c'è un test da invertire.

*Verifiche (in locale)*
- **Docker in locale.** `service docker start` fallisce nella sandbox; il
  demone parte lanciando `dockerd` a mano. `docker build` invece fallisce:
  dentro la build Composer non verifica il TLS attraverso il proxy della
  sandbox, e la verifica non la spengo. Gli smoke girano quindi
  sull'immagine che la CI ha pubblicato per lo step 8,
  `ghcr.io/antoniomuzzolini/sagra:578b925…`. Il codice dell'app è lo
  stesso: l'8.1 cambia script e documenti.
- **Gli smoke:** tutti e cinque verdi. `boot.sh` 17 controlli,
  `storage-persistence.sh` 4, `backup-restore.sh` 22, `move.sh` 22,
  `deploy-rollback.sh` 38. Dopo ogni run non resta niente: né container
  (nemmeno quello del servizio push, avviato con `compose run`), né reti,
  né volumi, né immagini.
- **Un errore mio, al secondo giro.** Il servizio push confrontava `aud` con
  l'host e la porta. `web-push` invece la costruisce senza porta
  (`schema://host`): i servizi veri stanno sulla 443. Un fallimento,
  corretto. La firma si verificava già.
- **Il servizio push da solo:** sei casi, con le intestazioni fatte dalla
  libreria dell'app (`minishlink/web-push`). Risponde:
  - 201 con la chiave giusta;
  - 403 con un'altra coppia;
  - 403 con la chiave pubblica giusta e la privata di un'altra coppia
    (la firma);
  - 403 con un'altra audience, e con un JWT scaduto;
  - 401 senza intestazione.
- **Mutazioni: 7 su 7 uccise.**
  - Dello smoke, ciascuna con il suo controllo rosso:
    - i file non ripristinati: `attachments:orphans` e l'allegato;
    - una `APP_KEY` nuova sul nuovo server, come al primo deploy: il cookie
      remember;
    - una coppia VAPID nuova sul nuovo server: la push.
  - Del servizio push, sui sei casi: senza il confronto della chiave passa
    l'altra coppia; senza la verifica della firma passa la privata
    sbagliata; senza la scadenza passa il JWT scaduto. L'audience l'ha già
    provata il mio errore.
- **Le suite:** SQLite e PostgreSQL 1458 test, concorrenza 8, frontend 120.
  Pint, ESLint e Prettier puliti; `npm run build` passa; `shellcheck -x
  move.sh` pulito.
- **In CI**, sul commit `c3b0047` (annotato dal 4.1, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1458 test e gli 8 di
  concorrenza; `move.sh` è verde anche in CI, sull'immagine del commit;
  `:c3b0047…` è su GHCR.

*Completato quando*
- **Una sessione remember aperta prima del trasloco resta valida** e **una
  push raggiunge un'iscrizione esistente:** provati dallo smoke, in locale e
  in CI. Sul trasloco vero sono le verifiche del telefono, nella sezione di
  `DEPLOY.md`.
- **Da fare (maintainer):**
  - il trasloco, seguendo `DEPLOY.md`;
  - gli script di S.3 verdi sulla VPS, con l'immagine di produzione (il
    comando è nella sezione);
  - il tunnel domestico spento, e i dati del PC di casa cancellati dopo una
    settimana;
  - il fornitore del server nell'allegato B di `accordo-trattamento.md` e
    nel registro dei trattamenti. Se le associazioni hanno già accettato
    l'accordo, il preavviso di 30 giorni (§5 dell'accordo).

*Deviazioni dal piano*
1. **Uno smoke nuovo, `move.sh`.** Il piano chiedeva la sezione di
   `DEPLOY.md`. I criteri però si verificano solo sul trasloco vero, che si
   fa una volta: lo smoke li prova in CI a ogni commit, e la procedura non
   può rompersi in silenzio.
2. **«On a new machine» cambia ordine.** I file si ripristinano prima
   dell'avvio, con un container usa e getta, e si avvia con `deploy.sh`.
   Prima l'app partiva senza allegati, che arrivavano dopo; con il DNS già
   sulla VPS i volontari l'avrebbero vista così. `deploy.sh` in più chiede
   `deploy:allowed` e controlla `/up` e `/login`. E `up -d --wait db`
   aspetta il database, che `up -d db` non aspettava prima di `pg_restore`.
3. **`--show` nel primo deploy e in `.env.docker.example`.** Non era nel
   piano: l'errore è venuto fuori scrivendo la procedura.
4. **`APP_PREVIOUS_KEYS` in `.env.docker.example`**, vuota e commentata, per
   chi deve cambiare `APP_KEY`.
5. **«DNS only» e Cloudflare.** Il piano diceva «cambia solo il DNS». La
   sezione chiede il record non proxato: con il proxy Cloudflare
   decifrerebbe ogni richiesta, e sarebbe un sub-responsabile in più.
6. **Gli smoke locali girano sull'immagine pubblicata di `578b925`**, non su
   una costruita da questo commit (vedi sopra). In CI girano sull'immagine
   del commit.

**Il piano originale**

Serve solo se oggi la produzione gira sul PC di casa.

- *Cosa:*
  - stesso dominio: cambia solo il DNS;
  - si copiano `APP_KEY` e `VAPID_*` dal vecchio `.env`, **senza**
    rigenerarli come dice `DEPLOY.md`. Se `APP_KEY` va cambiata, la vecchia
    finisce in `APP_PREVIOUS_KEYS`;
  - `pg_dump` e restore, più copia del volume allegati, con gli script di
    S.3;
  - deploy fuori dalle fasi di servizio (`deploy:allowed`);
  - una sezione "Trasloco" in `DEPLOY.md`.
- *Completato quando:*
  - una sessione remember aperta prima del trasloco resta valida (i volontari
    non hanno password: perderla significa mandare un nuovo link a tutti);
  - una push raggiunge una iscrizione esistente;
  - gli script di S.3 sono verdi sulla VPS;
  - il tunnel domestico è spento.

---

## 8. Traccia B — inverno, solo se c'è tempo prima di T2

Ogni blocco si fa **tutto** entro il 15 aprile, oppure si rimanda a ottobre
2027. Mai a metà in stagione.

**Eccezione:** 9.1 non cambia comportamenti (la matrice resta identica) e può
andare in produzione da solo, come prerequisito di 10 e 11. Lo stesso vale per
9.2, purché le sue Policy mantengano il controllo del tenant finché non arriva
lo step 10. Il vincolo "tutto o niente" vale per 9.3 e 9.4.

### 9 — Access e Policy (ADR-005)

Decisione: D26, D27 · Stima complessiva: 5-6 giorni

**Prima del cambio:**
- i test P1 dell'audit: `ManagedAreasTest` e `DayOperationsTest`;
- i casi della matrice per "record di un evento non corrente", "dopo la
  mezzanotte dell'ultimo giorno più 30 giorni" e "due edizioni aperte
  insieme".

*(Scritti con il 9.1, prima del suo cambio: vedi il suo Esito.)*

**9.1 — Access per richiesta, senza cambi di comportamento ✔ fatto
(12/12/2026)** · Dipende da: 0.3, 0.6 · Stima: 1 giorno

**Esito.**
- **Ogni richiesta sa una volta sola chi chiede e cosa vede.** `Access`
  calcola l'evento corrente, le edizioni tra cui scegliere e le aree della
  persona alla prima domanda, e le tiene nella richiesta. Middleware
  (pagina Inertia, modulo, staff, responsabile) e controller chiedono a lui
  invece di rifare la domanda al database.
- **Le pagine leggono `events` una volta per il contesto**, più i loro dati.
  Prima ogni pagina rifaceva la stessa domanda da 3 a 6 volte. Un
  volontario senza selettore ora non la fa affatto.
- **Le pagine costano meno.** Le query, prima → dopo, sulla fixture della
  matrice:

  | Pagina | Organizzatrice | Responsabile |
  |---|---|---|
  | `/cassa` | 24 → 16 | 33 → 17 |
  | `/comande` | 17 → 9 | 25 → 9 |
  | `/forniture` | 21 → 13 | 29 → 13 |
  | `/manage/shifts` | 25 → 17 | 33 → 17 |
  | `/manage/overview` | 20 → 13 | 26 → 13 |
  | `/me` | 19 → 13 | 25 → 13 |
  | `/settings/profile` | 7 → 3 | 12 → 4 |

  `/cassa` come responsabile, sulla fixture del 4.3: 32 → 16 query, con 1 e
  con 10 casse.
- **Nessun comportamento cambia.** Le matrici (accessi, isolamento tra
  associazioni, rotte dei moduli) sono identiche. I test «prima del cambio»
  del blocco erano verdi sul codice di prima e lo restano.
- **Test.** 62 nuovi:
  - 28 scritti prima del cambio e verdi sul codice di prima: i 7 casi di
    `ManagedAreasTest` chiesti alla persona, 11 di `DayOperationsTest`, 10
    nella matrice;
  - 34 con il cambio, rossi sul codice di prima: gli stessi 7 casi chiesti
    ad `Access`, 20 di `AccessTest`, 4 sulle letture di `events`, 1 in
    `CassaReloadTest` e 2 architetturali.

  Le suite: SQLite e PostgreSQL 1630 test, concorrenza 13, frontend
  199.

*Codice*
- **`app/Support/Access.php`** (nuovo):
  - `Access::of($request)` lo calcola e lo tiene negli attributi della
    richiesta. Lo ricalcola se cambiano la persona (un login, un logout) o
    l'evento scelto in sessione;
  - `Access::forPerson()` serve fuori da una richiesta (Action, job, test);
  - il container lo risolve con `Access::of()` della richiesta, quindi i
    controller lo ricevono come parametro;
  - domande: `person()`, `isOrganizer()`, `isStaff()`, `managesAnyArea()`,
    `eventOptions()`, `currentEvent()`, `managedAreaIds()`,
    `managesArea()`, `currentAreaIds()`;
  - `scope($query, $colonna = 'area_id')` per gli elenchi: tutto per
    l'organizzatrice, le aree dell'evento corrente per gli altri. Il filtro
    sull'evento resta a chi chiama.
- **`CurrentEvent`** resta la regola (D15, D20). Ne escono `editions()`,
  che carica le edizioni senza query se non ce ne sono, e `pick()`, che
  sceglie tra edizioni già caricate. `options()` e `resolve()` le usano.
- **Chiamate sostituite:**
  - quattro middleware;
  - 21 controller: Cassa e riepilogo, comande, casse, prodotti,
    telemetria, Forniture e allegati, rendiconto, turni e giorni,
    iscrizioni, Prenotazione turni, Gestione turni, aree, pagine del
    responsabile, Panoramica, calendario, cambio evento, login;
  - `CancelShifts` chiede le aree una volta per tutti i turni del giorno,
    invece di una query per turno;
  - le query fatte a mano per «le aree dell'evento corrente» (Forniture,
    comande, Gestione turni, pagine del responsabile) ora sono
    `currentAreaIds()`;
  - tolto `ManagerScope::areaIds`, non usato.

*Prima del cambio* (i test P1 del blocco; tutti verdi sul codice di prima)
- **`tests/Feature/Authorization/ManagedAreasTest.php`** (7 casi, ciascuno
  chiesto alla persona e ad `Access`):
  - organizzatrice, responsabile, ruoli in due edizioni, volontario,
    organizzatore di un'altra associazione, area che non esiste;
  - `test_bug_adr005_past_role_still_runs_its_past_area`: il ruolo passato
    gestisce ancora la sua area. Lo inverte il 9.4.
- **`tests/Feature/Shifts/DayOperationsTest.php`** (11): copiare e
  cancellare un giorno di turni.
  - La copia porta orari, postazione, persone richieste e note, non le
    iscrizioni. Cancellare tocca solo quel giorno di quell'area.
  - Chi non gestisce l'area riceve 404 e non cambia niente; anche una data
    sbagliata dà 404; la copia sullo stesso giorno è rifiutata.
  - `test_bug_adr005_past_role_copies_a_day_of_its_past_edition` e
    `…_deletes_a_day_of_its_past_edition`: li inverte il 9.4.
- **In `AccessMatrixTest`**:
  - **mezzanotte più 30 giorni**: l'ex responsabile al giorno 30 alle
    23:59:59 e al giorno 31 alle 00:00, su Cassa, Panoramica e la
    creazione di un turno. Il target del giorno 31 è 403 per Cassa e per
    la creazione di un turno (9.4); la lettura resta;
  - `test_every_window_target_names_the_step_that_changes_it`;
  - **due edizioni aperte insieme**: è corrente quella che viene prima;
    un responsabile gestisce la sua e non l'altra; con ruoli in tutte e due
    le gestisce tutte e due, qualunque sia quella scelta. Il 9.4 non le
    cambia;
  - «record di un evento non corrente» c'è dallo 0.3 (deviazione 6 dello
    0.3).

*Test nuovi* (rossi sul codice di prima)
- **`tests/Feature/Authorization/AccessTest.php`** (20):
  - una richiesta calcola tutto una volta: due giri di tutte le domande
    leggono `person_roles`, `events`, `phases` e `areas` una volta ciascuna
    (l'organizzatrice `areas` due volte e `person_roles` mai);
  - un login, un logout o un altro evento scelto lo ricalcolano;
  - una richiesta a cavallo della mezzanotte dell'ultimo giorno tiene il
    suo evento; la richiesta dopo passa all'edizione successiva;
  - un ospite, anche senza sessione, non gestisce niente e non elenca
    niente;
  - per sei persone e cinque scelte in sessione (nessuna, passata,
    corrente, di un'altra associazione, l'id come stringa), evento corrente
    ed edizioni sono quelli di `CurrentEvent`;
  - `currentAreaIds()`: i ruoli in due edizioni si sommano in
    `managedAreaIds()`, ma le aree correnti sono quelle dell'edizione
    scelta; l'organizzatrice ha tutte quelle dell'evento;
  - `scope()` sulle casse: tutte per l'organizzatrice, anche quella senza
    area; quelle della propria area per il responsabile; nessuna di
    un'altra edizione; nessuna per il volontario. Anche con un'altra
    colonna;
  - un controller riceve l'`Access` della sua richiesta.
- **`tests/Feature/Authorization/EventsReadOncePerRequestTest.php`** (4
  attori, 17 pagine): ogni pagina legge `events` una volta per il contesto
  (nessuna per un volontario), più i suoi dati, elencati pagina per pagina
  con la loro origine. Una pagina rifiutata con 403 non legge `events`.
  Sul codice di prima: 5 letture al posto di 2.
- **In `CassaReloadTest`**,
  `test_the_page_reads_the_events_once_and_stays_within_26_queries`: con 1
  e con 10 casse, al massimo 26 query e una sola lettura di `events`. Sul
  codice di prima: 32.
- **`tests/Feature/Architecture/HttpAsksAccessTest.php`** (2): in
  `app/Http` nessuna chiamata a `CurrentEvent::`, e `managesArea()` e
  `managedAreaIds()` solo su `$access` o su `Access::of(...)`. Legge i
  token, quindi commenti e stringhe non contano. Un secondo test prova che
  la scansione trova ogni forma.

Verificato.

*Verifiche (in locale)*
- **Mutazioni:** 51, su SQLite con la suite intera; 49 uccise al primo
  giro:
  - in `Access` (22): la richiesta che non tiene il risultato, il login e
    il cambio di evento ignorati, la sessione data per scontata; ogni
    domanda sbagliata o calcolata di nuovo; `scope()` che restringe
    l'organizzatrice, non restringe nessuno o ignora la colonna; i ruoli di
    chiunque;
  - in `CurrentEvent` (2): le edizioni del ruolo ignorate, la query per
    nessuna edizione;
  - nel container (1): un `Access` nuovo per ogni controller;
  - nelle chiamate (26): middleware, controller e `CancelShifts`, ognuno
    con il controllo tolto, allargato a tutte le edizioni o a tutte le
    aree.
- **Le due sopravvissute:**
  - **l'evento corrente calcolato di nuovo a ogni domanda.** Nessun test
    lo vedeva, ma l'evento dipende da oggi: una richiesta a cavallo della
    mezzanotte dell'ultimo giorno cambierebbe evento a metà. Ho aggiunto
    `test_a_request_across_midnight_keeps_its_event`, che la uccide;
  - **le pagine del responsabile senza evento corrente**, equivalente. Il
    ramo che ripiegava su tutte le aree non si raggiunge: senza edizioni
    tra cui scegliere non ci sono nemmeno aree, perché le aree stanno negli
    eventi e i ruoli nelle aree. L'ho tolto: ora è `currentAreaIds()`, come
    nelle altre pagine.
- **Nel browser** (Chromium a 390 px, su un database di prova PostgreSQL
  con due edizioni):
  - organizzatrice e responsabile, con ruoli in tutte e due, aprono 14 e 9
    pagine sull'edizione corrente, poi le stesse dopo aver scelto la
    passata dal selettore;
  - lo stesso giro sul codice di prima, sullo stesso database: le 50
    letture sono identiche. Cambiano solo l'ora di aggiornamento delle
    comande, i minuti di attesa di una comanda e il token del link
    d'invito, generato alla prima visita;
  - il login porta l'organizzatrice alla Panoramica e il responsabile alla
    sua; tutte le pagine rispondono 200 con l'edizione scelta nel
    selettore. Nessun errore nella pagina, nessuno scorrimento
    orizzontale.
- **Le suite:** SQLite e PostgreSQL 1630 test, concorrenza 13, frontend
  199. Pint pulito; il frontend non cambia.
- **In CI**, sul commit `6b05e7c` (annotato dal 9.2, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1630 test e i 13 di
  concorrenza; `:6b05e7c…` è su GHCR.

*Completato quando*
- **Una sola query su `events` per richiesta:**
  `EventsReadOncePerRequestTest`, con le letture dei dati di ogni pagina
  elencate (deviazione 3).
- **`GET /cassa` come responsabile, con 1 e con 10 casse, al massimo N
  query:** N = 30 − 4 = 26. 30 è la misura dopo il 4.3 (vedi il suo
  Esito); 4 sono le letture di `events` ridondanti, 5 meno quella che
  resta. Oggi la pagina ne fa 16; prima del cambio 32, due in più degli
  step dopo il 4.3. Il test conta con il log delle query, come gli altri
  test di costo del 4.3 (deviazione 4).
- **La matrice resta identica:** `AccessMatrixTest`,
  `ModuleAccessMatrixTest`, `CrossTenantMatrixTest`, `ModuleRoutesTest` e
  `ListingIsolationTest` passano senza modifiche alle celle.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** niente di particolare. Non ci sono migrazioni,
  e il comportamento non cambia: può andare in produzione da solo (§8).

*Deviazioni dal piano*
1. **L'attore è una persona o nessuno.** Il piano voleva un attore
   generico (persona, dispositivo, sistema). Oggi esistono solo persone:
   il dispositivo arriva con il blocco 11, e il «sistema» non ha chi lo
   usi, perché le Action fuori da una richiesta usano
   `Access::forPerson()`. La classe non espone la persona oltre
   `person()`, quindi il dispositivo si aggiunge senza toccare chi la
   usa. Per lo stesso motivo non ci sono `canSell` e `canPrepare`
   (ADR-008): sono domande del dispositivo.
2. **`managedAreaIds()` resta su tutte le edizioni.** ADR-005 lo vuole
   dell'evento corrente, ma sarebbe un cambio di comportamento: è il 9.4
   (D27). Le aree dell'evento corrente sono `currentAreaIds()`, che prende
   il posto delle query scritte a mano in quattro controller.
3. **«Una sola query su `events`» vale per il contesto.** Alcune pagine
   leggono `events` come dati: l'elenco delle edizioni, l'evento delle aree
   caricato con le fasi, le edizioni dei veterani. Il test elenca queste
   letture pagina per pagina, con la loro origine. Una lettura di contesto
   in più fa fallire il test.
4. **Il conteggio usa il log delle query, non `DB::listen`.** È lo stesso
   meccanismo, ed è quello dei test di costo del 4.3 nello stesso file.
5. **Le Action restano sulla persona.** `ChangeOrderPayment::allows` chiama
   ancora `Person::managesArea`: una query per cassa elencata, già tenuta
   per cassa nella pagina. La sua Policy è del 9.2. `CancelShifts` invece
   usa `Access::forPerson()`: una query per giorno invece di una per turno.
   Il test architetturale guarda solo `app/Http`.
6. **`CurrentEvent::resolve()` e `options()` restano**, anche se `app/` non
   le usa più: `CurrentEventResolutionTest` prova la regola attraverso di
   loro, e `AccessTest` controlla che `Access` dia la stessa risposta. Si
   possono togliere quando quel test chiederà ad `Access`.

**Il piano originale**

- *Cosa:*
  - `Access` come attore generico (persona, dispositivo, sistema), calcolato
    una volta per richiesta;
  - sostituisce le chiamate ripetute di `CurrentEvent::resolve` e
    `managedAreaIds`;
  - `scope()` per gli elenchi.
- *Test:*
  - una sola query su `events` per richiesta;
  - `GET /cassa` come responsabile, con 1 e con 10 casse: al massimo N query,
    dove N è il valore misurato dopo il 4.3 meno le query ridondanti su
    `events`. Si asserisce con `DB::listen`;
  - la matrice resta identica.

**9.2 — Policy dei moduli ✔ fatto (13/12/2026)** · Dipende da: 9.1, 1.1,
0.2 · Stima: 1,5 giorni

**Esito.**
- **Chi può agire su un record di Forniture, Cassa e Comande lo decide la
  sua Policy.** Ci sono sette Policy, una per modello: Order, OrderItem,
  Till, Product, Supply, Supplier e SupplyAttachment. Ciascuna è
  registrata dal service provider del suo modulo. Controller e Action
  chiedono al Gate. Gli helper `authorize*` copiati e i controlli scritti
  a mano sono tolti.
- **Le risposte non cambiano.** Le matrici dei moduli e cross-tenant
  passano senza modifiche alle celle, sia sul codice di prima sia su
  quello nuovo. Un giro nel browser sullo stesso database dà gli stessi 38
  risultati.
- **Le Policy non rileggono niente.** Quando l'attore è chi fa la
  richiesta, usano il suo `Access` (`Access::forActor()`). Quindi i
  permessi delle righe della Cassa non interrogano più il database. Sulla
  fixture del 4.3, `/cassa` come responsabile passa da 16 a 15 query, con
  1 e con 10 casse.
- **Il controllo dell'associazione resta in ogni Policy fino al 10.2.**
  Risponde 404 anche per i record senza area (§8) e sta in un punto solo,
  `Policy::ofAnotherAssociation()`.
- **Corretto un ordine instabile delle edizioni.** L'ha trovato la suite
  su PostgreSQL. `CurrentEvent::editions()` ordinava per data d'inizio e
  lasciava al database l'ordine delle edizioni a pari merito, per esempio
  due bozze senza fasi. Su PostgreSQL una riga aggiornata torna dopo le
  altre, quindi l'evento corrente poteva cambiare: `StatementTest` è
  fallito una volta per questo. Ora a pari merito viene prima l'edizione
  creata prima (deviazione 6).
- **Test.** 65 nuovi, di cui 48 rossi sul codice di prima. I 17 verdi
  sono:
  - 11 decisioni in cui la risposta di prima era già 403;
  - i due spostamenti chiesti dalle mutazioni;
  - la prova della scansione;
  - tre test che sul codice di prima passano a vuoto: non c'è nessuna
    Policy da registrare o da interrogare, e su SQLite l'ordine delle
    edizioni è già quello di creazione.

  Le suite: SQLite e PostgreSQL 1695, concorrenza 13, frontend 199.

*Codice*
- **`app/Policies/Policy.php`** (base, nel core) contiene le regole che
  tutte le Policy applicano allo stesso modo:
  - `ofAnotherAssociation()`: il record di un'altra associazione non si
    trova (404). Si toglie nel 10.2;
  - `runsArea()`: un record di un'area è del suo responsabile e
    dell'organizzatrice. Un record senza area è di tutto l'evento, quindi
    dell'organizzatrice;
  - `areaRecord()`: chi non gestisce l'area non trova il record (404);
  - `organizerRecord()`: un record che cambia solo l'organizzatrice è
    vietato agli altri (403).
- **Le Policy dei moduli** (`app/Policies`; il modulo di ciascuna è in
  `Modules.php`):
  - `SupplyPolicy`: della sua area;
  - `SupplyAttachmentPolicy`: l'allegato segue la sua fornitura, per
    aggiunta, download ed eliminazione;
  - `SupplierPolicy`, `ProductPolicy`: dell'organizzatrice, 403 agli altri;
  - `TillPolicy`: della sua area. Nome, area e menù sono `update`;
  - `OrderItemPolicy`: la riga avanza per chi gestisce la sua area. Una
    riga senza area non arriva in cucina e nessuno la avanza (404 anche
    per l'organizzatrice, come prima);
  - `OrderPolicy::create`: vendere a un evento spetta all'organizzatrice o
    a chi ha un ruolo nell'evento (altrimenti 403);
  - `OrderPolicy::changePayment`: vale la regola della cassa; per un
    ordine senza cassa, quella dell'evento (altrimenti 403);
  - `create` di forniture e casse riceve l'area. Spostare un record in
    un'altra area chiede anche `create` sulla nuova.
- **Controller e Action:**
  - `SupplyController`, `SupplyAttachmentController`,
    `SupplierController`, `TillController`, `ProductController` e
    `KitchenController` usano `Gate::authorize()`. Sostituisce
    `authorizeArea`, `authorizeTill`, `authorizeSupply`, `authorizeTenant`
    e i controlli in riga;
  - `RegisterOrder` e `ChangeOrderPayment` verificano l'ingresso con
    `Gate::forUser($actor)` (D23). `ChangeOrderPayment::allows()` è tolto:
    la regola ora sta nella Policy;
  - in `OrderController` i permessi delle righe chiedono alla Policy:
    `canManage` per le casse, `canChangePayment` per gli ordini. `update`
    non ripete più il controllo dell'associazione, perché lo fa l'Action.
- **`Access`** guadagna due metodi:
  - `forActor($persona)` restituisce l'`Access` della richiesta se la
    persona è chi chiede, altrimenti lo calcola (un job,
    `Gate::forUser()`);
  - `hasRoleIn($evento)` serve alla vendita e agli ordini senza cassa.
    Legge gli stessi ruoli di prima: l'unico ruolo che esiste è quello
    di responsabile.
- **`CurrentEvent::editions()`** ordina per `id` prima di ordinare per
  data.

*Test nuovi* (rossi sul codice di prima, salvo dove detto)
- **`tests/Feature/Authorization/ModulePoliciesTest.php`** (56):
  - 54 decisioni attore × azione × record, chieste al Gate dentro la
    richiesta dell'organizzatrice. Tra queste ci sono le risposte che una
    rotta non mostra, come il prodotto (dietro `organizer`) vietato al
    responsabile, e il ruolo passato che vale ancora fino al 9.4. Per
    l'organizzatore di un'altra associazione ci sono anche la cassa senza
    area e l'ordine senza cassa (404), e la creazione, che avviene nel suo
    evento. 11 sono verdi anche prima: un Gate senza Policy risponde 403,
    e in quei casi l'attesa è 403;
  - una riga senza area non è di nessuno, nemmeno dell'organizzatrice;
  - dentro la richiesta, chiedere di nuovo alle Policy non legge il
    database. È verde anche prima, perché senza Policy il Gate non legge
    niente; il test è rosso se `forActor()` ricalcola.
- **`tests/Feature/Architecture/ModulesAskTheirPoliciesTest.php`** (4):
  - ogni record dei moduli ha la sua Policy registrata, e ogni Policy sta
    nel modulo del suo record;
  - controller e Action dei moduli non dichiarano helper `authorize*` e
    non chiamano `authorizeTenant`, `managesArea`, `managedAreaIds`,
    `hasRoleIn` né `roles()`. La scansione legge i token;
  - un altro test prova che la scansione trova ogni forma (verde anche
    prima).
- **In `AccessTest`** (2):
  - `forActor()` restituisce l'`Access` della richiesta a chi chiede e
    uno proprio a un altro;
  - `hasRoleIn()` per i cinque attori e le due edizioni.
- **In `FornitureTest` e `TillTest`** (1 ciascuno): spostare una
  fornitura o una cassa in un'area che non si gestisce, o a tutto
  l'evento, dà 404 e non cambia niente; chi gestisce anche la
  destinazione la sposta. Sono verdi anche prima: il controllo c'era, ma
  nessun test lo provava (li hanno chiesti le mutazioni).
- **In `CurrentEventResolutionTest`** (1): le edizioni a pari merito
  restano nell'ordine di creazione anche dopo un aggiornamento della
  prima. Senza la correzione il test è rosso su PostgreSQL; su SQLite è
  verde in tutti e due i casi.

*Test cambiati*
- **`OrderPaymentTest`**: i due test che chiedevano a
  `ChangeOrderPayment::allows()` ora chiedono al Gate, con le stesse
  attese.
- **`AccessTest::test_a_controller_gets_the_access_of_its_request`** ora
  controlla anche la persona.
  - Registrare la richiesta nel container le assegna l'utente della
    guardia (`AuthServiceProvider`).
  - Per questo il test del 9.1 confrontava due `Access` senza persona, e
    passava lo stesso.
  - Un helper ora le restituisce la persona giusta.

Verificato.

*Verifiche (in locale)*
- **Mutazioni:** 63, su SQLite con la suite intera; 60 uccise al primo
  giro:
  - in `Access` (3): `forActor()` che restituisce sempre l'`Access` della
    richiesta, o lo ricalcola sempre; `hasRoleIn()` su qualunque evento;
  - nella base `Policy` (8): il controllo dell'associazione tolto, il
    record senza area di chiunque, l'area solo dell'organizzatrice, 403 al
    posto di 404 e viceversa, il record dell'organizzatrice di chiunque;
  - nelle Policy dei moduli (24):
    - ogni metodo aperto a tutti;
    - 403 al posto di 404 nella creazione;
    - la riga senza area permessa;
    - la vendita a qualunque associazione, a qualunque ruolo o alla sola
      organizzatrice;
    - il pagamento con la regola della cassa ignorata, quella dell'evento
      ristretta o allargata, 404 al posto di 403;
  - nelle registrazioni (7): ogni `Gate::policy` tolto;
  - nelle chiamate (21): ogni `Gate::authorize` tolto, i permessi delle
    righe della Cassa sempre veri, le Action senza controllo d'ingresso.
- **Le tre sopravvissute** erano tutte buchi nei test:
  - **il controllo dell'associazione tolto da `areaRecord()`.**
    L'organizzatore di un'altra associazione passava sui record senza
    area, proprio quelli che il §8 chiede di coprire. Nessun test lo
    chiedeva: le matrici provano casse e forniture di un'area. Le righe
    aggiunte a `ModulePoliciesTest` (la cassa senza area, l'ordine senza
    cassa, la creazione) la uccidono;
  - **lo spostamento di una fornitura e di una cassa senza il controllo
    sulla nuova area.** Nessun test spostava un record in un'area altrui,
    né prima né dopo il 9.2. Le uccidono
    `test_a_manager_moves_a_supply_only_to_an_area_they_run` e
    `test_a_responsabile_moves_their_till_only_to_an_area_they_run`.
- **`CurrentEvent::editions()` senza `orderBy('id')`:** su SQLite non si
  vede; su PostgreSQL il test nuovo è rosso.
- **Sul codice di prima** (ripristinato solo `app/`):
  - 48 dei 65 test nuovi falliscono;
  - `ModuleAccessMatrixTest`, `AccessMatrixTest` e i test di tenancy
    passano senza modifiche;
  - `OrderPaymentTest` fallisce solo nel test che ora chiede al Gate.
- **Nel browser** (Chromium a 390 px, su un database di prova PostgreSQL):
  - per il responsabile della Cucina, la Cassa offre la gestione solo
    della sua cassa e il cambio di pagamento solo sui suoi ordini;
  - dall'interfaccia ha segnato non pagato un ordine della Cucina, con la
    traccia, e ha portato a «Pronto» la sua riga in Comande;
  - con la sessione del browser, 17 scritture del responsabile e 5
    dell'organizzatrice: modifica e spostamento di forniture e casse,
    fornitore, prodotto, riga di un'altra area, pagamento alla cassa del
    Bar, fornitura di un'edizione passata;
  - lo stesso giro sul codice di prima, sullo stesso database, dà gli
    stessi 38 risultati: permessi in pagina, esiti e stato finale dei
    record. Nessun errore nella pagina, nessuno scorrimento orizzontale.
- **Le suite:** SQLite e PostgreSQL 1695 test, concorrenza 13, frontend
  199. Pint pulito; il frontend non cambia.
- **In CI**, sul commit `144f0ff` (annotato dal 9.3, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1695 test e i 13 di
  concorrenza; `:144f0ff…` è su GHCR.

*Completato quando*
- **Le matrici dei moduli e cross-tenant dello 0.2 restano invariate.**
  `ModuleAccessMatrixTest` e `CrossTenantMatrixTest` passano senza
  modifiche alle celle, prima e dopo il cambio. Lo stesso vale per
  `AccessMatrixTest`, `ModuleRoutesTest` e `ListingIsolationTest`.
- **Ogni Policy verifica il `tenant_id` e risponde 404**, anche per i
  record senza area. Lo fa `Policy::ofAnotherAssociation()`. Lo provano
  le righe `stranger` di `ModulePoliciesTest`, compresi la cassa senza
  area e l'ordine senza cassa.
- **Gli helper `authorize*` copiati sono tolti.** Lo controlla
  `ModulesAskTheirPoliciesTest`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):** niente di particolare. Non ci sono migrazioni
  e il comportamento non cambia, quindi può andare in produzione da solo
  (§8). Unica differenza: l'ordine delle edizioni a pari merito ora è
  stabile.

*Deviazioni dal piano*
1. **Niente `Gate::before` per l'organizzatrice.** ADR-005 lo propone per
   l'organizzatore dell'associazione giusta, ma la risposta per lei c'è
   già: viene da `Access` (`runsArea()`). Un `Gate::before` cambierebbe
   due risposte:
   - salterebbe il controllo dell'associazione nelle azioni senza record,
     cioè vendere e creare;
   - le farebbe avanzare le righe senza area, che oggi danno 404.

   Le Policy decidono anche per lei.
2. **«L'evento e l'area del record» è l'area del record.** Un'area sta in
   un solo evento, quindi l'evento viene con lei:
   - i record senza area sono dell'organizzatrice;
   - gli ordini senza cassa sono dell'evento dell'ordine (vale un ruolo in
     quell'evento).

   Le Policy non restringono all'evento corrente: sarebbe un cambio di
   comportamento, che spetta al 9.4 (D27).
3. **Le Policy si registrano nel service provider del modulo** (ADR-006),
   non con la scoperta automatica di Laravel. Così è il modulo a dire cosa
   porta, e `ModulesAskTheirPoliciesTest` controlla che ogni Policy sia del
   modulo del suo record.
4. **`OrderPolicy::create` riceve l'evento.** Quando si vende non c'è
   ancora un record: l'evento è il contesto. Il rifiuto resta 403.
5. **Le Action chiedono al Gate per l'attore.** `RegisterOrder` e
   `ChangeOrderPayment` verificano l'ingresso (D23) con
   `Gate::forUser($actor)`, così la regola sta nella Policy anche quando
   l'Action non parte da una richiesta. ADR-002 vuole l'autorizzazione nel
   controller, D23 nell'Action: la Policy tiene la regola e l'Action la
   chiede.
6. **Cambia anche `CurrentEvent::editions()`**, fuori dal piano. La suite
   su PostgreSQL ha trovato un ordine non garantito tra edizioni a pari
   merito. La correzione è un `orderBy('id')`, con un test che riproduce
   il caso. Il difetto c'era già prima del 9.1.
7. **I permessi di pagina restano su `Access`.** `canManageSuppliers`
   (Forniture) e `canManageListino` (Cassa) non riguardano un record,
   quindi restano `isOrganizer()`. I permessi delle righe chiedono alla
   Policy.
8. **`authorizeTenant` resta nei controller del core**, perché le loro
   Policy sono del 9.3.

**Il piano originale**

- *Cosa:*
  - Policy per Order, OrderItem, Till, Product, Supply, Supplier e
    SupplyAttachment. Controllano l'evento e l'area **del record**;
  - finché lo step 10 non è in produzione, ogni Policy verifica il
    `tenant_id` del record e risponde 404, anche nel ramo dei record senza
    area. Il controllo si toglie in 10.2;
  - gli helper `authorize*` copiati vengono tolti.
- *Test:* la matrice dei moduli e la matrice cross-tenant di 0.2 restano
  invariate.

**9.3 — Policy del core e fine del doppio percorso ✔ fatto (13/12/2026)** ·
Dipende da: 9.1, 0.5, 0.2, 1.2, 1.7 · Stima: 1,5 giorni

**Esito.**
- **Chi può agire su aree, turni e iscrizioni lo decide la loro Policy.**
  Le Policy del core sono tre: `AreaPolicy`, `ShiftPolicy` e
  `ShiftSignupPolicy`, registrate in `AppServiceProvider`. Chiedono al Gate:
  - Gestione turni;
  - le iscrizioni su `/me`;
  - l'impostazione delle aree (nome, sotto-reparti, responsabili);
  - `CancelShifts`.

  Gli helper `authorizeAreaManager` e `authorizeManager` e i controlli in
  riga sono tolti.
- **Un solo percorso.** Un commit di pura sottrazione toglie le rotte
  organizzatore `shifts.store`, `shifts.update`, `shifts.destroy`,
  `signups.update` e `signups.destroy`, con `ShiftController` e il
  `SignupController` dell'organizzatrice.
  - Organizzatrice e responsabili usano Gestione turni su `/me`. Era già
    l'unica strada dell'interfaccia.
  - La replica e la cancellazione della giornata passano a
    `ManagerShiftController`, con gli stessi URL e nomi.
- **Le risposte non cambiano, salvo le rotte tolte.**
  - `AccessMatrixTest` passa senza modifiche.
  - `CrossTenantMatrixTest` perde solo le 6 righe delle rotte tolte; il
    conteggio delle rotte passa da 49 a 44.
  - Nel browser, sullo stesso database, 34 risultati su 44 sono identici
    al codice di prima. I 10 diversi sono le 8 scritture sulle rotte tolte
    e i due riepiloghi dei record che ne derivano.
- **Il test architetturale vale per tutto il codice.**
  `AccessIsDecidedByPoliciesTest`, che prende il posto di
  `ModulesAskTheirPoliciesTest`, legge ogni controller e Action. I
  controlli rimasti fuori da una Policy sono elencati per file, e la lista
  può solo accorciarsi:
  - `authorizeTenant` nei controller di eventi e persone e in
    `AreaController::store`;
  - `managedAreaIds()` nella pagina `/me`, che elenca le aree senza
    decidere niente.
- **Test.** 47 nuovi: 43 delle Policy e 4 chiesti dalle mutazioni. Il
  test architetturale è riscritto (4 test). 44 sono tolti con le rotte,
  ciascuno con un gemello `/me` verde: gli originali della checklist dello
  0.5, un test di `ShiftDeletionTest` e le righe della matrice. Le suite:
  SQLite e PostgreSQL 1698, concorrenza 13, frontend 199.

*Codice*
- **Le Policy del core** (`app/Policies`) usano la base `Policy` del 9.2:
  - `AreaPolicy::manageShifts`: creare turni, replicare e cancellare una
    giornata spetta a chi gestisce l'area (404 agli altri);
  - `AreaPolicy::update` e `delete`: nome, famiglia, sotto-reparti e
    responsabili sono dell'organizzatrice. Gli altri della stessa
    associazione ricevono 403, quelli di un'altra 404;
  - `ShiftPolicy::update`, `delete` e `assign`: spettano a chi gestisce
    l'area del turno;
  - `ShiftPolicy::signUp`: offrirsi, ritirarsi, chiedere e annullare una
    sostituzione è di chiunque dell'associazione (D18);
  - `ShiftSignupPolicy::update` e `delete`: moderare e togliere
    un'iscrizione spetta a chi gestisce l'area del turno.
- **Controller e Action:**
  - `ManagerShiftController` e il `SignupController` dei volontari usano
    `Gate::authorize()`. `ManagerShiftController` crea, modifica e
    cancella i turni, e ora replica e cancella anche la giornata;
  - l'auto-conferma di chi si offre su un turno della propria area chiede
    `can('assign', $turno)`, la stessa regola del «ti metto io»;
  - `AreaController` (modifica e cancellazione), `SubAreaController` e
    `AreaManagerController` chiedono `update` o `delete` sull'area. Il
    sotto-reparto e il ruolo seguono la loro area;
  - `CancelShifts` verifica l'ingresso (D23) con
    `Gate::forUser($attore)`. Ora il rifiuto è 404, come nella Policy.
    Prima era un 403, che però nessuna rotta raggiungeva.
- **Tolti:** `ShiftController`, `App\Http\Controllers\SignupController` e
  le cinque rotte in `routes/manage.php`.

*Test nuovi* (rossi sul codice di prima, salvo dove detto)
- **`tests/Feature/Authorization/ShiftPoliciesTest.php`** (43):
  - 42 decisioni attore × azione × record, chieste al Gate dentro la
    richiesta dell'organizzatrice. Coprono gestione dei turni,
    impostazione dell'area, turno, iscrizione e moderazione.
    - Ci sono anche il ruolo passato, che vale ancora fino al 9.4, e
      l'organizzatore di un'altra associazione (404).
    - 3 decisioni sono verdi anche prima: un Gate senza Policy risponde
      403, e in quei casi l'attesa è 403;
  - dentro la richiesta, chiedere di nuovo alle Policy non legge il
    database. È verde anche prima, perché senza Policy il Gate non legge
    niente.
- **I test chiesti dalle mutazioni** sono verdi anche prima: il controllo
  c'era, ma nessun test lo provava.
  - `DayOperationsTest::test_an_empty_day_of_an_area_you_dont_run_is_not_found_either`
    (3 casi): una giornata senza turni di un'area che non si gestisce dà
    404 e non una redirect. `CancelShifts` controlla ogni turno, e una
    giornata vuota non ne ha.
  - `ManageAreaManagersTest::test_an_area_of_another_tenant_takes_no_manager`:
    un organizzatore non può nominare una sua persona responsabile di
    un'area di un'altra associazione. La matrice manda la persona
    dell'altra associazione, che non si trova comunque.

*Test cambiati*
- **`tests/Feature/Architecture/AccessIsDecidedByPoliciesTest.php`** (4)
  prende il posto di `ModulesAskTheirPoliciesTest` del 9.2:
  - ogni record ha la sua Policy: le 7 dei moduli e le 3 del core;
  - ogni Policy sta nel modulo del suo record, o con lui nel core, ed è
    registrata. Sul codice di prima è verde: lì il core non ha Policy;
  - tutti i controller e le Action lasciano i controlli alle Policy, non
    più solo quelli dei moduli. Le eccezioni sono nella lista `KNOWN`;
  - la scansione trova ogni forma di controllo (verde anche prima).

*Test tolti con le rotte* (44)
- **Gli originali della checklist dello 0.5**, ciascuno con il suo gemello
  `/me` verde:
  - tolti interi: `ManageSignupsTest` (5), `OrganizationSettingsTest` (2),
    `SubAreaTest` (2) e `ManageEventsTest` (2);
  - `ManageEventsTest::test_an_organizer_can_add_areas_and_shifts` e
    `test_cross_tenant_event_access_is_a_404` perdono solo la parte dei
    turni. Il primo ora si chiama `test_an_organizer_can_add_areas`;
  - in `NewShiftsNotificationTest` va la riga `organizer route` del
    provider (8 casi).
- **`ShiftDeletionTest::test_the_organizers_route_tells_who_was_assigned_too`.**
  Il suo gemello è `test_deleting_a_shift_tells_who_was_assigned`.
- **Le 6 righe di `CrossTenantMatrixTest` sulle rotte tolte:** 24 casi.
  Ogni riga della matrice vale 4 test, ogni riga dei riferimenti nel corpo
  2. Il conteggio delle rotte passa da 49 a 44.
- Nei gemelli `/me`, il `@see` all'originale tolto diventa «Formerly
  also …».

*Verifiche (in locale)*
- **Mutazioni:** 39, su SQLite con la suite intera; 36 uccise al primo
  giro:
  - nelle Policy (13): ogni metodo aperto a tutti, la gestione dei turni
    solo all'organizzatrice, l'area ai responsabili, l'iscrizione aperta a
    ogni associazione o ai soli responsabili, 403 al posto di 404;
  - nelle registrazioni (3): ogni `Gate::policy` tolto;
  - nelle chiamate (23): ogni `Gate::authorize` tolto, l'auto-conferma
    sempre o mai, `CancelShifts` senza controllo d'ingresso, la data della
    giornata non controllata.
- **Le tre sopravvissute:**
  - **`destroyDay` e `AreaManagerController::store` senza controllo:**
    erano buchi nei test. Li chiudono i due test chiesti dalle mutazioni,
    e al secondo giro le due mutazioni sono uccise;
  - **`ManagerShiftController::destroy` senza controllo:** è una mutazione
    equivalente. `destroy` non fa niente prima di `CancelShifts`, che
    chiede la stessa Policy con lo stesso 404. Il controllo resta nel
    controller (ADR-002) e l'Action lo ripete (D23).
- **Sul codice di prima** (ripristinati `app/` e `routes/` del 9.2):
  - falliscono 41 dei 47 test di `ShiftPoliciesTest` e del test
    architetturale; i 4 chiesti dalle mutazioni passano, perché il
    controllo c'era;
  - `AccessMatrixTest`, `DayOperationsTest` e `ShiftDeletionTest` passano
    senza modifiche, prima e dopo lo spostamento. Lo stesso vale per i
    test della replica sull'ora legale (`DomainErrorsTest`).
- **Nel browser** (Chromium a 390 px, sul database di prova PostgreSQL del
  9.2):
  - il responsabile della Cucina vede solo la sua area. Dall'interfaccia
    crea un turno, lo modifica, replica la giornata, cancella la copia e
    poi il turno;
  - l'organizzatrice fa lo stesso sul Bar. Poi conferma la disponibilità
    del responsabile e toglie una volontaria;
  - con la sessione del browser, 16 scritture del responsabile e 8
    dell'organizzatrice:
    - l'iscrizione, confermata subito nella propria area e in attesa in
      un'altra;
    - la sostituzione e il «ti metto io»;
    - turni e iscrizioni di un'area altrui (404);
    - le rotte tolte;
  - lo stesso giro sul codice di prima dà 34 risultati identici su 44. I
    10 diversi:
    - le 8 scritture sulle rotte tolte. Prima davano 403 al responsabile,
      che non è organizzatore, e 302 all'organizzatrice; ora danno 404;
    - i due riepiloghi dei record: prima quelle scritture creavano,
      modificavano e cancellavano turni e iscrizioni del Bar.

    Nessun errore nella pagina, nessuno scorrimento orizzontale.
- **Le suite:** SQLite e PostgreSQL 1698 test, concorrenza 13, frontend
  199. Pint, ESLint e Prettier puliti; il frontend non cambia.
- **In CI**, sul commit `22e5014` (annotato dal 9.4, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1698 test e i 13 di
  concorrenza; `:22e5014…` è su GHCR.

*Completato quando*
- **Nessun riferimento alle rotte tolte resta** in `app/`, `resources/js/`
  e `tests/`:
  - né i nomi (`shifts.store`, `shifts.update`, `shifts.destroy`,
    `signups.update`, `signups.destroy`);
  - né gli URL (`/shifts/{…}`, `/signups/{…}`, `areas/{…}/shifts` senza
    `/me`).

  `route:list` non le mostra più. Il frontend usava già solo le rotte
  `/me` e quelle della giornata.
- **Ogni metodo tolto ha un gemello verde nella checklist dello 0.5:**
  - i 20 originali, di cui due tolti solo in parte e sette che erano casi
    del provider;
  - il test di `ShiftDeletionTest`;
  - le 6 righe della matrice, che hanno la riga `/me` nella stessa
    matrice.
- **Replica e cancellazione della giornata funzionano per organizzatrice
  e responsabile.** Lo provano `DayOperationsTest`, con i due attori, e il
  giro nel browser, con tutti e due.
- **La matrice cross-tenant resta invariata**, tranne le 6 righe delle
  rotte tolte. `AccessMatrixTest` non cambia.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - **Il 9.3 va in produzione solo insieme al 9.4** (§8, «tutto o
    niente»): entro il 15 aprile, oppure da ottobre 2027. Non ci sono
    migrazioni.
  - Chi avesse un segnalibro o uno script sulle vecchie rotte
    organizzatore (`/shifts/{id}`, `/signups/{id}`,
    `POST /areas/{id}/shifts`) ora riceve 404. L'interfaccia non le
    usava.

*Deviazioni dal piano*
1. **Quattro commit:**
   - le Policy e lo spostamento;
   - la pura sottrazione;
   - i due test chiesti dalle mutazioni;
   - la roadmap.
2. **Le Policy del core si registrano in `AppServiceProvider`.** Quelle dei
   moduli stanno nel provider di ciascun modulo (9.2); il core non ha un
   provider proprio.
3. **`AreaPolicy` copre anche l'impostazione dell'area** (nome,
   sotto-reparti, responsabili), oltre a Gestione turni (`manageShifts`).
   - Il piano nominava Area, Shift e ShiftSignup senza dire le azioni.
     Nei controller dell'area c'era `authorizeTenant`, che è un controllo
     da Policy.
   - Sotto-reparto e ruolo seguono la loro area e non hanno Policy
     proprie.
   - `AreaController::store` riceve l'evento, la cui Policy non è nel
     piano: lì `authorizeTenant` resta.
4. **`ShiftPolicy::signUp` copre i passi del volontario** (offrirsi,
   ritirarsi, sostituzione). Il piano non lo nominava, ma il controllo
   dell'associazione c'era già, scritto a mano in quattro metodi.
5. **L'auto-conferma chiede `assign`.** Chi può mettere una persona sul
   turno conferma subito anche sé stesso. È la stessa regola, ora in un
   punto solo.
6. **`CancelShifts` chiede al Gate** (`Gate::forUser`), come le Action del
   9.2. Il suo rifiuto diventa 404, come nelle Policy. Prima era 403, ma
   ogni rotta controllava prima di chiamarla.
7. **Le rotte della giornata si spostano in `routes/volunteer.php`** con le
   altre di Gestione turni, con gli URL e i nomi di prima
   (`shifts.replicate-day`, `shifts.destroy-day`). Il gruppo è `auth`,
   come prima.
8. **Il test architetturale si allarga a tutto il codice** e cambia nome.
   I controlli rimasti sono elencati per file:
   - `authorizeTenant` per eventi e persone, le cui Policy non sono in
     nessuno step;
   - `managedAreaIds()` nella pagina `/me`.

   Le Action `ErasePerson`, `ReplicateEdition` e `InviteToAccount`
   controllano l'associazione in riga (`isOrganizer()` e `tenant_id`).
   Sono fuori dal perimetro del 9.3, e la scansione non le cerca.
9. **I nomi restano.** La revisione (§5.1) segnala anche che azioni di
   gestione vivono nel namespace `Volunteer\` e sotto `/me`. Rinominare
   non era nel piano: Gestione turni resta su
   `Volunteer\ManagerShiftController`.

**Il piano originale**

- *Cosa:*
  - Policy per Area, Shift e ShiftSignup, con lo stesso controllo del tenant
    di 9.2 finché non arriva lo step 10;
  - `replicateDay` e `destroyDay` si spostano nel controller che resta,
    **mantenendo URL e nome** delle rotte;
  - poi, in un commit di pura sottrazione, si tolgono le rotte organizzatore
    `shifts.store`, `shifts.update`, `shifts.destroy`, `signups.update` e
    `signups.destroy`, con i metodi relativi.
- *Test:*
  - i test duplicati in 0.5 restano verdi; si tolgono gli originali sulle
    rotte rimosse (in `NewShiftsNotificationTest`, la riga `organizer route`
    del provider);
  - la matrice cross-tenant resta invariata, tranne le 6 righe sulle rotte
    rimosse, che hanno già la gemella `/me` (vedi 0.5, "Per il 9.3");
  - i test di `ShiftCancelled` e della replica sull'ora legale restano verdi
    dopo lo spostamento.
- *Completato quando:*
  - nessun riferimento alle rotte rimosse resta in `app/`, `resources/js/` e
    `tests/`;
  - ogni metodo rimosso ha un duplicato verde nella checklist dello 0.5;
  - replica e cancellazione del giorno funzionano per organizzatore e
    responsabile.

**9.4 — Ruolo per edizione ✔ fatto (13/12/2026)** · Dipende da: 9.2, 9.3,
5.5 · Decisione: D26, D27 · Stima: 1 giorno

**Esito.**
- **Un ruolo lavora nella sua edizione fino a 30 giorni dopo l'ultimo
  giorno**, cioè fino alle 23:59:59 del trentesimo giorno (ora di Roma).
  Dopo, chi vi ha avuto un ruolo la consulta soltanto.
  - Un'edizione senza date non è conclusa.
  - Per l'organizzatrice non cambia niente.
- **Leggere e lavorare sono due domande diverse ad `Access`.**
  - `managesArea`, `managedAreaIds`, `managesAnyArea` e `isStaff`
    restano la lettura e contano tutti i ruoli.
  - `runsArea`, `runsAnyArea` e `worksIn` contano solo i ruoli delle
    edizioni aperte. `worksIn` prende il posto di `hasRoleIn`.
  - La regola dei 30 giorni sta in un punto solo,
    `Event::isClosedToRoles()`.
- **Decide l'edizione del record, non quella scelta** (D27). Con il 2026
  selezionato, il responsabile crea un turno nella sua Cucina 2027.
- **Le risposte a chi consulta soltanto:**
  - scrivere su un record della propria edizione conclusa dà 403;
  - i record che non ha mai visto restano 404;
  - Cassa, Comande e la scelta della cassa danno 403 nell'edizione
    conclusa;
  - `POST /me/people` e la creazione di un fornitore danno 403 a chi non
    lavora più in nessuna edizione. Sono record dell'associazione, non di
    un'edizione: chi è responsabile anche nel 2027 li crea ancora.
- **L'interfaccia lo dice.** Il contesto condiviso ha
  `eventContext.current.readOnly`:
  - il menu toglie Cassa e Comande;
  - Gestione turni e Forniture tolgono le azioni e mostrano un avviso. Gli
    allegati si scaricano ancora;
  - Gestione turni non riceve `people` e `inviteUrl` se nessuna area
    mostrata si gestisce. I contatti arrivano solo per le aree che si
    gestiscono.
- **La tabella del piano è rispettata riga per riga** (vedi *Completato
  quando*).
- **Test:**
  - 43 casi nuovi nel backend e 6 nel frontend;
  - i 20 test `test_bug_adr005_past_role_…` sono invertiti, come le celle
    della matrice congelate in attesa del 9.4;
  - le suite: SQLite e PostgreSQL 1741, concorrenza 13, frontend 205.

*Codice*
- **`Event::isClosedToRoles()`**, con la costante
  `ROLE_DAYS_AFTER_END = 30`.
- **`Access`:**
  - `worksIn(evento)`, `runsArea(area)` e `runsAnyArea()` guardano i
    ruoli delle edizioni aperte;
  - come gli altri, li legge una volta per richiesta;
  - `hasRoleIn` è tolto.
- **La base `Policy`:**
  - `runsArea` chiede `Access::runsArea`;
  - `changeInArea` lascia agire chi lavora nell'area. Chi la gestisce solo
    in lettura riceve 403, gli altri 404. `areaRecord` la usa dopo il
    controllo dell'associazione;
  - `readAreaRecord` lascia leggere un record dell'area, come l'allegato,
    anche a edizione conclusa;
  - `worksIn(persona, evento)`.
- **Le Policy dei moduli:**
  - `SupplyPolicy::create` e `TillPolicy::create` usano `changeInArea`;
  - `SupplyAttachmentPolicy::view` usa `readAreaRecord`;
  - `SupplierPolicy::create` è nuova: organizzatrice, o chi lavora in
    un'area;
  - `OrderPolicy::create` e il pagamento di un ordine senza cassa chiedono
    `worksIn`;
  - `OrderItemPolicy::viewAny` è nuova: le Comande dell'edizione.
- **Controller:**
  - `OrderController::index` (Cassa), `KitchenController::index`
    (Comande) e `TillController::select` chiedono al Gate per l'edizione
    scelta;
  - `SupplierController::store` chiede `create` su `Supplier`;
  - `ManagerPeopleController::store` risponde 403 a chi non lavora in
    nessuna area;
  - `ShiftManagementController` manda `people`, `inviteUrl` e i contatti
    solo per le aree in cui si lavora.
- **`HandleInertiaRequests`** aggiunge `eventContext.current.readOnly`.
- **Frontend:**
  - `ReadOnlyEditionNotice.vue` è nuovo;
  - `AppSidebar.vue` toglie Cassa e Comande;
  - `Manage/Shifts.vue`, `AreaShiftBoard.vue` e `ModeratedSignupList.vue`
    nascondono le azioni: Turno, Volontario, Invita, Replica, Elimina
    giornata, Clona, Modifica, Elimina, Conferma e Rifiuta, Rimuovi,
    Metti una persona;
  - `Forniture.vue` nasconde l'aggiunta, la modifica e la cancellazione
    delle forniture, «Allega» e la rimozione degli allegati, e il modulo
    dei fornitori.

*Test nuovi* (rossi sul codice di prima, salvo dove detto)
- **`AccessTest`** (5):
  - chi ha un ruolo in un'edizione conclusa legge la sua area e non ne
    gestisce nessuna;
  - la finestra dei 30 giorni: l'ultimo giorno, il trentesimo alle
    23:59:59, il trentunesimo a mezzanotte;
  - un'edizione senza date è aperta.
- **`ModulePoliciesTest`** (25) e **`ShiftPoliciesTest`** (5): le
  decisioni sul ruolo passato e sull'organizzatrice nell'edizione
  conclusa.
- **`AccessMatrixTest`** (2):
  - il responsabile di un'edizione aperta riceve persone, link d'invito e
    contatti. Prima era rosso solo per `readOnly`, che non c'era;
  - decide l'edizione del record, non quella scelta.
- **`ModuleAccessMatrixTest`** (1): il ruolo passato legge Forniture della
  sua edizione, allegato compreso.
- **`SharedPropsTest`** (5):
  - `readOnly` per volontaria (nessun contesto), responsabile, ex
    responsabile e organizzatrice;
  - nessun token d'invito per l'ex in Gestione turni.
- **Frontend** (6): `AppSidebar` (2), `Forniture` (2) e `Manage/Shifts`
  (2, file nuovo). Tre provano la sola lettura. Gli altri tre provano che
  in un'edizione aperta le azioni restano, e sono verdi anche prima.

*Test cambiati*
- **I 20 test `test_bug_adr005_past_role_…` sono invertiti** e hanno
  cambiato nome:
  - 8 in `AccessMatrixTest`, per esempio
    `test_a_past_role_creates_no_shifts_in_its_past_edition`;
  - 9 in `ModuleAccessMatrixTest`, per esempio
    `test_a_past_role_does_not_open_cassa`;
  - 1 in `ManagedAreasTest`;
  - 2 in `DayOperationsTest`.
- **Le matrici:**
  - le celle `ex` passano a 403 sui record dell'edizione conclusa;
  - le celle della finestra dei 30 giorni sono ora l'esito voluto;
  - `ChecksAccess` non ha più step in attesa: il `bug()` resta per chi
    congelerà un esito.
- **`ManagedAreasTest`:**
  - le edizioni hanno le date;
  - ogni test prova anche `runsArea`;
  - il vecchio `assertRuns` si chiama `assertManages`.
- **`DayOperationsTest`:** l'edizione passata ha una fase a maggio 2026.
  Senza date restava aperta.
- **`EventsReadOncePerRequestTest`:**
  - Cassa e Comande leggono il contesto una volta prima del 403;
  - l'ex apre 7 pagine invece di 9.
- **`AccessIsDecidedByPoliciesTest`:**
  - cerca anche `runsArea`, `worksIn`, `runsAnyArea` e `managesAnyArea`;
  - i due controlli di `POST /me/people` e la destinazione dopo il login
    entrano nella lista `KNOWN`.

*Verifiche (in locale)*
- **Mutazioni:** 46, su SQLite con la suite intera e su Vitest; 45
  uccise.
  - La regola (4): i ruoli non chiudono mai, chiudono un giorno prima o un
    giorno dopo, un'edizione senza date è chiusa.
  - `Access` (7): i ruoli chiusi contati come aperti, l'organizzatrice
    fuori o ovunque.
  - Le Policy (10 su 11): 404 al posto di 403 e il contrario, la lettura
    che chiede di lavorare, ogni nuova regola aperta a tutti.
  - I controller (9): Cassa, Comande, scelta della cassa e fornitori
    senza controllo, `POST /me/people` a ogni ruolo, `people` e contatti
    sempre o mai.
  - Il contesto (2): `readOnly` mai o rovesciato.
  - Il frontend (13): ogni azione sempre visibile, l'avviso assente, Cassa
    e Comande nel menu.
- **La sopravvissuta è equivalente:** `Policy::worksIn` senza il
  controllo dell'associazione.
  - `Access::worksIn` guarda solo le edizioni e i ruoli dell'associazione
    di chi agisce, quindi l'evento di un'altra associazione non passa
    comunque.
  - Il controllo resta come difesa in profondità, come in `areaRecord`.
- **Sul codice di prima** (ripristinati `app/` e il frontend del 9.3),
  nei file di test cambiati, 99 test su 656 sono rossi:
  - 77 falliscono;
  - 22 vanno in errore, perché chiamano i metodi nuovi di `Access`.

  Il test architetturale, cambiato dopo quel giro, sul codice di prima
  fallisce anche lui. Nel frontend sono rossi i 3 test della sola lettura e verdi i 3 di
  controllo.
- **Nel browser** (Chromium, sul database di prova PostgreSQL del 9.2,
  con la Sagra 2026 conclusa da 48 giorni). Le persone sono tre: il
  responsabile della Cucina 2026 e della Cucina 2027, un ex con un ruolo
  solo nel 2026, l'organizzatrice. Per ciascuno: il menu, il contesto,
  Gestione turni, Forniture, le pagine, 24 scritture del responsabile e 7
  dell'ex.
  - Con il 2027 il responsabile vede e fa tutto come prima.
  - Con il 2026:
    - il responsabile e l'ex non hanno Cassa e Comande nel menu, e le
      pagine rispondono 403;
    - Gestione turni e Forniture mostrano l'avviso e nessuna azione;
    - l'allegato si scarica;
    - Panoramica, Calendario, Volontari e `/me` rispondono 200;
    - le 21 scritture del responsabile sui record del 2026 e le 7 dell'ex
      danno 403 e non cambiano niente;
    - la persona e il fornitore del responsabile vengono creati (302),
      perché lavora ancora nel 2027 (deviazione 6);
    - il turno nella Cucina 2027 viene creato (302).
  - L'organizzatrice nel 2026 vede tutto e può tutto, come prima.
  - Login: si arriva su `/manage/overview` con `auth.role` `manager`, per
    il responsabile e per l'ex.
  - A 390 px l'avviso sta nella pagina, senza scorrimento orizzontale.
    Nessun errore nella pagina.
  - Lo stesso giro sul codice di prima dà 39 risultati identici su 84:
    tutti quelli dell'organizzatrice e del 2027. I 45 diversi sono quelli
    del 2026 elencati sopra. Prima le 21 scritture passavano.
- **Le suite:** SQLite e PostgreSQL 1741 test, concorrenza 13, frontend
  205. Pint, ESLint e Prettier puliti.
- **In CI**, sul commit `0cfb125` (annotato dal 10.1, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1741 test e i 13 di
  concorrenza; `:0cfb125…` è su GHCR.

*Completato quando*
- **La tabella del piano**, riga per riga, con l'ex responsabile sulla sua
  edizione passata:
  - `GET /manage/overview`, `/manage/calendar`, `/manage/people`: 200, con
    i contatti mascherati come prima;
  - `GET /manage/shifts`: 200, senza `people`, `inviteUrl` e azioni;
  - `GET /forniture`: 200, in sola lettura;
  - `GET /cassa`, `/comande`: 403;
  - `POST`/`PUT` su ordini, casse, forniture e fornitori: 403;
  - `POST /me/people`, `PUT`/`DELETE /me/signups` e le rotte di gestione
    di `/me/shifts`: 403;
  - `PUT /orders/{id}` dell'edizione corrente: 403, come dall'1.1;
  - `auth.role`: `manager`;
  - dopo il login: `/manage/overview`.

  Lo provano `AccessMatrixTest`, `ModuleAccessMatrixTest`,
  `SharedPropsTest` e il giro nel browser.
- **I test `test_bug_adr005_past_role_…` sono invertiti** riga per riga,
  come le righe della matrice.
- **Mezzanotte più 30 giorni:** `AccessTest` e
  `AccessMatrixTest::test_the_past_role_at_the_end_of_its_30_days`.
- **Due edizioni aperte:**
  `AccessMatrixTest::test_with_two_editions_open_roles_in_both_run_both`,
  che c'era dal 9.1: con l'una o l'altra selezionata, il responsabile crea
  turni in tutte e due.
- **Un'edizione aperta e una conclusa:**
  - `ManagedAreasTest::test_roles_in_two_editions_add_up`;
  - `AccessMatrixTest::test_the_edition_of_the_record_decides_not_the_selected_one`;
  - il giro nel browser.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - **Il 9.3 e il 9.4 vanno in produzione insieme** (§8, «tutto o
    niente»): entro il 15 aprile, oppure da ottobre 2027. Non ci sono
    migrazioni.
  - Dopo il deploy, chi era responsabile di un'edizione finita da più di
    30 giorni la consulta soltanto. Se un responsabile deve ancora
    caricare una fattura, la carica l'organizzatrice.
  - Facoltativo, alla prossima versione dell'accordo sul trattamento:
    aggiungere all'allegato A che dopo 30 giorni dalla fine dell'edizione
    i responsabili la consultano soltanto. Il testo di oggi resta vero,
    perché i responsabili vedono comunque solo le proprie aree. Cambiarlo
    ora richiederebbe una nuova accettazione (`TERMS_VERSION`).

*Deviazioni dal piano*
1. **I middleware `staff` e `manager` restano come sono.** Lasciano
   entrare chi ha avuto un ruolo, perché le letture servono. Decidono le
   Policy e i controller.
   - Il piano diceva che «staff» significa ruolo in un'edizione aperta.
     Qui vale per lavorare, non per entrare.
   - La telemetria della cassa resta 204 anche per l'ex, come la matrice
     la congela: senza Cassa non ha niente da mandare.
2. **403 e non 404 sui record della propria edizione conclusa.** Chi li
   vede nella pagina riceve un rifiuto, non un «non esiste». I record mai
   visti restano 404.
3. **I contatti in Gestione turni.** La tabella non li nomina: arrivano
   solo per le aree in cui si lavora, coerente con i «contatti
   mascherati» di D27.
4. **Il «mostra» dei contatti in Volontari resta**, registrato nel log
   come per l'edizione in corso. La tabella chiede i contatti mascherati,
   e lo sono.
5. **`POST /orders` dell'ex sull'edizione corrente dà 403**, non più
   l'errore sul prodotto. `RegisterOrder` chiede prima alla Policy (D23):
   chi non vende più è rifiutato prima di leggere le righe.
6. **Persone e fornitori seguono l'associazione, non l'edizione.** Chi
   lavora in un'area di qualunque edizione aperta li crea ancora, anche
   con un'edizione conclusa selezionata.
7. **I due controlli di `POST /me/people` restano nel controller**, e il
   test architetturale ora li cerca e li elenca:
   - `managesAnyArea`, che c'era già;
   - `runsAnyArea`, nuovo.

   Le persone non hanno una Policy in nessuno step. Per lo stesso motivo
   la lista comprende la destinazione dopo il login, che non lascia
   fuori nessuno.
8. **`EventsReadOncePerRequestTest` cambia**: Cassa e Comande ora
   rispondono 403 all'ex dopo aver letto il contesto, una volta.

**Il piano originale**

- *Cosa:* "staff" significa "ruolo in un'edizione non conclusa da più di 30
  giorni". Dopo, sola lettura secondo questa tabella.

  | Ex responsabile, sulla propria edizione passata | Atteso |
  |---|---|
  | `GET /manage/overview`, `/manage/calendar`, `/manage/people` | 200 (contatti mascherati) |
  | `GET /manage/shifts` | 200, senza le props `people` e `inviteUrl` e senza azioni |
  | `GET /forniture` | 200 in sola lettura |
  | `GET /cassa`, `/comande` | 403 |
  | `POST`/`PUT` su ordini, casse, forniture, fornitori | 403 |
  | `POST /me/people`, `PUT`/`DELETE /me/signups`, `/me/shifts` di gestione | 403 |
  | `PUT /orders/{id}` dell'edizione corrente | 403 (già dall'1.1) |
  | `auth.role` | `manager` (invariato) |
  | Redirect dopo il login | `/manage/overview` (invariato) |

- *Test:* si invertono i test `test_bug_adr005_past_role_…` riga per riga e
  le righe `target` della matrice; casi di mezzanotte più 30 giorni e di due
  edizioni aperte.

### 10 — Scope di tenancy (ADR-003 B, corretta)

Dipende da: 9.1, 0.2, 6, 5.1 · Stima complessiva: 4 giorni

**Prima del cambio:**
- `TenantIdOnCreateTest` (P1);
- `test_recovery_by_phone_flags_people_in_every_tenant` (P1);
- un test che serializza e deserializza ogni notifica con il contesto
  azzerato.

*(Scritti con il 10.1, prima del suo cambio: vedi il suo Esito.)*

**10.1 — TenantContext ✔ fatto (14/12/2026)** · Stima: 1,5 giorni

**Esito.**
- **`TenantContext` dice per quale associazione lavorano la richiesta o il
  job.** Nessuno lo legge ancora: lo leggeranno gli scope del 10.2 e del
  10.3. Il comportamento non cambia.
- **Nella richiesta** viene dalla persona che la guardia risolve:
  - dalla sessione, con l'evento `Authenticated`;
  - dal solo cookie remember, con `Login`: in quel caso la guardia non
    emette `Authenticated`;
  - il middleware `auth` gira prima del binding delle rotte, quindi il
    contesto c'è già quando la rotta carica i suoi record;
  - un ospite non ne ha, il logout lo toglie, il cambio di persona con il
    link magico lo sposta sull'associazione della nuova persona.
- **Nel job** il payload porta `fieste:tenant`, con l'associazione e il
  bypass di chi l'ha messo in coda.
  - Il worker lo reimposta a `JobProcessing`, prima di deserializzare i
    modelli del job.
  - Un job messo in coda prima del deploy non ha la chiave e parte senza
    contesto, anche se il job prima ne aveva uno.
- **Ogni richiesta e ogni job parte vuoto.** `TenantContext` è un'istanza
  scoped: il worker demone la azzera prima di ogni job, e con `--once`
  ogni processo parte da zero.
- **`bypass(fn)`** segna i percorsi che servono ogni associazione per
  scelta.
  - Dopo, lo stato di prima torna, anche se `fn` lancia un'eccezione e
    anche annidato.
  - I job messi in coda dentro `bypass` girano in bypass anche nel worker.
- **Test:**
  - 67 casi scritti prima del cambio, verdi prima e dopo;
  - 12 nuovi, rossi sul codice di prima;
  - le suite: SQLite e PostgreSQL 1818, concorrenza 15, frontend 205.

*Prima del cambio* (commit `769e768`, verdi sul codice di prima)
- **`TenantIdOnCreateTest`** (55):
  - 12 creazioni, 9 da autenticato e 3 da ospite (invito, recupero
    dell'accesso, password dimenticata): ogni riga nuova ha il `tenant_id`
    dell'associazione di chi la crea;
  - le 41 scritture su un record della matrice cross-tenant: le righe
    toccate restano nell'associazione del record;
  - la registrazione: la nuova associazione possiede la persona e l'invito
    che scrive;
  - un test confronta l'elenco con il router. Ogni scrittura senza id è un
    caso, oppure sta tra le 24 che non aggiungono righe di
    un'associazione, ognuna con il suo motivo.
- **`RecoveryTest::test_recovery_by_phone_flags_people_in_every_tenant`**
  (1): il recupero per telefono segna le persone di tutte le
  associazioni con quel numero, e nessun'altra.
- **`QueuedNotificationsTest`** (11):
  - ognuna delle 10 notifiche in coda, messa in coda da A e da B, va nella
    coda `database`;
  - un worker che parte senza niente la consegna (`queue:work --once`
    dopo l'azzeramento): ognuna arriva alla sua persona, con i dati della
    sua associazione e nessuno dell'altra;
  - un test controlla che ogni classe in coda abbia il suo caso.
- **`TwoTenants`** ha ora `resetToAWorker()` e `mailTo()`, prima privati
  di `CrossTenantByDesignTest`.

*Codice*
- **`app/Support/TenantContext.php`**, nuovo: `id()`, `bypassing()`,
  `enter()`, `leave()`, `bypass()`, `toPayload()` e `fromPayload()`.
- **`AppServiceProvider`:**
  - registra `TenantContext` come scoped;
  - `Authenticated` e `Login` impostano il contesto, se l'utente è una
    `Person`;
  - `Logout` e `CurrentDeviceLogout` lo tolgono;
  - `Queue::createPayloadUsing` lo mette nel payload di ogni job;
  - `JobProcessing` lo reimposta dal payload.

*Test nuovi* (rossi sul codice di prima)
- **`TenantContextTest`** (10):
  - con la sola sessione, e con il solo cookie remember a sessione vuota,
    ogni query della richiesta (tranne quella della guardia su `people`)
    vede l'associazione di chi entra. L'evento di B risponde 404, e
    l'elenco degli eventi mostra quelli di A e nessuno di B;
  - un ospite non ha contesto, il logout lo toglie, il cambio di persona
    con il link magico lo sposta su B;
  - due job, di A e di B: il payload porta l'associazione. Dopo
    l'azzeramento il contesto è vuoto. Durante l'invio di ciascuno vale
    l'associazione di chi l'ha messo in coda, anche con due `--once` di
    fila nello stesso processo;
  - un job messo in coda in `bypass` gira in bypass, quello dopo no;
  - `bypass` annidato e con un'eccezione, il payload senza contesto, lo
    stato scoped.
- **`QueueWorkerProcessTest`** (2, gruppo `pgsql`):
  - il worker è un processo vero, sui dati confermati del database;
  - due varianti: un `queue:work --once --stop-when-empty` per job, e il
    demone di `docker-compose.yml` che li prende uno dopo l'altro;
  - le email si leggono dal suo stderr (`MAIL_MAILER=log`,
    `LOG_CHANNEL=stderr`): una per destinatario, con i dati della sua
    associazione;
  - nessun job fallito.

*Test cambiati*
- **`TwoTenants::resetToAWorker`** svuota anche la sessione e mette la
  richiesta vuota della console, come fa `SetRequestForConsole`. Prima
  restava la richiesta del test precedente, con i suoi cookie: la guardia
  ricreata provava il cookie remember vecchio, e poi non lo riprovava più.
  `CrossTenantByDesignTest` e `QueuedNotificationsTest` lo usano e restano
  verdi, anche sul codice di prima.

*Verifiche (in locale)*
- **Mutazioni:** 15, su SQLite con la suite intera e una sul gruppo
  `pgsql`. Sono tutte uccise:
  - la guardia (5): senza `Login`, senza `Authenticated`, senza `Logout`,
    `leave` che non toglie niente, `enter` che tiene la prima
    associazione;
  - la coda (6): il payload senza il contesto (in processo e fuori),
    senza il bypass, il job che non lo reimposta, che lo reimposta solo
    se c'è la chiave, che ignora il bypass;
  - `bypass` (2): senza `finally`, e che ripristina `false` invece dello
    stato di prima;
  - singleton invece di scoped (1);
  - il recupero per telefono che segna solo la prima persona (1).

  Al primo giro «ripristina `false`» sopravviveva: il test annidato non
  guardava il bypass esterno dopo quello interno. Ora lo guarda.
- **Sul codice di prima** (tolti `TenantContext` e il collegamento nel
  provider):
  - i 12 test nuovi sono rossi: 10 vanno in errore e 2 falliscono;
  - i 67 scritti prima del cambio sono verdi, anche con il
    `resetToAWorker` cambiato;
  - nella cartella `Tenancy` sono rossi solo i 10 di `TenantContextTest`.
- **Nel browser:** lo stesso giro del 9.4 (le 3 persone, 84 risultati),
  sul codice nuovo, dà gli stessi 247 valori di ieri. Il log del server
  non ha errori.
- **Le suite:** SQLite e PostgreSQL 1818 test, concorrenza 15, frontend
  205. Pint, ESLint e Prettier puliti; il frontend non cambia.
- **In CI**, sul commit `8f5d1af` (annotato dal 10.2, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1818 test e i 15 di
  concorrenza; `:8f5d1af…` è su GHCR.

*Completato quando*
- **Una richiesta con il solo cookie remember e la sessione vuota**
  (`withCookie`, non `actingAs`) vede i propri dati e nessuno dell'altra
  associazione:
  `TenantContextTest::test_the_remember_cookie_alone_sets_the_association_before_the_route_binds_its_records`.
- **Dopo l'azzeramento e prima di `queue:work --once` il contesto è
  vuoto; dopo il job la notifica è del destinatario giusto:**
  `TenantContextTest::test_each_job_runs_in_the_association_it_was_queued_in`
  e `QueuedNotificationsTest`.
- **La variante fuori processo nel gruppo `pgsql`:**
  `QueueWorkerProcessTest`, con il comando del piano e con il demone.
- I tre test di «Prima del cambio» ci sono e sono verdi prima e dopo.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - Non ci sono migrazioni.
  - **Il blocco 10 va in produzione intero** (§8): 10.1, 10.2 e 10.3 entro
    il 15 aprile, oppure da ottobre 2027. Il 10.1 da solo non cambia
    comportamenti, come il 9.1, ma §8 non lo esenta.
  - **Meglio mandare il 10.1 prima del 10.2**, nella stessa finestra. Così
    i job in coda portano già il contesto quando arriva lo scope. Se vanno
    insieme, la coda va svuotata prima del deploy: un job senza la chiave
    girerebbe senza associazione.

*Deviazioni dal piano*
1. **Solo gli eventi, niente risoluzione pigra da `Auth::user()`.** Il
   piano lasciava la scelta. Gli eventi bastano, perché `auth` gira prima
   del binding.
   - Nelle rotte senza `auth` il contesto arriva solo se qualcosa chiede
     la persona, per esempio il middleware `guest`.
   - Il 10.3 deve tenerne conto: le rotte da ospite (link magico, invito,
     recupero) non hanno contesto.
2. **Il payload porta anche il bypass**, non solo l'associazione: un job
   messo in coda in un percorso cross-tenant per scelta resta tale nel
   worker.
3. **Il logout toglie il contesto e il cambio di persona lo sposta.** Il
   piano non lo diceva.
4. **`TenantIdOnCreateTest` copre ogni scrittura**: le creazioni, quelle
   da ospite, quelle su un record e la registrazione. Il piano dava solo
   il nome. Il confronto con il router fa entrare ogni rotta nuova.
5. **Le notifiche passano dalla coda vera** (`database` e `queue:work`),
   non da `serialize` e `unserialize` a mano: così il test prova anche gli
   hook.
6. **Fuori processo, due varianti**: il comando del piano e il demone di
   produzione. Nel 10.1 il processo vero prova la consegna e il payload.
   Che il contesto valga durante il job lo provano i test in processo,
   perché ancora nessuno lo legge. Con lo scope del 10.2 lo stesso test lo
   proverà anche da fuori.
7. **Il token del dispositivo non c'è:** l'11.1 non è fatto. Lo collegherà
   l'11.1, come dice il suo piano.

**Il piano originale**

- *Cosa:*
  - il contesto si imposta dagli eventi `Authenticated` **e** `Login` (il
    rientro con il cookie remember emette solo `Login`), oppure si risolve in
    modo pigro da `Auth::user()` al primo accesso. Person non ha lo scope,
    quindi non c'è ricorsione;
  - se 11.1 è già in produzione, il contesto si imposta anche dal token del
    dispositivo;
  - il middleware resta escluso, perché girerebbe dopo il binding delle
    rotte;
  - `TenantContext` registrato come istanza scoped, così il worker lo azzera
    tra un job e l'altro;
  - hook della coda (`createPayloadUsing` più `JobProcessing`);
  - `TenantContext::bypass(fn)` per i percorsi cross-tenant per scelta.
- *Test:*
  - una richiesta con il solo cookie remember e la sessione vuota
    (`withCookie`, non `actingAs`) vede i propri dati e nessuno di un altro
    tenant;
  - dopo l'azzeramento dello stato e prima di `queue:work --once`,
    `TenantContext` è vuoto; dopo il job, la notifica è consegnata al
    destinatario giusto;
  - variante fuori processo nel gruppo `pgsql` (0.11): dati confermati e
    `Process::run('php artisan queue:work --once --stop-when-empty')`.

**10.2 — Scope sui modelli di modulo ✔ fatto (14/12/2026)** · Dipende da: 10.1 · Stima: 1 giorno

**Esito.**
- **Ogni query di un record di modulo vede solo l'associazione del
  contesto.** Il trait `BelongsToTenant` mette lo scope `TenantScope` su 9
  modelli:
  - i 7 del piano: Supplier, Supply, SupplyAttachment, Till, Product, Order
    e OrderItem;
  - più OrderPaymentChange e PosTelemetryReport.

  Lo scope vale ovunque Eloquent costruisce la query: il binding delle
  rotte, le relazioni, l'eager loading, `whereHas` e gli update e i delete
  di massa.
- **Senza contesto la query fallisce in modo chiuso**, con
  `TenantContextException`, invece di vedere tutte le associazioni. In
  `bypass` le vede tutte, per scelta.
- **Un record nuovo prende l'associazione del contesto.** Se ne dichiara
  un'altra, o se non c'è contesto, la creazione fallisce.
- **`TenantRule::exists`** vincola all'associazione le regole `exists` sui
  fornitori, sui prodotti e sulle casse. Le regole `exists` passano da
  `DB::table`, e lo scope di Eloquent non le vede.
- **Le Policy dei moduli non guardano più l'associazione.** Un record di
  un'altra associazione non si trova, e la rotta risponde 404 prima della
  Policy.
- **Le risposte non cambiano.** Il giro del 9.4 dà gli stessi 247 valori.
  La prova cross-tenant nel browser dà lo stesso risultato sul codice
  nuovo e su quello di prima.
- **Test:**
  - 25 nuovi, 24 rossi sul codice di prima;
  - le suite: SQLite e PostgreSQL 1838, concorrenza 15, frontend 205.

*Codice*
- **Nuovi:**
  - `app/Models/Concerns/BelongsToTenant.php`: lo scope, e il
    `tenant_id` alla creazione;
  - `app/Support/TenantScope.php`: filtra su `tenant_id`, qualificato con
    la tabella, così regge i join;
  - `app/Support/TenantRule.php`: `exists()` con l'associazione del
    contesto, e senza vincolo in `bypass`;
  - `app/Exceptions/TenantContextException.php`: la query senza contesto e
    il record di un'altra associazione.
- **`TenantContext::filterId()`:** l'associazione per lo scope, `null` in
  `bypass`, eccezione senza contesto.
- **I controller** non passano più il `tenant_id` della persona:
  `ProductController`, `SupplyController`, `TillController` e
  `PosTelemetryController`.
  - Restano i `tenant_id` presi da un record: l'evento in `RegisterOrder`,
    l'ordine per le righe e per i cambi di pagamento, la fornitura per gli
    allegati, la copia dei prodotti. Il trait li controlla.
- **Le regole** usano `TenantRule::exists`: il fornitore della fornitura,
  i prodotti e le casse in `TillController`, i prodotti in
  `RegisterOrder`, la cassa della telemetria.
- **`attachments:orphans`** legge gli allegati di tutte le associazioni in
  `bypass`.
- **Le Policy:**
  - `OrderPolicy`, `OrderItemPolicy`, `ProductPolicy`, `SupplierPolicy`,
    `SupplyPolicy`, `SupplyAttachmentPolicy` e `TillPolicy` non chiedono
    più l'associazione;
  - `Policy` ha `organizer()` e `readInArea()`, senza record;
    `readAreaRecord` diventa `readInArea`;
  - `areaRecord`, `organizerRecord` e `ofAnotherAssociation` restano per
    le Policy del core, fino al 10.3.
- **`DEPLOY.md`:** una nota su tinker, che non ha contesto (vedi «Da fare»).

*Test nuovi*
- **`TenantScopeTest`** (23), rossi sul codice di prima:
  - per ognuno dei 9 modelli, senza contesto `get`, `count`, `find` ed
    `exists` falliscono;
  - per ognuno dei 9, la query vede A nel contesto di A, B in quello di B,
    tutti in `bypass`, e tutti in `bypass` dentro A;
  - relazioni, `whereHas`, un join e le relazioni dei record vedono solo
    l'associazione del contesto, e senza contesto falliscono;
  - un update di massa cambia solo le righe del contesto;
  - un record nuovo prende l'associazione del contesto. Con un'altra
    associazione, o senza contesto, fallisce;
  - `TenantRule::exists` rifiuta l'id dell'altra associazione.
- **`ModulePoliciesTest::test_another_associations_records_are_not_found`**
  (1), rosso sul codice di prima: 10 record, dal fornitore all'ordine
  senza cassa, nel contesto dell'estranea non si trovano, in quello
  dell'organizzatrice sì.
- **`TenantContextTest::test_a_command_starts_with_none`** (1): un comando
  lanciato da un test parte senza contesto. È verde anche sul codice di
  prima, perché prova l'impianto dei test (vedi le deviazioni).

*Test cambiati*
- **`ModulePoliciesTest`:** tolte 5 righe dell'estranea, che ora non
  arrivano alla Policy: il fornitore, la cassa dell'evento, il prodotto e i
  due cambi di pagamento. Le copre il test nuovo.
- **`TestCase`** e **`PendingCommandInItsOwnContext`**, nuovo:
  - il codice del test gira in `bypass`: prepara e controlla dati di ogni
    associazione;
  - ogni richiesta parte con un contesto nuovo, quello della persona di
    `actingAs`. Senza persona è vuoto: lo riempiono la guardia e il cookie
    remember, come in produzione;
  - ogni comando di `$this->artisan()` parte vuoto, come in produzione;
  - `inContextOf($persona, fn)` esegue codice nel contesto di una persona.
- **`TenantContextTest`:** il contesto si legge mentre la richiesta o il
  job girano, non dopo: alla fine della richiesta torna quello del test.
  Il job in `bypass` si mette in coda nel contesto di una persona.
- **`QueuedNotificationsTest`:** le notifiche si mettono in coda nel
  contesto del responsabile di A e di B, e il test guarda che il payload
  porti la loro associazione. Prima il contesto veniva da `actingAs`.
- **`TwoTenants::resetToAWorker`** tiene il contesto del test dopo
  l'azzeramento delle istanze scoped.

*Verifiche (in locale)*
- **Mutazioni:** 22, tutte uccise. Due sopravvivevano al primo giro:
  - «`attachments:orphans` senza `bypass`»: in un test Laravel non emette
    gli eventi dei comandi, e l'impianto che li ascoltava non scattava.
    Ora `TestCase` sostituisce `artisan()`, e il test degli orfani la
    uccide;
  - «i comandi dei test in `bypass`»: nessun test guardava l'impianto. La
    uccide il test nuovo `test_a_command_starts_with_none`.

  Le altre 20, e chi le uccide:
  - lo scope che non filtra, che non chiede il contesto, che ignora il
    `bypass`, con la colonna non qualificata;
  - la creazione che non riempie, che accetta un'altra associazione, che
    passa senza contesto;
  - `TenantRule` senza associazione, la regola del fornitore senza;
  - le richieste dei test in `bypass`;
  - lo scope tolto da uno dei 9 modelli, uno alla volta.

  Le uccidono `TenantScopeTest`, il test nuovo di `ModulePoliciesTest`,
  le matrici `ModuleAccessMatrix`, `AccessMatrix` e `CrossTenantMatrix`, e
  `OrderIdempotencyTest`.
- **Sul codice di prima** (l'app del 10.1, i test nuovi):
  - 1838 test, 24 rossi: i 23 di `TenantScopeTest` e il test nuovo di
    `ModulePoliciesTest`;
  - `TenantContextTest`, `QueuedNotificationsTest` e
    `OrphanedAttachmentsTest` sono verdi anche lì.
- **Nel browser:**
  - il giro del 9.4 (le 3 persone, 84 risultati) dà gli stessi 247 valori;
  - una seconda associazione nel database di QA, con fornitore, fornitura,
    prodotto, cassa e ordine. L'organizzatrice della prima, con la sessione
    e poi con il solo cookie remember:
    - non vede il fornitore dell'altra in `/forniture`;
    - riceve 404 su modifica del fornitore, della cassa, della fornitura e
      dell'ordine, e sulla cancellazione del prodotto;
    - riceve 422 se crea una fornitura con il fornitore dell'altra;
  - i record dell'altra associazione restano com'erano;
  - il codice di prima dà lo stesso JSON: lo bloccavano le Policy del 9.2
    e i filtri espliciti sul `tenant_id`. I log non hanno 500.
- **In tinker**, senza `bypass`, `Supplier::query()->count()` lancia
  `TenantContextException`.
- **Le suite:** SQLite e PostgreSQL 1838 test, concorrenza 15, frontend
  205. Pint, ESLint e Prettier puliti; il frontend non cambia.
- **In CI**, sul commit `b20b9b8` (annotato dal 10.3, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1838 test e i 15 di
  concorrenza; `:b20b9b8…` è su GHCR.

*Completato quando*
- **La matrice cross-tenant e l'isolamento degli elenchi sono verdi**:
  `CrossTenantMatrix`, `ModuleAccessMatrix`, `AccessMatrix` e il test nuovo
  di `ModulePoliciesTest`.
- **Senza contesto una query di prova fallisce in modo chiuso:**
  `TenantScopeTest::test_without_a_context_a_query_fails_closed`, per
  ognuno dei 9 modelli.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - Non ci sono migrazioni.
  - **Il blocco 10 va in produzione intero** (§8), con il 10.1 prima o
    nella stessa finestra. Se vanno insieme, svuota la coda prima del
    deploy: un job senza contesto ora fallisce, se legge un record di
    modulo.
  - **La manutenzione da console** sui record di modulo va fatta dentro
    `app(App\Support\TenantContext::class)->bypass(fn () => …)`: senza,
    fallisce. Lo dice `DEPLOY.md`.

*Deviazioni dal piano*
1. **Anche OrderPaymentChange e PosTelemetryReport hanno lo scope.** Il
   piano elencava 7 modelli. Sono record di modulo con il loro
   `tenant_id`, quindi lo scope vale anche per loro.
2. **Fallire in modo chiuso è un'eccezione**, quindi un 500, non un
   elenco vuoto. Vale anche alla creazione, senza contesto o con un'altra
   associazione: un errore di programma si vede subito.
3. **Si toglie solo il `tenant_id` preso dalla persona.** Quello preso da
   un record resta, e il trait lo controlla. Resta anche la ricerca per
   `client_uuid` di `RegisterOrder` con il `tenant_id`: segue l'indice
   unico, e i test chiamano l'azione anche fuori da una richiesta.
4. **`TenantRule` solo sulle tabelle di modulo.** Le regole su eventi,
   aree e persone restano con il `tenant_id` esplicito fino al 10.3.
5. **Le Policy:** il piano diceva di togliere il controllo ridondante. Lo
   tolgo nelle 7 Policy dei moduli, e tengo nel `Policy` di base gli
   helper per il core. Le 5 righe dell'estranea in `ModulePoliciesTest`
   diventano il test «non si trovano».
6. **La strategia per `TestCase` arriva ora, non al 10.3:** senza, i test
   non avrebbero un contesto. Due fatti l'hanno decisa:
   - in un test Laravel non emette gli eventi dei comandi: lo ha mostrato
     una mutazione sopravvissuta, ora uccisa;
   - `Artisan::call()` in un test gira nel contesto del test, cioè in
     `bypass`. Oggi lo usa solo `RegistrationInviteTest`, su un comando del
     core: va guardato con il 10.3.
7. **La manutenzione da console** sui record di modulo ora chiede
   `bypass`. Il piano non ne parlava.

**Il piano originale**

- *Cosa:*
  - scope sui modelli Supply, Supplier, SupplyAttachment, Till, Product,
    Order e OrderItem;
  - `tenant_id` riempito alla creazione;
  - helper `TenantRule::exists` nelle loro regole di validazione;
  - si toglie il controllo del tenant ridondante dalle Policy di 9.2.
- *Test:* matrice cross-tenant e isolamento degli elenchi verdi; senza
  contesto una query di prova fallisce in modo chiuso.

**10.3 — Scope sui modelli del core ✔ fatto (14/12/2026)** · Dipende da: 10.2 · Stima: 1,5 giorni

**Esito.**
- **Ogni record di un'associazione ha lo scope.** Si aggiungono gli 8
  modelli del core del piano: Event, Phase, Area, SubArea, Shift,
  ShiftSignup, PersonRole e Department. Insieme ai 9 del 10.2 fanno 17.
  - Un test confronta l'elenco con i modelli che hanno un `tenant_id`: un
    modello nuovo senza scope lo fa fallire.
  - Restano senza scope solo Person, MagicLink, PasswordToken e
    RegistrationInvite: identità, credenziali e l'invito che fonda
    un'associazione. Si trovano prima che esista un contesto.
- **I percorsi da ospite funzionano come prima.**
  - Login, cookie remember, reset della password, join e registrazione non
    leggono record con lo scope prima del login: persone, associazioni,
    link e token. Poi il login imposta il contesto.
  - Il link magico e il recupero leggono i ruoli di chi trovano, e li
    leggono nell'associazione di quella persona, non in quella del
    dispositivo.
- **`TenantContext::within($id, fn)`** lavora per un'associazione sola e poi
  riporta lo stato di prima, come `bypass`. Lo usano due punti:
  - `Person`, per le proprie righe: i ruoli in `getsMagicLinks()`, le
    iscrizioni e i ruoli in `anonymize()`;
  - i promemoria: ognuno va in coda nell'associazione della sua iscrizione.
- **I comandi che servono tutte le associazioni** girano in `bypass`:
  `deploy:allowed`, `departments:backfill`,
  `people:managers-without-email` e la lettura dei promemoria.
- **Le Policy non chiedono più l'associazione.** Il `Policy` di base perde
  `ofAnotherAssociation`, `areaRecord` e `organizerRecord`.
- **Le risposte non cambiano:**
  - il giro del 9.4 dà gli stessi 247 valori;
  - la prova tra associazioni nel browser dà gli stessi 54 valori sul
    codice di prima e su quello nuovo.
- **Test:**
  - 32 nuovi: 21 rossi sul codice di prima, 11 verdi prima e dopo;
  - le suite: SQLite e PostgreSQL 1867, concorrenza 15, frontend 205.

*Prima del cambio* (verdi sul codice del 10.2 e sul nuovo)
- **`GuestPathsTest`** (10): parte da un dispositivo senza nessuno e
  finisce nell'associazione giusta, senza i dati dell'altra.
  - Percorsi:
    - il login dell'organizzatore e del responsabile, ciascuno sulla sua
      pagina;
    - il solo cookie remember;
    - la password dimenticata, il reset e il login;
    - il join;
    - la registrazione di un'associazione nuova.
  - Il link magico:
    - da un dispositivo nuovo;
    - il link vecchio di un account, rifiutato;
    - un link di B su un dispositivo entrato in A: chiede, poi passa a B;
    - il link vecchio di un account di B su un dispositivo di A: resta
      rifiutato, anche con lo scambio.
  - Il recupero, da un dispositivo nuovo e da uno entrato in A: ognuno ha
    la risposta della sua associazione.
    - Una responsabile invitata di B, con la stessa email di una
      volontaria di A, ha la richiesta segnalata. La volontaria ha il link.
    - Il responsabile di B con la password ha l'avviso di usarla.

*Codice*
- **Gli 8 modelli del core** usano `BelongsToTenant`.
- **`TenantContext::within()`**, nuovo.
- **`Person`:** `ownRows()` legge e scrive le righe della persona nella sua
  associazione. La usano `getsMagicLinks()` e `anonymize()`.
- **I comandi:**
  - `deploy:allowed`, `departments:backfill` e
    `people:managers-without-email` in `bypass`;
  - `shifts:send-reminders` legge in `bypass` e manda ogni promemoria
    `within` l'associazione dell'iscrizione;
  - `people:anonymize-trashed` non cambia: lo fa `Person::anonymize()`.
- **I controller:**
  - via i filtri e i `tenant_id` presi dalla persona: l'elenco degli
    eventi, il calendario, `/me`, la creazione di un evento e
    l'iscrizione di un volontario;
  - via `authorizeTenant` sugli eventi: 5 in `EventController`, 1 in
    `AreaController`. Resta sulle persone (4 in `PersonController`).
- **Le regole:** `TenantRule::exists` su events, areas e sub_areas, in
  telemetria, prodotti, forniture, casse e turni.
- **Le Policy:**
  - `AreaPolicy`, `ShiftPolicy` e `ShiftSignupPolicy` usano `changeInArea`
    e `organizer`;
  - `signUp` permette a chiunque trovi il turno;
  - `worksIn` non confronta più l'associazione dell'evento.
- **`DEPLOY.md`:** la nota su tinker vale ora per tutti i record, con
  `bypass` e `within`, e l'elenco dei comandi che già lo fanno.

*Test nuovi*
- **`TenantScopeTest`** (19), rossi sul codice di prima tranne uno:
  - per gli 8 modelli del core, senza contesto la query fallisce, e con
    il contesto vede A, B o tutte;
  - l'elenco dei modelli con lo scope e di quelli senza;
  - le relazioni del core: gli eventi di un'associazione, i ruoli di una
    persona (la persona non ha lo scope, i ruoli sì), un `whereHas`, un
    join, un eager loading. Senza contesto falliscono;
  - le identità e le credenziali si leggono senza contesto, e vedono tutte
    le associazioni. Questo test è verde anche prima.
- **`ShiftPoliciesTest::test_another_associations_records_are_not_found`**
  (1): evento, area, sotto-reparto, ruolo, turno e iscrizioni non si
  trovano nel contesto dell'estraneo, sì in quello dell'organizzatrice.
- **`CrossTenantByDesignTest::test_each_reminder_is_queued_in_the_association_of_its_signup`**
  (1): i promemoria di A e di B vanno in coda ognuno con la sua
  associazione, non in `bypass`. Il worker li manda, ognuno con i dati
  suoi.
- **`TenantContextTest::test_within_works_in_one_association_and_brings_the_state_back`**
  (1): `within` dentro `bypass`, dentro un'altra associazione, e con
  un'eccezione.

*Test cambiati*
- **`TenantScopeTest`:** i test del 10.2 su update di massa, creazione,
  altra associazione e regola `exists` hanno anche un caso del core: un
  turno, un evento, un'area di B, la regola su events. Prima di tutto
  crea un reparto per associazione: `TwoTenants` non ne ha.
- **`ShiftPoliciesTest`:** tolte 3 righe dell'estraneo, che ora non
  arrivano alla Policy: modifica e cancellazione dell'area, iscrizione al
  turno. Le altre righe dell'estraneo restano: le nega il suo `Access`,
  che non ha aree di questa associazione.
- **`AccessIsDecidedByPoliciesTest`:** la lista dei controlli fuori dalle
  Policy perde i 6 `authorizeTenant` degli eventi. Si accorcia, come dice
  la lista.

*Verifiche (in locale)*
- **Mutazioni:** 22, 21 uccise.
  - Lo scope tolto da uno degli 8 modelli, uno alla volta. Lo uccidono:
    - il test «non si trovano» (Event, Area, SubArea, PersonRole);
    - `EventsReadOncePerRequestTest` (Shift) e `AccessMatrixTest`
      (ShiftSignup);
    - `TenantScopeTest` (Phase e Department). Nessuna rotta li espone da
      soli: li uccidono i casi del provider, anche senza il test
      dell'elenco.
  - `within`: che non entra, che tiene il `bypass`, che non ripristina.
  - `Person` che legge i ruoli o anonimizza nel contesto del dispositivo.
  - I comandi senza `bypass` (4), i promemoria in coda in `bypass`.
  - Le regole su events in telemetria.
  - `Access` e `CurrentEvent` senza il filtro esplicito: le uccide
    `AccessTest`.
  - **Sopravvive** la regola sul sotto-reparto di un turno senza
    associazione. È equivalente: filtra già per l'area della rotta, che lo
    scope ha già vincolato.
- **Sul codice di prima** (l'app del 10.2, i test nuovi):
  - 1867 test, 25 rossi: i 21 nuovi, i 3 test cambiati di
    `TenantScopeTest` e la lista di `AccessIsDecidedByPoliciesTest`;
  - i 10 test da ospite e quello sulle identità sono verdi.
- **Nel browser** (database di QA con una seconda associazione, completa
  di sotto-reparto, turno, volontaria, iscrizione e responsabile
  invitata):
  - il giro del 9.4 dà gli stessi 247 valori;
  - l'organizzatrice della prima associazione, con la sessione e poi con
    il solo cookie remember:
    - non vede niente dell'altra in eventi, calendario, `/me` e dashboard;
    - riceve 404 su 19 rotte con i record dell'altra: evento, area,
      sotto-reparto, turni, iscrizioni;
  - da ospite:
    - il link della responsabile invitata è rifiutato come «account», da
      un dispositivo nuovo e da quello dell'organizzatrice;
    - il link della volontaria chiede, poi apre il suo `/me`, con i suoi
      dati e nessuno della prima associazione;
    - il recupero della responsabile invitata la segnala e non crea
      link;
  - i record dell'altra associazione restano com'erano;
  - il codice di prima dà gli stessi 54 valori. I log non hanno 500.
- **Da console**, sul database di QA:
  - `deploy:allowed`, `departments:backfill --dry-run`,
    `people:managers-without-email`, `people:anonymize-trashed --dry-run`,
    `shifts:send-reminders` e `attachments:orphans` girano;
  - in tinker `Event::query()->count()` fallisce senza contesto, `within`
    e `bypass` leggono.
- **Le suite:** SQLite e PostgreSQL 1867 test, concorrenza 15, frontend
  205. Pint, ESLint e Prettier puliti; il frontend non cambia.
- **In CI**, sul commit `12139cb` (annotato dal 12, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1867 test e i 15 di
  concorrenza; `:12139cb…` è su GHCR.

*Completato quando*
- **Come il 10.2:**
  - la matrice cross-tenant e l'isolamento degli elenchi sono verdi:
    `CrossTenantMatrixTest`, `ListingIsolationTest`, `AccessMatrixTest`,
    `ModuleAccessMatrixTest` e il test «non si trovano» di
    `ShiftPoliciesTest`;
  - senza contesto una query fallisce in modo chiuso, per gli 8 modelli
    del core: `TenantScopeTest::test_without_a_context_a_query_fails_closed`.
- **Tutti i percorsi da ospite:** login, remember, reset, join, link
  magico, recupero e registrazione: `GuestPathsTest`.
- **L'abbinamento e `/pos` non si applicano:** l'11.1 non è fatto.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - Non ci sono migrazioni.
  - **Il blocco 10 è completo e va in produzione intero** (§8): 10.1, 10.2
    e 10.3 entro il 15 aprile, oppure da ottobre 2027.
  - **Svuota la coda prima del deploy, se il 10.1 non è già in
    produzione.** Un job senza contesto ora fallisce: quasi ogni notifica
    legge un turno, un'area o un evento.
  - **La manutenzione da console** sui record va fatta dentro `bypass`, o
    `within` per un'associazione: lo dice `DEPLOY.md`.
  - **La Row Level Security** (step 19, §9) resta per dopo.

*Deviazioni dal piano*
1. **Anche PasswordToken e RegistrationInvite restano senza scope.** Il
   piano nominava Person, MagicLink e DeviceToken.
   - PasswordToken è una credenziale, come MagicLink.
   - RegistrationInvite fonda un'associazione che non esiste ancora.
   - Un test elenca i modelli con `tenant_id` e quali hanno lo scope.
2. **`TenantContext::within()`, nuovo.** Il piano non lo prevedeva. Serve
   dove si trova una persona da un token o da un contatto: il link magico
   e il recupero. Serve anche ai promemoria, che finiscono in coda
   ognuno nella sua associazione.
   - Lo uso dentro `Person`, per le sue righe, e non nei controller: così
     vale ovunque si chieda di una persona.
   - Senza, il recupero e il link magico da un dispositivo nuovo davano
     500. Da un dispositivo di un'altra associazione, il link vecchio di
     un account si apriva con lo scambio, perché i suoi ruoli non si
     vedevano. Lo provano i test da ospite e le mutazioni su `Person`.
3. **Gli altri percorsi da ospite non cambiano:** login, remember, reset,
   join e registrazione. Prima del login leggono solo record senza scope,
   e il login imposta il contesto.
4. **`Access`, `CurrentEvent` e `Person` tengono il filtro esplicito.**
   Descrivono l'attore, e valgono in qualunque contesto: una Policy
   chiesta in un job o da un test. Tolgo solo i filtri e i `tenant_id`
   presi dalla persona che chiede, nei controller.
   - Le mutazioni su `Access` e `CurrentEvent` mostrano che quei filtri
     servono ancora.
5. **Le Policy:** tolgo i controlli dell'associazione rimasti, come il
   10.2 per i moduli, e anche quello di `worksIn`. In `ShiftPoliciesTest`
   tolgo solo le 3 righe che cambiano esito. Le altre righe
   dell'estraneo restano vere.
6. **La strategia per factory e `TestCase` c'era già dal 10.2.**
   - Le factory non chiedono altro: girano nel codice del test, in
     `bypass`. Questo copre anche il «Da sapere per il 10.3» di
     `TwoTenants` (0.2).
   - Il seeder crea solo un'associazione e una persona.
   - Il punto aperto del 10.2 su `Artisan::call()` in
     `RegistrationInviteTest` è chiuso: il comando legge solo persone e
     inviti.
7. **`TenantRule` anche su areas e sub_areas.** Lì le regole filtravano
   già per evento o per area, vincolati dallo scope. È una difesa in più,
   per coerenza, e la mutazione sopravvissuta lo mostra.
8. **Il log della telemetria** prende l'associazione dal report, non
   dalla persona.

**Il piano originale**

- *Cosa:*
  - scope su Event, Phase, Area, SubArea, Shift, ShiftSignup, PersonRole e
    Department;
  - **non** su Person, MagicLink e, se 11.1 è fatto, DeviceToken: sono
    identità o credenziali, si risolvono prima che esista un contesto e
    restano filtrati in modo esplicito;
  - strategia per factory e `TestCase`.
- *Test:* come il 10.2, più tutti i percorsi da ospite (login, remember,
  reset, join, magic link, recupero) e, se 11.1 è fatto, l'abbinamento e una
  richiesta `/pos` senza contesto iniziale.

**Condizione per riaprire la registrazione:** quella dello step 24 (§9).

### 11 — Accesso per dispositivo e modalità postazione (ADR-008 8b, ADR-013 B)

> D30 si è chiusa con "account dedicato nel 2027": questo blocco passa in
> traccia C.

Dipende da: 9.1, 4.1, 4.4, 3.2 (e 10.1 se è stato fatto) · Decisione:
D23, D29, D30 · Stima complessiva: 4-5 giorni

**11.1 — Abbinamento e token** · Stima: 1,5 giorni
- *Cosa:*
  - tabella `device_tokens` (hash, tenant, evento, cassa oppure area e
    sotto-reparto, `revoked_at`, `last_seen_at`);
  - link o QR di abbinamento generato da organizzatore o responsabile;
  - l'abbinamento chiude la sessione personale presente sul tablet;
  - middleware proprio sulle rotte `/pos/*`, che non autentica mai una
    persona; se 10.1 è in produzione, imposta il `TenantContext` dal token;
  - `EnsureModuleEnabled` e la risoluzione dell'evento leggono l'attore da
    `Access`: sulle rotte `/pos` l'evento è quello del token;
    `HandleInertiaRequests` condivide evento e cassa del dispositivo;
  - throttle sull'abbinamento.
- *Test:*
  - un token revocato viene rifiutato;
  - un token non apre `/me`, `/manage` né `/people`;
  - un token di un altro tenant risponde 404;
  - un token su un evento con `orders` spento risponde 404.

**11.2 — Postazione cassa** · Stima: 1,5 giorni
- *Cosa:*
  - layout a schermo pieno sotto `/pos`;
  - `RegisterOrder` con l'attore dispositivo;
  - `orders.device_id`;
  - `order_payment_changes.device_id` nullable, con FK verso `device_tokens`;
  - `POST /telemetry/pos` accetta anche l'attore dispositivo, e i dati finiscono
    nello stesso export di 3.2;
  - sessione non legata ai 120 minuti di inattività.
- *Test:*
  - vendita da dispositivo: `created_by` null e `device_id` valorizzato;
  - l'idempotenza vale anche qui;
  - un cambio di pagamento fatto dal dispositivo registra `device_id`;
  - un errore registrato da una postazione `/pos` arriva all'endpoint;
  - una richiesta del dispositivo dopo `travel(3)->hours()` senza attività è
    ancora accettata.

**11.3 — Postazione cucina** · Stima: 1 giorno
- *Cosa:* schermo cucina sotto `/pos` per area o sotto-reparto, che riusa
  l'indicatore "ultimo aggiornamento" di 3.2.
- *Test:* l'ambito del token limita le righe visibili.

*Completato quando* (per il blocco): la prova generale 4.5 è superata in
modalità dispositivo. Altrimenti vale il ripiego D30, e 4.5 si fa con
l'account dedicato.

### 12 — Classe base delle notifiche e ripiego manuale (ADR-009 B) ✔ fatto (14/12/2026)

Dipende da: 0.7, 3.3, 1.6, 1.7 · Stima: 2 giorni

**Esito.**
- **Le 10 notifiche hanno una classe base, `FiesteNotification`.** Sta in
  `app/Notifications/Base/` e tiene le parti comuni:
  - i canali: la preferenza, poi il push se c'è, poi la mail se c'è;
  - le date: il giorno e le ore in italiano, scritti una volta sola;
  - la destinazione del push, che ogni notifica dichiara;
  - il saluto e la firma della mail.
  - Le notifiche dicono le stesse cose di prima: `ChannelsTest` e
    `RenderingTest` non cambiano.
  - Solo le due risposte a un recupero tengono il loro `via()`: vanno
    sempre e solo per mail, all'indirizzo con cui è arrivata la richiesta.
- **Chi non ha un canale finisce nella lista «Da avvisare».** Vale per le
  tre notifiche che chiedono di fare qualcosa: il promemoria, la conferma
  e il turno annullato.
  - Prima si perdevano: la conferma e l'annullamento non partivano, e il
    promemoria saltava chi non aveva email né push.
  - La voce dice quello che avrebbe detto la mail, con le note del turno
    nel promemoria.
  - Una voce per iscrizione e tipo. Se la stessa cosa va detta di nuovo,
    la voce si riapre, anche se era fatta.
  - La voce resta finché il turno non comincia. Esce prima se è fatta, o
    se la persona non è più assegnata.
- **La lista sta in Gestione turni, sopra i turni.**
  - L'organizzatrice vede le aree dell'edizione corrente, il responsabile
    le sue.
  - Ogni voce ha il nome, il tipo, l'area e il messaggio.
  - «Scrivi su WhatsApp» apre la chat con il messaggio già pronto. Senza
    telefono la voce dice di avvisare di persona.
  - «Fatto» toglie la voce.
- **La riga della portata (3.3) rimanda alla lista**, in dashboard.
- **I link WhatsApp aggiungono il prefisso `39`** ai numeri senza prefisso
  internazionale. Vale anche per i 4 link `wa.me` che c'erano già: un
  «333…» finiva in Francia, al `+33`.
- **Chi viene cancellato esce anche dalla lista.**
- **L'informativa e il registro dei trattamenti** citano WhatsApp: riceve
  il numero e il testo quando un referente scrive dal suo telefono.
- **La QA nel browser ha trovato un errore mio, corretto prima del
  commit.** In Volontari e nell'invito di un account il dialogo del link
  non si apriva più: il `computed` della pagina si chiamava come l'helper
  e lo nascondeva. Ora c'è un test per ognuno dei 4 link `wa.me`.
- **Test:**
  - 54 nuovi, 23 del backend e 31 del frontend: 50 rossi sul codice di
    prima, 4 verdi prima e dopo;
  - 19 righe nuove nelle matrici e negli inventari, per la rotta, il
    modello e la tabella nuovi;
  - le suite: SQLite e PostgreSQL 1909, concorrenza 15, frontend 236.

*Codice*
- **`FiesteNotification`**, nuova: `via()`, `day()` e `when()`,
  `push()`, `mail()`, `destination()` astratta e `manualNotice()`, che
  di base non dà nessuna voce.
- **Le 10 notifiche** la estendono:
  - `NewShiftsAvailable` e `SeatFreed` dichiarano la preferenza;
  - `ShiftReminder`, `AssignmentConfirmed` e `ShiftCancelled` danno la
    loro voce;
  - il costruttore di `ShiftCancelled` riceve anche l'area e l'inizio del
    turno, che dopo la cancellazione non c'è più.
- **`ManualNotice`**, nuovo, con la tabella `manual_notices` e l'enum
  `ManualNoticeKind`:
  - ha lo scope dell'associazione;
  - `keep()` crea la voce, o riapre quella della stessa iscrizione e
    tipo;
  - `toTell()` dà le voci da fare nelle aree date.
- **`Person::notify()`** prende la voce quando la notifica non ha canali,
  e altrimenti la manda. `anonymize()` cancella le voci della persona.
- **Il comando dei promemoria** non filtra più chi ha un canale: chi non
  ne ha va nella lista. Il conteggio che stampa comprende anche questi.
- **`ManualNoticePolicy`** (`update`: chi può cambiare l'area) e la rotta
  `POST me/notices/{notice}/done`, con il suo controller.
- **Gestione turni** passa le voci alla pagina, con il nome, il telefono,
  l'area e il messaggio.
- **Il frontend:**
  - `lib/whatsapp.ts`, nuovo: il numero per WhatsApp e il link;
  - `ManualNoticeList.vue`, nuovo, nella pagina di Gestione turni;
  - `AreaShiftBoard`, `People/Index`, `AccountInviteDialog` e
    `PersonContact` usano l'helper;
  - `NotificationReach` rimanda alla lista.
- **La documentazione:** l'informativa, il registro dei trattamenti, lo
  schema del core e la nota su D10 in `dominio-e-decisioni.md`.

*Test nuovi*
- **`ManualNoticesTest`** (20):
  - la conferma, dalla moderazione e dall'assegnazione sul momento;
  - il turno annullato: la voce prende il posto della conferma ancora da
    fare;
  - il promemoria, una volta sola, con le note del turno;
  - con la mail o il push la notifica parte, e la lista resta vuota;
  - delle 10 notifiche, solo le 3 che chiedono di fare qualcosa danno una
    voce;
  - la voce detta di nuovo si riapre;
  - Gestione turni: chi vede quali voci, senza le fatte, quelle di turni
    cominciati e le conferme di chi non è più assegnato; la forma della
    riga;
  - «Fatto» toglie la voce;
  - la cancellazione della persona toglie le sue voci.
- **`BaseNotificationTest`** (3): ogni notifica estende la base; solo le
  risposte al recupero scelgono i canali da sé; nessuna notifica formatta
  una data per conto suo.
- **Vitest** (31):
  - `whatsapp.test.ts` (16): il prefisso, lo `00`, il `+`, i numeri
    stranieri, il testo, la chat senza numero;
  - `ManualNoticeList.test.ts` (5): la voce, il link, la voce senza
    telefono, «Fatto», la lista vuota;
  - `PersonContact.test.ts` (4): i link del contatto, WhatsApp con il
    prefisso;
  - `AccountInviteDialog.test.ts` (2): l'invito su WhatsApp, con e senza
    telefono;
  - `Shifts.test.ts` (2): la lista sopra i turni, il link d'accesso su
    WhatsApp;
  - `People/Index.test.ts` (1): il link d'accesso su WhatsApp;
  - `NotificationReach.test.ts` (1): la riga rimanda alla lista.

*Test cambiati*
- **`ShiftReminderTest::test_a_volunteer_with_no_channel_is_not_reminded`**
  diventa `…_is_reminded_by_hand`: non parte niente, il promemoria è
  segnato e la lista ha la sua voce. Il test dice com'era.
- **`QueuedNotificationsTest`:** `ShiftCancelled` si costruisce con `of()`.
- **Gli inventari** crescono di un elemento, come chiedono:
  - `TenantScopeTest`: `ManualNotice` ha lo scope;
  - `AccessIsDecidedByPoliciesTest`: `ManualNotice` ha la sua Policy;
  - `CrossTenantMatrixTest`: la rotta nuova (45) e la tabella nella
    fotografia dei dati;
  - `TimezoneConventionTest`: `manual_notices.until` è un'ora locale.
- **Le fixture** `TwoTenants` e `AccessFixture` hanno una voce, e
  `AccessMatrixTest` la rotta «Fatto»: la può usare chi cambia l'area.

*Verifiche (in locale)*
- **Mutazioni:** 41, tutte uccise.
  - La base: la preferenza, il push, la mail, le ore, il saluto, la firma
    e la destinazione del push. Le uccidono `ChannelsTest`,
    `RenderingTest` e i test che già mandavano notifiche.
  - `Person::notify()` che manda sempre, o che mette in lista anche con un
    canale; `anonymize()` che tiene le voci.
  - Le 3 notifiche senza voce, il promemoria senza le note, la conferma
    segnata come promemoria.
  - La voce senza iscrizione; `keep()` che crea sempre, o che non riapre;
    la lista con le voci fatte, con i turni cominciati, con chi non è più
    assegnato, con tutte le aree; `ManualNotice` senza scope.
  - «Fatto» senza Policy, o che non fa niente; la Policy che lascia
    passare tutti.
  - Il comando che salta chi non ha canali.
  - Il frontend: il prefisso (5 varianti), la lista (saluto, «Fatto»,
    lista vuota, tipo), la pagina senza lista, la riga senza link,
    `PersonContact` senza il `39`.
  - A mano, dopo la QA: l'helper nascosto in Volontari e nell'invito, e il
    link d'accesso di Gestione turni senza helper.
- **Sul codice di prima** (l'app del 10.3, i test nuovi):
  - le fixture nuove creano una voce, che il codice di prima non conosce:
    il backend gira con le fixture del 10.3;
  - 1909 test, 48 rossi:
    - i 23 nuovi;
    - il test invertito del promemoria;
    - 24 tra righe e liste degli inventari: `AccessMatrixTest` 12,
      `CrossTenantMatrixTest` 6, `TenantScopeTest` 3, e uno ciascuno per
      `TenantIdOnCreateTest`, `AccessIsDecidedByPoliciesTest` e
      `TimezoneConventionTest`;
  - `ChannelsTest` e `RenderingTest` sono verdi prima e dopo;
  - il frontend ha 27 rossi dei 31 nuovi. I 4 verdi sono i contatti senza
    telefono, o con il prefisso, e l'invito senza telefono.
- **Nel browser** (database di QA del 10.2, migrato, da telefono):
  - l'organizzatrice mette sul momento due persone senza email, Ugo in
    Cucina («333 1234567») e Bea al Bar («+39 345…»): ci sono due voci
    «Conferma»;
  - l'organizzatrice le vede tutte e due, il responsabile di Cucina solo
    quella di Ugo. Se segna fatta quella del Bar, riceve 404;
  - il promemoria di un turno di domani, per una volontaria con il solo
    telefono, dà una voce con le note. Il secondo giro del comando non la
    ripete;
  - annullare il turno di Bea mette «Turno annullato» al posto della
    conferma;
  - i link WhatsApp hanno il `39`, il saluto e il messaggio. Un numero con
    il `+` resta com'è;
  - «Fatto» toglie la voce senza ricaricare la pagina;
  - la riga della portata, in dashboard, rimanda a Gestione turni;
  - in Volontari il link d'accesso di Ugo va a `wa.me/39333…`;
  - sul codice di prima non c'è la lista, il promemoria salta la
    volontaria, la riga non ha il link e il link di Volontari va a
    `wa.me/333…`, cioè al `+33`;
  - il giro del 9.4 dà gli stessi 247 valori. I log non hanno 500.
- **Le suite:** SQLite e PostgreSQL 1909 test, concorrenza 15, frontend
  236. Pint, ESLint e Prettier puliti.
- **In CI**, sul commit `cfd7682` (annotato dal 13, dopo il run), sono
  verdi tutti e 6 i job. Il job PostgreSQL ha passato 1909 test e i 15 di
  concorrenza; `:cfd7682…` è su GHCR.

*Completato quando*
- **`ChannelsTest` e `RenderingTest` invariati**: i file non cambiano, e
  sono verdi.
- **Un test sulla lista:** `ManualNoticesTest`.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - **La migrazione `manual_notices`** aggiunge una tabella: si può fare
    prima del deploy.
  - **Il deploy.** Il blocco 12 è uno step solo, quindi è completo (§8):
    entro il 15 aprile, oppure da ottobre 2027.
  - **Rileggi l'informativa e il registro:** citano WhatsApp tra chi vede
    i dati.

*Deviazioni dal piano*
1. **Il posto liberato non va nella lista.** L'ADR lo nominava. Ma
   `SeatFreed` e `NewShiftsAvailable` sono annunci a molti, che chiunque
   può prendere: in lista diventerebbero tante voci per un solo posto, e
   l'ADR chiede una lista breve. Vanno nella lista le 3 notifiche che
   chiedono un'azione a una persona sola.
2. **Le notifiche ai referenti non vanno nella lista.** La disponibilità
   e la richiesta di sostituzione arrivano a chi gestisce la lista: lo
   trovano già in Gestione turni.
3. **Il turno annullato va nella lista.** L'ADR viene prima dell'1.7, che
   ha aggiunto la notifica. Dice a una persona di non venire: è un'azione.
4. **La classe base sta in `app/Notifications/Base/`.** `ChannelsTest`
   elenca le notifiche per file, e non deve contare la base.
5. **Le risposte al recupero tengono il loro `via()`.** Rispondono a chi ha
   scritto la sua email nel modulo, e solo lì: la base aggiungerebbe il
   push.
6. **La lista nasce in `Person::notify()`, non in `via()`.** `via()` resta
   una domanda senza effetti, e `ChannelsTest` non cambia. Vale per ogni
   strada da cui parte una notifica: la moderazione, l'assegnazione,
   l'annullamento, il comando.
7. **La lista sta in Gestione turni, non in dashboard.** È la pagina
   dell'organizzatrice e del responsabile, con la stessa regola dei
   contatti: chi gestisce l'area vede il telefono.
8. **L'helper del `39` vale anche per i link `wa.me` che c'erano.** Il
   piano parlava solo della lista, ma quei link sbagliavano paese.
9. **Il comando dei promemoria include chi non ha canali.** Prima lo
   saltava, e non segnava `reminded_at`. Il test che lo diceva è
   invertito.
10. **`ShiftCancelled` riceve l'area e l'inizio del turno.** La voce ne ha
    bisogno, e il turno è già cancellato quando la notifica parte.
11. **La riga della portata (3.3) rimanda alla lista.** Prima diceva solo
    di avvisare a mano.
12. **La documentazione:** l'informativa, il registro, lo schema e D10.

**Il piano originale**

- *Cosa:*
  - `FiesteNotification` con `via()`, formato delle date e URL comuni;
  - lista "da avvisare" per chi non ha canali, con un link `wa.me`
    precompilato (prefisso `+39` aggiunto in modo euristico finché non
    arriva la normalizzazione dei telefoni).
- *Test:* `ChannelsTest` e `RenderingTest` invariati; un test sulla lista.

### 13 — Igiene del frontend (ADR-013) ✔ fatto (16/12/2026)

Dipende da: 0.12 · Stima: 2 giorni

**Esito.**
- **`vue-tsc --noEmit` passa e blocca la pubblicazione.**
  - È lo script `npm run typecheck`, un passo del job `quality`: se
    fallisce, `publish` non parte. `ReleaseGateTest` controlla il passo e
    lo script.
  - Prima non partiva nemmeno: il `tsconfig` citava due librerie di tipi
    che non esistono (`vue/tsx` e `./resources/js/types`).
  - Con il `tsconfig` corretto, gli errori erano 96:
    - 47 dal `route()` globale, dichiarato a mano senza il parametro
      singolo (`route('events.show', id)`). Ora ha il tipo di Ziggy;
    - 15 da `SharedData`, che non era compatibile con le props di Inertia.
      Ora le estende;
    - 15 dalle fixture dei test frontend: gli stati delle comande (10),
      le righe del roster senza `contactHidden` (4), il motivo di
      `LinkInvalid` (1);
    - 19 in 12 file: props senza default, `useSlots` senza tipo,
      `tabindex` scritto come testo, il metodo di `TextLink`, `Input` che
      non accettava `null`, `$page` nel template, la dichiarazione di
      `import.meta.env`. 4 erano in 2 componenti morti dello starter.
  - L'omonimia trovata dalla QA del 12 (un helper e una variabile con lo
    stesso nome) ora è un errore di `vue-tsc`.
- **`SharedData` descrive le props che il server manda.** Via `quote` e
  `ziggy`, che non arrivano; `auth.user` può essere `null` (l'ospite). Un
  test di `SharedPropsTest` congela le chiavi condivise.
- **I residui dello starter kit sono tolti.**
  - 7 componenti e layout mai importati, e 3 gruppi di componenti `ui` mai
    usati (card, collapsible, navigation-menu): 27 file.
  - In `Comande.vue`, un `paused` che niente metteva mai a `true`.
  - La citazione `Inspiring`, calcolata a ogni richiesta, e il comando
    `inspire`. `share()` non chiama più due volte `parent::share()`.
  - `composer.json` ha il nome, la descrizione e le parole chiave del
    progetto. Via il plugin di Pest (non installato) e Laravel Sail (mai
    usato).
  - Via i test d'esempio: `tests/Pest.php` e `tests/Unit/ExampleTest.php`,
    un `assertTrue(true)`.
  - `package.json`:
    - via 4 dipendenze mai importate: `lucide`, `ziggy-js` da npm (Ziggy
      arriva da `vendor/`), `@types/ziggy-js`, `@tailwindcss/forms`;
    - via i 3 binari nativi opzionali di Tailwind 4 e di un vecchio rollup,
      e lo script `build:ssr`, che non ha un entry;
    - il lock perde 11 pacchetti. Nessuna versione cambia, e i binari di
      rollup per glibc e per musl (l'immagine) restano.
  - `.env.docker.example` diceva `APP_NAME=Sagra`: ora è Fieste, come il
    resto.
- **Inertia è `^2.0`**, non più `^2.0.0-beta.3`. Il lock resta su 2.0.3.
- **Il framework parla italiano.**
  - `APP_LOCALE=it` è in `config/app.php` (come default), `.env.example`,
    `.env.docker.example` e `phpunit.xml`. Il fallback resta `en`, il faker
    `en_US`.
  - `lang/it/` ha i 4 file del framework (auth, pagination, passwords,
    validation), con tutte le chiavi. In più, i nomi dei campi dei moduli:
    «Il campo nome è obbligatorio.», non «The name field is required.».
  - `lang/it.json` ha le frasi senza chiave che una persona può leggere:
    - le email di cambio password e di verifica dell'indirizzo;
    - il layout delle email: saluto, firma, la riga sotto il pulsante e il
      piè di pagina;
    - le pagine d'errore;
    - la risposta alla richiesta del link per la password.
  - `<html lang>` segue il locale: ora è `it`, e gli screen reader leggono
    in italiano.
- **Le pagine dello starter sono in italiano.**
  - Accesso, registrazione, password dimenticata, nuova password, conferma
    della password e verifica dell'email avevano ancora i testi inglesi.
  - Lo stesso per le etichette per screen reader dei componenti `ui`:
    «Close», «Toggle Sidebar», «More», «breadcrumb».
- **Nessuna i18n del frontend**, come dice l'ADR: i testi restano nei
  componenti.

*Verifiche (in locale)*
- **Prima del cambio:** `ModeratedSignupList.test.ts`, 6 test.
  - Coprono le azioni e i nomi di rotta: conferma e rifiuto, rimozione con
    la domanda, posto liberato, assegnazione dall'elenco e di una persona
    nuova, sola lettura.
  - Sono verdi prima e dopo: il componente non cambia.
- **Mutazioni:** 20, 19 uccise e 1 equivalente.
  - `vue-tsc`: l'omonimia del 12, `route()` senza il parametro singolo,
    `SharedData` senza le props di Inertia.
  - La CI: il passo tolto, il passo con `continue-on-error`, lo script che
    non fallisce mai (`|| true`).
  - Le props condivise: `quote` che torna, una chiave di `flash` in meno.
  - La lingua:
    - `phpunit.xml` in inglese;
    - una chiave in meno in ognuno dei 4 file;
    - il nome italiano del campo `name`;
    - 3 frasi di `it.json`: la firma, la pagina 404, la riga sotto il
      pulsante.
  - `ModeratedSignupList`: il `put` che diventa `post`, la rimozione senza
    la domanda.
  - L'equivalente: togliere il nome italiano di `email`, che si chiama
    uguale.
- **Sul codice di prima** (`cfd7682`, i test nuovi):
  - backend: dei 41 test dei 3 file toccati, i 13 nuovi sono rossi (gli 11
    di `LocaleTest`, quello delle chiavi di `SharedPropsTest`, quello della
    CI di `ReleaseGateTest`). Gli altri 28 sono verdi;
  - `vue-tsc` non parte: 2 errori di configurazione;
  - `ModeratedSignupList.test.ts` è verde: è il test di prima del cambio.
- **Nel browser** (database di QA del 10.2, migrato, da telefono). Il
  codice di prima gira con il suo bundle:
  - accesso e password dimenticata sono in italiano. Prima erano in
    inglese;
  - con la password sbagliata compare «Email o password non corrette.».
    Prima: «These credentials do not match our records.»;
  - con i campi vuoti, senza i controlli del browser, compare «Il campo
    email è obbligatorio.». Nel profilo compare «Il campo nome è
    obbligatorio.». Prima erano in inglese;
  - la risposta alla richiesta del link e l'email sono in italiano, senza
    una frase inglese. L'email ha l'oggetto «Cambio della password», il
    saluto, il pulsante, la scadenza, la firma, la riga sotto il pulsante e
    il piè di pagina. Prima era tutta in inglese;
  - la pagina 404 dice «Pagina non trovata». Prima: «Not Found»;
  - la pagina ha `lang="it"`. Il pulsante del menu e la chiusura dei
    dialoghi si leggono «Mostra o nascondi il menu» e «Chiudi»;
  - 14 pagine dell'organizzatrice danno lo stesso stato e gli stessi titoli
    prima e dopo. Sono dashboard, eventi, volontari, turni, aree, cassa,
    comande, forniture, area personale e le 4 impostazioni. Nessun 500,
    nessun errore JavaScript;
  - il giro del 9.4 dà gli stessi 247 valori.
- **Le suite:**
  - SQLite e PostgreSQL 1921 test, concorrenza 15, frontend 242;
  - `vue-tsc` 0 errori, `npm run build` passa;
  - Pint, ESLint e Prettier puliti.
- **In CI**, sul commit `96a5f60` (annotato dopo il run), sono verdi tutti e
  6 i job, compreso il passo «Type check». Il job PostgreSQL ha passato
  1921 test e i 15 di concorrenza; `:96a5f60…` è su GHCR.

*Completato quando*
- **`vue-tsc` passa:** in locale con 0 errori, e in CI nel passo «Type
  check» del job `quality`, che `publish` aspetta.
- **Il test di prima del cambio**, `ModeratedSignupList.test.ts`, è verde
  prima e dopo.
- La suite è verde in locale e in CI.
- **Da fare (maintainer):**
  - **`APP_LOCALE` in produzione.** Se il `.env` del server dice
    `APP_LOCALE=en`, copiato dal vecchio `.env.example`, va messo a `it` o
    tolto. Lo dice anche `DEPLOY.md`.
  - **Il deploy.** Non ci sono migrazioni. Il blocco 13 è uno step solo,
    quindi è completo (§8): entro il 15 aprile, oppure da ottobre 2027.

*Deviazioni dal piano*
1. **Gli errori erano 96, non circa 80.** `vue-tsc` non partiva, quindi la
   stima non poteva contarli. 47 venivano da una sola dichiarazione.
2. **Le chiamate a `route()` non cambiano.** Il tipo corretto sta nella
   dichiarazione globale, quindi `ModeratedSignupList` e il suo test
   restano come sono.
3. **Il controllo dei tipi sta nel job `quality`, non in `frontend`.**
   `vue-tsc` legge i tipi di Ziggy da `vendor/`, e solo `quality` lo
   installa.
4. **`SharedData` e `auth.user`:** l'ADR chiedeva un tipo che descriva
   davvero le props. Il tipo ora segue il server, e un test ne congela le
   chiavi.
5. **Più residui di quelli che l'ADR elencava:**
   - le pagine di accesso in inglese e le etichette per screen reader;
   - le dipendenze npm mai usate e i binari nativi di Tailwind 4;
   - Laravel Sail, il plugin di Pest, i test d'esempio e `build:ssr`;
   - `APP_NAME=Sagra`.
6. **`symfony/yaml` diventa una dipendenza di sviluppo esplicita**, e passa
   da 8.1.0 a 8.1.14. Arrivava con Sail: senza, `ReleaseGateTest` non
   parte.
7. **Restano le migrazioni dello starter** (`users`, `cache`, `jobs`): sono
   già applicate, e `sessions`, `cache` e `jobs` servono.
8. **La descrizione del manifest resta.** È già in italiano, e non viene
   dallo starter.
9. **Nessun test frontend sui testi delle pagine di accesso.** Un test che
   cerca frasi inglesi sarebbe fragile; li ha controllati la QA.
10. **Fuori dallo step, poi fatto a parte (16-17/12/2026):** l'aggiornamento
    delle dipendenze, nei tre commit dopo questo.
    - **Prima:** `composer audit` trovava 141 avvisi in 15 pacchetti PHP,
      alcuni critici (`laravel/framework`, `spomky-labs/pki-framework` del
      web push). `npm audit` ne trovava 34: 6 critici e 17 alti.
    - **Dentro i vincoli** di `composer.json` e `package.json`, senza major
      nuove delle librerie che l'app usa:
      - PHP: `laravel/framework` 12.62 → 12.77, Symfony 7.4.13 → 7.4.27
        (i componenti già alla 8 passano dalla 8.1 alla 8.2), Guzzle 7.11 →
        7.19, Carbon 3.11 → 3.15, `league/commonmark` 2.8 → 2.10,
        `web-token/jwt-library` 4.1 → 4.3, `pki-framework` 1.4 → 1.6;
      - npm: Vue 3.5.13 → 3.5.47 (il vincolo sale a `^3.5.47`), Vite 6.1 →
        6.4, axios 1.7 → 1.22.
    - **Pacchetti nuovi:** `symfony/polyfill-time`, `web-token/jwt-rsa15` e
      `web-token/jwt-unsecured`. Li richiedono Carbon e `jwt-library` nelle
      versioni nuove. Il web push firma solo con ES256, quindi l'algoritmo
      `none` non è raggiungibile. `hamcrest-php` passa alla 3: è di
      sviluppo, e Mockery la ammette.
    - **Dopo:** `composer audit` non trova avvisi. `npm audit` ne trova 9,
      nessuno alto: 2 critici e 7 moderati. Sono tutti in strumenti di
      sviluppo, fuori dal bundle e dal server:
      - Vitest e `vue-tsc` (con `minimatch`) si correggono con una major:
        Vitest 5 e `vue-tsc` 3;
      - `js-beautify`, che arriva con `@vue/test-utils`, non ha ancora una
        versione corretta: dalla 1.14.9 in poi dipende da `glob` ed
        `editorconfig` vulnerabili. `npm audit fix` dice di poterlo
        correggere, ma non cambia nulla;
      - le due major sono nel terzo commit (sotto).
    - **Il bundle cresce** da 87,6 a 106,5 kB compressi (+19). Il peso viene
      da axios, `qs` e Vue nelle versioni corrette.
    - **Una regressione, trovata dallo smoke dell'immagine.** Sul primo
      commit (`e0267c6`) la CI è rossa in `image-smoke`: in `move.sh`, la
      vecchia chiave in `APP_PREVIOUS_KEYS` non riapriva più la pagina del
      volontario.
      - Da Laravel 12.6x l'ultima parte del cookie «ricordami», un HMAC
        dell'hash della password firmato con `APP_KEY`, deve corrispondere,
        e conta solo la chiave corrente. È una correzione di sicurezza: una
        password nuova chiude i cookie.
      - Con una chiave nuova il cookie si decifra con quella vecchia, ma non
        passa il controllo. Per un volontario, che non ha password, Laravel
        va anche in errore: un `TypeError` su `null`, quindi un 500 a ogni
        pagina invece del login.
      - `PreviousKeysSessionGuard` (`app/Support`) rifà il controllo di
        Laravel provando anche le chiavi precedenti, come già fa la
        decifratura, e senza l'errore. `AppServiceProvider` lo costruisce
        come fa Laravel. La promessa di `DEPLOY.md` resta vera, e una
        password nuova chiude ancora il cookie.
      - La suite non l'aveva visto perché i test scrivevano il cookie a
        mano con l'hash nudo della password, che Laravel accetta ancora.
        `RememberCookieKeyTest` usa un cookie vero: 7 test, compresa la
        durata di un anno (D17).
      - Il guard copia due metodi di Laravel 12.77. Un test, nello stesso
        file, ne confronta l'impronta: se un aggiornamento li cambia diventa
        rosso, e la copia va riallineata. Con il codice della 12.62 è rosso.
      - 9 mutazioni, tutte uccise. Una decima, che rifà il tentativo dal
        cookie due volte, costa solo una query in più.
      - **In CI**, sul commit `f261d54`, sono verdi tutti e 6 i job al terzo
        tentativo. I primi due si sono fermati prima dei test, su tutti i
        job che usano Docker: Docker Hub rifiutava i pull dei runner di
        GitHub (429, «too many failed login attempts»). Il job PostgreSQL ha
        passato 1930 test e i 15 di concorrenza; `:f261d54…` è su GHCR, e
        in `move.sh` la vecchia chiave in `APP_PREVIOUS_KEYS` riapre la
        pagina.
    - **Vitest 3 → 5 e `vue-tsc` 2 → 3**, nel terzo commit (17/12/2026):
      - le versioni: Vitest 5.1.2, uscita da tre settimane. `vue-tsc`
        3.3.14 (29/10), l'ultima della serie 3.3: la 3.4 ha 12 giorni e due
        correzioni negli ultimi due, e verrà con un aggiornamento successivo.
        Node 22 e Vite 6.4 bastano a entrambe;
      - **`npm audit`** passa da 9 a 4 avvisi, tutti moderati. Sono la
        catena di `js-beautify`, che arriva con `@vue/test-utils` e gira solo
        nei test; nessuna versione la corregge ancora. Le dipendenze di
        produzione non ne hanno;
      - **la guida di migrazione** di Vitest non si legge da qui (vitest.dev
        è fuori dalla rete), quindi la prova è sul progetto. Dei cambi noti
        di Vitest 4, quello che poteva toccarci riguarda i mock:
        `restoreAllMocks` ripristina solo le spie di `vi.spyOn`, e
        `mockReset` torna all'implementazione originale. Nei test le 4
        chiamate a `restoreAllMocks` ripristinano spie di `vi.spyOn`, e i 2
        `mockReset` sono su `vi.fn()` senza implementazione: lo stesso
        risultato di prima. Quelli di Vitest 5 non li ho letti;
      - **le verifiche:** gli stessi 36 file e 242 test, senza avvisi;
        `vue-tsc` 0 errori; la build è identica, perché nessuno dei due
        entra nel bundle; lint pulito; le firme del registro verificate per
        i 24 pacchetti cambiati;
      - **7 mutazioni, tutte uccise:** le 3 sui tipi dello step 13, 2 nuove
        nei template (un numero dove va una stringa, una variabile che non
        esiste) e le 2 su `ModeratedSignupList`. Le versioni nuove trovano
        ancora gli stessi errori.
    - **Verifiche**, con il guard:
      - SQLite e PostgreSQL 1930 test, concorrenza 15, frontend 242;
        `vue-tsc` 0 errori, la build passa, Pint, ESLint e Prettier puliti;
      - il web push vero: la cifratura del messaggio e la firma VAPID,
        verificata con OpenSSL;
      - i due giri nel browser: 84 e 247 valori uguali, nessun errore.
    - **Le firme del registro npm** sono verificate per i 150 pacchetti
      cambiati. Le attestazioni di provenienza no: `npm audit signatures`
      non raggiunge l'host di Sigstore da questo ambiente.

**Il piano originale**

*Prima del cambio:* `ModeratedSignupList.test.ts` (azioni e nomi di rotta).

*Cosa*
- togliere i residui dello starter kit;
- `APP_LOCALE=it` con i file di traduzione;
- Inertia `^2.0`;
- correggere il `tsconfig` e i circa 80 errori di tipo, poi
  `vue-tsc --noEmit` bloccante in CI.

*Completato quando* `vue-tsc` passa in CI.

---

## 9. Traccia C — dopo la stagione, o con una condizione esplicita

| # | Step | Condizione per iniziarlo |
|---|---|---|
| 14 | **Chiusura di cassa fiscale / profilo fiscale dell'evento** (ADR-008 A2) | Risposta del commercialista (D32). Se l'organizzatore della sagra deve certificare, la modalità affiancata di 4.4 copre il 2027; un'integrazione con i registratori o con le "soluzioni software" previste dal 2027 si valuta dopo. |
| 15 | **Cassa offline** (ADR-008 B) | Le misure del 3.2 mostrano perdite o ritardi significativi |
| 16 | **Normalizzazione dei telefoni** (ADR-004), in tre step: colonna `phone_e164` e report dei duplicati; strumento per unire le persone; normalizzatore unico più indice. Inverte `test_bug_adr004_same_number_in_two_formats_is_accepted_twice` (0.4). | D40; dopo la stagione |
| 17 | **Anonimizzazione per inattività** (ADR-010): chi non ha attività da 5 anni, con job in dry-run e report mensile | D39 (confermata); S.3 con restore verificato; 5 fatto |
| 18 | **Export dei dati di una persona** | Prima richiesta reale, o prima del lancio SaaS |
| 19 | **Row Level Security** (ADR-003 C): ruolo applicativo non superuser, `NULLIF` nelle policy, reset per job | Dopo 10.1, perché il `TenantContext` e gli hook della coda alimentano il parametro di sessione delle policy; prima di riaprire la registrazione a molti tenant |
| 20 | **Registro dei moduli e `ModuleDefinition`** (ADR-006 B completo) | Un secondo chiamante reale, oppure la risposta sull'open core |
| 21 | **Account globale con membership** (ADR-004 C); toglie anche il limite noto di D25 | Un responsabile reale in due associazioni |
| 22 | **Tailwind 4 e reka-ui** | Un periodo senza eventi e senza refactoring di dominio |
| 23 | **Canali a pagamento** (ADR-009 C) | La metrica del 3.3 mostra una portata insufficiente |
| 24 | **Riapertura della registrazione** | 10, 19, 8 e una decisione sulla fatturazione |

---

## 10. Grafo delle dipendenze

```mermaid
flowchart LR
    S1[S.1 produzione al sicuro] --> S2a[S.2a registrazione chiusa] --> S2[S.2b credenziali]
    S1 --> S3[S.3 volume e backup]
    O1[0.1 CI vera] --> O2[0.2 isolamento]
    O1 --> O3[0.3 matrice accesso]
    O1 --> O4[0.4 identità]
    S2 --> O4
    O1 --> O5[0.5 turni]
    O1 --> O6[0.6 contratto FE]
    O1 --> O7[0.7 notifiche]
    O1 --> O8[0.8 edizioni]
    O1 --> O9[0.9 persone]
    O1 --> O10[0.10 cassa]
    O1 --> O11[0.11 concorrenza]
    O1 --> O12[0.12 frontend]
    S3 --> O13[0.13 smoke immagine]
    O1 --> O13
    O3 --> A11[1.1 ordini e casse]
    O10 --> A11
    O5 --> A12[1.2 errori dominio]
    A12 --> A13[1.3 evento protetto]
    O10 --> A13
    O4 --> A14[1.4 cancellazione unica]
    O9 --> A14
    A12 --> A14
    O4 --> A15[1.5 recupero]
    S2 --> A15
    O6 --> A16[1.6 notifiche e moduli]
    O7 --> A16
    O5 --> A17[1.7 annullo turni]
    O7 --> A17
    O1 --> A18[1.8 ora locale]
    O13 --> B21[2.1 PHP 8.4] --> B22a[2.2a immagine CI] --> B22b[2.2b deploy per tag] --> B23[2.3 freeze]
    B22b --> C31[3.1 errori e salute]
    O7 --> C33[3.3 portata notifiche]
    A11 --> D41[4.1 idempotenza]
    O10 --> D41
    O11 --> D41
    O12 --> D41
    D41 --> D42[4.2 numerazione]
    O11 --> D42
    D41 --> D43[4.3 risposta e 419]
    D41 --> D44[4.4 traccia pagamenti]
    A11 --> D44
    D43 --> C32[3.2 strumentazione cassa]
    O12 --> C32
    D41 --> D47[4.7 stampa tagliandi]
    D47 --> D48[4.8 schermo numeri]
    O4 --> A19[1.9 responsabili con password]
    S2 --> A19
    D42 --> D47
    D47 --> D45
    D42 --> D45[4.5 prova generale]
    D43 --> D45
    D44 --> D45
    C32 --> D45
    J11 -.-> D45
    G7 --> D45
    O8 --> E51[5.1 schema reparti] --> E52[5.2 backfill] --> E53[5.3 appartenenza]
    A14 --> E53
    A16 --> E53
    E52 --> E54[5.4 replica completa]
    A12 --> E54
    A13 --> E54
    S2 --> F6[6 credenziali globali]
    O1 --> F6
    O4 --> F6
    A14 --> F6
    O3 --> G7[7 minimizzazione]
    O6 --> G7
    E53 --> E55[5.5 roster veterani]
    G7 --> E55
    S2 --> H80[8.0 invito associazioni] --> H8[8 informativa e font]
    S3 --> H81[8.1 trasloco VPS]
    B22b --> H81
    B23 --> H81
    O3 --> H91[9.1 Access]
    O6 --> H91
    H91 --> H92[9.2 Policy moduli]
    A11 --> H92
    O2 --> H92
    H91 --> H93[9.3 Policy core]
    O5 --> H93
    O2 --> H93
    A12 --> H93
    A17 --> H93
    H92 --> H94[9.4 ruolo per edizione]
    H93 --> H94
    E55 --> H94
    H91 --> I10[10 scope tenancy]
    O2 --> I10
    F6 --> I10
    E51 --> I10
    H91 --> J11[11 dispositivo]
    D41 --> J11
    D44 --> J11
    C32 --> J11
    I10 -.-> J11
    O7 --> N12[12 classe base notifiche]
    C33 --> N12
    A16 --> N12
    A17 --> N12
    O12 --> N13[13 igiene frontend]
```

**Ordine di merge per i file condivisi.** Alcuni step paralleli toccano gli
stessi file:

- 1.6 prima di 5.3 (`NewShiftsNotifier`);
- 1.4 prima di 5.3 (`SeatFreedNotifier`; 5.3 aggiorna il test sul posto
  liberato per reparto);
- 1.2, poi 1.3, poi 5.4 (`EventController`);
- 4.3 prima di 3.2 (`Cassa.vue` e il suo `localStorage`);
- 7, poi 9.1, poi 11.1 (`HandleInertiaRequests`);
- S.2b, poi 1.4, poi 6 (`PersonController` e controller del profilo).

---

## 11. Cosa serve da te

Stato al 16 ottobre 2026.

**Deciso:**
- stagione pilota (D22);
- accesso per ruolo: password per responsabili e organizzatori, link magico
  per i volontari, account dedicato sulle casse (D26, D30);
- conservazione fino alla richiesta di cancellazione, più anonimizzazione dopo
  5 anni di inattività (D39);
- numerazione e tagliandi secondo il flusso reale della sagra (D29);
- alla sagra 2027 resta la cassa a noleggio; la cassa di Fieste si prova su
  eventi piccoli (D29);
- produzione su un server prima di maggio (D38);
- tutti gli altri default.

**Fatto:**
- decisioni D22–D42 trascritte in `docs/dominio-e-decisioni.md` (D);
- registrazione chiusa (S.2a);
- produzione vuota (S.1, 3/12/2026): le query diagnostiche non servono e D36
  non richiede migrazioni;
- CI su SQLite e PostgreSQL, Vitest e lint bloccante a ogni push, connessione
  PostgreSQL fissata su UTC (0.1);
- credenziali tra associazioni (S.2b): versione finale da `main` del
  3/12/2026, con token legati alla persona e un account per email;
- volume per gli allegati e backup notturni (S.3): prima del deploy,
  scegliere `BACKUP_DIR` su un altro disco e crearci `.fieste-backups`.

Con la produzione vuota, S.2a, S.2b e S.3 vanno in produzione con un deploy
normale, senza copiare a mano gli allegati. Subito dopo il deploy crea la
prima associazione: finché non ne esiste una, la registrazione è aperta a
chiunque (S.2a).

**Ancora aperto:**

1. **D32: il consulto con il commercialista**, con le domande di
   `04-fiscalita-cassa.md`. Non blocca più la sagra 2027, ma va fatto prima
   del primo evento piccolo con vendite al pubblico gestite da Fieste. Utile
   chiedere anche al noleggiatore se gli scontrini che stampa oggi sono
   fiscali.
