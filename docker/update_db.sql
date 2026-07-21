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

-- (placeholder — sostituisci con il SQL della migrazione)
ALTER TABLE discord_event_squads
    ADD COLUMN IF NOT EXISTS starcomms_net_uid VARCHAR(64) DEFAULT NULL;

-- Index for quick lookup of squads with active Star Comms nets
CREATE INDEX IF NOT EXISTS idx_discord_event_squads_starcomms_net_uid
    ON discord_event_squads (starcomms_net_uid)
    WHERE starcomms_net_uid IS NOT NULL;