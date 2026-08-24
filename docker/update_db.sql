-- =============================================================================
-- update_db.sql — Migrazioni schema per DB esistenti (opzionale)
-- =============================================================================
-- Questo file viene eseguito dall'entrypoint del container ad ogni riavvio,
-- MA solo se il contenuto è cambiato (tracking via hash SHA256 nella tabella
-- _applied_db_updates). Se il file contiene solo commenti/whitespace, viene
-- saltato automaticamente.
--
-- Come usarlo:
--   1. Copia qui il SQL della migrazione (es. da /migration/xxx.sql)
--   2. Ricostruisci l'immagine: docker build -t dsc-instance:base portal/docker/
--   3. Riavvia il container: docker restart dsc-{slug}
--   4. L'entrypoint esegue il SQL e registra l'hash — non verrà ri-eseguito
--      finché il contenuto non cambia di nuovo.
--
-- Per applicare PIÙ migrazioni cumulative: appendi il nuovo SQL in fondo a
-- questo file. L'hash cambierà e l'intero file verrà ri-eseguito. Assicurati
-- che le istruzioni siano idempotenti (es. ALTER TABLE ... IF EXISTS).
-- =============================================================================
--
-- Stato attuale (2026-08-24):
-- Tutte le migrazioni precedenti sono state applicate ai container esistenti
-- (dsc-sfoe, dsc-porci) e sono incorporate in setup_db.sql per i nuovi container.
-- Questo file è stato ripulito: contiene solo le istruzioni d'uso.
-- Le migrazioni storiche sono conservate in /migration/ per riferimento.
-- =============================================================================

-- =============================================================================
-- (2026-08-24) Strip unused ports/components from scw_vehicles.raw_json
-- =============================================================================
-- The per-vehicle detail HTTP fetch was removed from the portal ScwService
-- sync (no app code reads ports/components for loadouts — loadouts now use an
-- Erkur.games URL link). New syncs no longer store ports/components in
-- raw_json. This one-time cleanup strips them from existing rows to reclaim
-- the ~21 MB of TOAST payload. The `loaner` array and all other lightweight
-- fields are preserved. Idempotent: the WHERE clause skips rows that no
-- longer have those keys.
UPDATE scw_vehicles
   SET raw_json = raw_json - 'ports' - 'components'
 WHERE raw_json ? 'ports' OR raw_json ? 'components';

-- =============================================================================
-- (2026-08-24) Remove deprecated scw_vehicle_loaners table
-- =============================================================================
-- Loaners are now sourced from scw_vehicles.raw_json->'loaner'. The table was
-- removed from setup_db.sql (new DBs) — this drops it from existing DBs.
DROP TABLE IF EXISTS scw_vehicle_loaners;
