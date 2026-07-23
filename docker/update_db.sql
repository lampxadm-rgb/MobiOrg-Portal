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

-- Star Comms net reuse: archive UID column on discord_event_squads.
-- Allows squads to restore a previously-archived Star Comms net (preserving
-- PTT/config) instead of creating a new one on event publish.
ALTER TABLE discord_event_squads
    ADD COLUMN IF NOT EXISTS starcomms_archive_uid VARCHAR(64) DEFAULT NULL;

CREATE INDEX IF NOT EXISTS idx_discord_event_squads_starcomms_archive_uid
    ON discord_event_squads (starcomms_archive_uid)
    WHERE starcomms_archive_uid IS NOT NULL;