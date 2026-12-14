# Registro dei trattamenti del responsabile (art. 30.2 GDPR)

> **Bozza (step 8).** Da completare con i dati del fornitore e da far
> rivedere a un consulente prima della prima associazione esterna (D22). I
> testi che l'app mostra sono in `resources/legal/`: l'informativa per i
> volontari, i termini del servizio e l'accordo sul trattamento dei dati
> (con l'elenco dei sub-responsabili, allegato B). Questo registro non lo
> mostra l'app: lo tiene il fornitore, e lo esibisce al Garante su
> richiesta.

## Il responsabile

- **Nome e contatti:** [da completare: nome, indirizzo, email del
  fornitore di Fieste SaaS].
- **Rappresentante, responsabile della protezione dei dati:** non previsti
  (artt. 27 e 37 GDPR: fornitore stabilito in UE, nessun trattamento su
  larga scala di categorie particolari).

## I titolari per cui tratta

Ogni associazione registrata su Fieste SaaS, con l'accordo sul trattamento
accettato. L'elenco aggiornato è nel database: la tabella `tenants`, con
`terms_version`, `terms_accepted_at` e `terms_accepted_by` (quale versione,
quando e chi ha accettato).

## Categorie di trattamenti svolti per conto dei titolari

| Trattamento | Interessati | Dati | Sub-responsabili |
| --- | --- | --- | --- |
| Conservazione e gestione dei dati inseriti nel gestionale (hosting, database, copie di sicurezza) | Volontari, organizzatori, responsabili, fornitori delle associazioni | Nome, telefono, email, turni e iscrizioni, ordini, forniture e allegati | Fornitore del server |
| Accesso al servizio (link d'accesso, password, sessioni) | Volontari, organizzatori, responsabili | Email o telefono, hash di password e token, IP e browser delle sessioni | Fornitore del server |
| Invio di email (link d'accesso, inviti, promemoria, notifiche) | Volontari, organizzatori, responsabili | Email, nome, testo del messaggio | Fornitore delle email |
| Notifiche push ai browser | Volontari, organizzatori, responsabili | Indirizzo del dispositivo, messaggio cifrato | Google, Apple, Mozilla |
| Elenco «da avvisare»: chi le notifiche non raggiungono, da avvisare a mano (step 12) | Volontari | Nome, telefono, testo del messaggio | Fornitore del server |

## Trasferimenti fuori dall'Unione Europea

Solo i servizi di notifica dei browser (Google, Apple, Mozilla), che
ricevono l'indirizzo del dispositivo e un messaggio cifrato end-to-end
(Web Push, RFC 8291), che non possono leggere. [da completare: base del
trasferimento, per esempio il Data Privacy Framework UE-USA per i
fornitori certificati.]

Il pulsante «Scrivi su WhatsApp» dell'elenco «da avvisare», come le altre
condivisioni su WhatsApp, apre WhatsApp sul telefono dell'organizzatore o
del responsabile, con numero e testo già scritti: il messaggio lo manda
chi tocca il pulsante, quindi WhatsApp non è un sub-responsabile di Fieste.
L'informativa per i volontari lo dice.

## Misure di sicurezza (art. 32)

Quelle dell'allegato A dell'accordo sul trattamento
(`resources/legal/accordo-trattamento.md`). In sintesi: HTTPS; password e
token solo come hash; accesso per ruolo e per associazione; contatti
mascherati nel roster dei responsabili, con «mostra» registrato nel log;
nessuna risorsa di terzi nelle pagine; copie di sicurezza quotidiane per
30 giorni, con il ripristino provato in CI; deploy con rollback
automatico; cancellazione delle persone con un unico percorso.

## Da aggiornare quando

- cambia un sub-responsabile (anche nell'allegato B, con 30 giorni di
  preavviso alle associazioni);
- un modulo nuovo tratta dati personali di tipo nuovo;
- cambiano le copie di sicurezza o il luogo del server (step 8.1).
