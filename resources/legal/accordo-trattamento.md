# Accordo sul trattamento dei dati personali

Accordo ai sensi dell'art. 28 del Regolamento UE 2016/679 («GDPR») tra
l'associazione che usa Fieste SaaS, titolare del trattamento («il
titolare»), e [da completare: nome, indirizzo ed email del fornitore],
responsabile del trattamento («il responsabile»). Fa parte dei termini del
servizio.

## 1. Oggetto e durata

Il responsabile tratta i dati personali per conto del titolare solo per
fornirgli Fieste SaaS, per tutta la durata del servizio.

## 2. Natura e finalità

Conservazione e trattamento informatico dei dati che il titolare inserisce
o raccoglie con Fieste, per organizzare i propri eventi: volontari, turni,
accessi, notifiche, forniture, cassa e comande.

## 3. Interessati e dati

- **Volontari:** nome, telefono ed email facoltativi, iscrizioni ai turni,
  disponibilità, richieste di sostituzione, preferenze e iscrizioni alle
  notifiche, link d'accesso, sessioni (indirizzo IP e browser).
- **Organizzatori e responsabili d'area:** gli stessi dati, più email e
  password (conservata solo come hash).
- **Fornitori dell'associazione:** dati di contatto e documenti allegati
  alle forniture, comprese fatture, che possono riguardare persone fisiche.
- **Chi lavora in cassa:** l'autore di ogni ordine.

Non sono previste categorie particolari di dati (art. 9 GDPR).

## 4. Obblighi del responsabile

Il responsabile:

1. tratta i dati solo su istruzione documentata del titolare, che sono
   questo accordo e l'uso che il titolare fa del servizio, anche per i
   trasferimenti fuori dall'Unione Europea; se un'istruzione gli sembra
   contraria alla legge, lo segnala;
2. garantisce che chi accede ai dati sia tenuto alla riservatezza;
3. adotta le misure di sicurezza dell'art. 32 GDPR, descritte
   nell'allegato A;
4. ricorre a sub-responsabili solo alle condizioni del punto 5;
5. assiste il titolare, per quanto possibile, nel rispondere alle
   richieste degli interessati: il servizio permette già di correggere,
   cancellare e anonimizzare i dati di una persona;
6. assiste il titolare negli obblighi degli artt. 32-36 GDPR (sicurezza,
   violazioni, valutazioni d'impatto);
7. alla fine del servizio, a scelta del titolare, restituisce i dati e li
   cancella; le copie di sicurezza scadono entro 30 giorni;
8. mette a disposizione del titolare le informazioni necessarie a
   dimostrare il rispetto di questo accordo, e consente verifiche
   ragionevoli, con un preavviso di almeno 30 giorni.

## 5. Sub-responsabili

Il titolare autorizza in generale il ricorso ai sub-responsabili
dell'allegato B. Il responsabile comunica con almeno 30 giorni di anticipo
ogni aggiunta o sostituzione; il titolare può opporsi per motivi legati
alla protezione dei dati, e in quel caso recedere dal servizio. Il
responsabile impone ai sub-responsabili gli stessi obblighi di questo
accordo, e risponde del loro operato.

## 6. Violazioni dei dati

Il responsabile informa il titolare senza ingiustificato ritardo, e
comunque entro 48 ore da quando ne viene a conoscenza, di ogni violazione
dei dati personali, con le informazioni disponibili per la notifica al
Garante (art. 33 GDPR).

## 7. Trasferimenti fuori dall'Unione Europea

Server e database sono nell'Unione Europea. I servizi di notifica dei
browser (allegato B) possono trovarsi fuori dall'Unione Europea: ricevono
solo l'indirizzo del dispositivo e un messaggio cifrato, che non possono
leggere. Ogni altro trasferimento avviene solo con le garanzie del Capo V
del GDPR.

## Allegato A — Misure di sicurezza

- Connessioni cifrate (HTTPS) per ogni pagina.
- Password conservate solo come hash. Link d'accesso, link per impostare
  la password e inviti delle associazioni conservati solo come impronta
  (hash), monouso e con scadenza.
- Accesso per ruolo: i volontari vedono i propri dati, i responsabili
  quelli delle proprie aree, con telefono ed email mascherati e mostrati
  su richiesta registrata; ogni associazione vede solo i propri dati.
- Pagine servite senza risorse di terzi (caratteri e script compresi).
- Copie di sicurezza quotidiane del database e degli allegati, conservate
  30 giorni; la procedura di ripristino è provata in automatico a ogni
  rilascio.
- Aggiornamenti con migrazioni separate e ritorno automatico alla
  versione precedente se il servizio non risponde.
- Cancellazione di una persona con un unico percorso, che ne rimuove nome
  e recapiti e conserva solo lo storico anonimo.

## Allegato B — Sub-responsabili

| Sub-responsabile                        | Servizio                                              | Dati                                         | Dove                |
| --------------------------------------- | ----------------------------------------------------- | -------------------------------------------- | ------------------- |
| [da completare: fornitore del server]   | Server, database, copie di sicurezza                  | Tutti                                        | Unione Europea      |
| [da completare: fornitore delle email]  | Invio delle email (link d'accesso, avvisi, notifiche) | Email, nome, testo del messaggio             | [da completare]     |
| Google (Firebase Cloud Messaging)       | Notifiche ai browser Chrome, Edge e Android           | Indirizzo del dispositivo, messaggio cifrato | Stati Uniti e altri |
| Apple (Apple Push Notification service) | Notifiche ai browser Safari e iOS                     | Indirizzo del dispositivo, messaggio cifrato | Stati Uniti e altri |
| Mozilla (Mozilla Push Service)          | Notifiche ai browser Firefox                          | Indirizzo del dispositivo, messaggio cifrato | Stati Uniti e altri |
