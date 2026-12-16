# CLAUDE.md (temporaneo — revisione architetturale)

> Versione ridotta per una revisione indipendente. L'originale è in
> docs/review/CLAUDE.original.md.

**Fieste**: gestionale open source per sagre, feste paesane ed eventi
gestiti da volontari, con offerta SaaS (open core). Sviluppatore singolo.
Rispondi in italiano.

Utenti finali: volontari con competenze tecnologiche molto variabili,
prevalentemente da smartphone. I dati dei volontari sono dati personali
(GDPR).

## Stack

- PHP 8.4+, Laravel 12, Inertia 2, Vue 3 + TypeScript, Tailwind 3
- PostgreSQL (test su SQLite in memoria)
- Docker: un'immagine usata per il deploy SaaS e per il self-hosting,
  pubblicata dalla CI su GHCR (vedi `DEPLOY.md`)

## Convenzioni

- Codice e commit in inglese; documentazione utente in italiano.
- Formattazione: Pint (PHP), ESLint + Prettier (frontend). La CI
  (`.github/workflows/ci.yml`) esegue lint, controllo dei tipi e test a ogni
  push, su qualunque branch, con i test backend su SQLite e su PostgreSQL 16.
  Se sono verdi, e con loro lo smoke dell'immagine, pubblica
  `ghcr.io/antoniomuzzolini/sagra:<sha>`.
- Lingua: `APP_LOCALE=it`; i messaggi del framework sono in `lang/it`. Nessuna
  i18n del frontend: i testi sono in italiano nei componenti (ADR-013).

## Comandi

- Setup: `composer install && npm install`, `cp .env.example .env`,
  `php artisan key:generate`, `createdb sagra`, `php artisan migrate`
- Dev: `composer run dev` (server, queue, log e Vite in parallelo)
- Build frontend: `npm run build`
- Test backend: `php artisan test` (SQLite in memoria, vedi `phpunit.xml`)
- Test backend su PostgreSQL: `createdb sagra_test` una volta, poi
  `DB_CONNECTION=pgsql DB_DATABASE=sagra_test php artisan test`. Mai sul db
  `sagra`: i test lo svuotano.
- Test di concorrenza (gruppo `pgsql`, escluso dalla run principale):
  `createdb sagra_race` una volta, poi
  `DB_CONNECTION=pgsql DB_DATABASE=sagra_race vendor/bin/phpunit --group pgsql`.
  Anche qui mai sul db `sagra`: le tabelle vengono troncate.
- Smoke dell'immagine (Docker, Compose 2.24.4+): `docker build -t sagra:latest .`,
  poi `scripts/smoke/boot.sh`, `storage-persistence.sh`, `backup-restore.sh`,
  `move.sh` e `deploy-rollback.sh` (`SMOKE_IMAGE=…` per un altro tag). In CI è
  il job `image-smoke`.
- Deploy: `scripts/deploy.sh <sha>` (migrazioni come passo separato, rollback
  automatico se `/up` o `/login` non rispondono); i container non migrano
  all'avvio. Rifiuta durante le fasi di servizio delle associazioni, da ieri a
  domani (`php artisan deploy:allowed`); `--force` per gli hotfix. Vedi
  `DEPLOY.md`.
- Test frontend: `npm run test` (Vitest + Vue Test Utils, jsdom)
- Controllo dei tipi: `npm run typecheck` (vue-tsc; legge i tipi di Ziggy da
  `vendor/`, quindi dopo `composer install`). In CI è un passo del job `quality`
  e blocca la pubblicazione.
- Lint/format PHP: `vendor/bin/pint` (`vendor/bin/pint --test` in CI)
- Lint/format frontend: `npm run lint`, `npm run format`
  (`npm run lint:check` e `npm run format:check` in CI)

Ambiente locale dello sviluppatore: PHP/Composer via Laravel Herd,
PostgreSQL via Postgres.app (porta 5432, utente di sistema, db `sagra`).

## Stato

Sono implementati: gestione volontari e turni, accesso con link magico e
password, Forniture, Ordini/Cassa (POS e comande) e moduli attivabili per
evento.
