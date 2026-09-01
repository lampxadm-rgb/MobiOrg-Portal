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

-- =============================================================================
-- (2026-08-24) Add portal_order_id column to operations
-- =============================================================================
-- Stores the portal (collab_db) trade order ID for CROSS_ORG_PURCHASE /
-- CROSS_ORG_SALE operations. Previously only embedded in operations.description
-- text. Idempotent.
ALTER TABLE operations ADD COLUMN IF NOT EXISTS portal_order_id INTEGER;

-- =============================================================================
-- (2026-08-25) Independent confirmations for cross-org trade orders
-- =============================================================================
-- NOTE: These columns live in collab_db (a separate database on the host),
-- NOT in the per-org container DB. This SQL is for container DBs only and
-- is a no-op there (no collab_trade_orders table). The actual migration is
-- applied to collab_db on the host via portal/migration/
-- collab_trade_independent_confirmations.sql.
-- Included here for documentation completeness.

-- =============================================================================
-- (2026-08-29) Multi-asset cart model for cross-org trading (container side)
-- =============================================================================
-- The buyer's cart is a CROSS_ORG_PURCHASE operation in DRAFT status; cart
-- items are BUY asset_logs. Adds:
--   operations.portal_seller_org_id — seller org the cart/order belongs to
--   asset_logs.item_data           — frozen per-item metadata (JSONB)
-- Mirror columns on archive.* tables (BackupService copies column lists
-- dynamically). Full rationale in migration/add_cross_org_cart.sql.
-- Idempotent.
ALTER TABLE operations ADD COLUMN IF NOT EXISTS portal_seller_org_id INTEGER;
COMMENT ON COLUMN operations.portal_seller_org_id IS 'Seller org id (portal registry) for CROSS_ORG_PURCHASE draft carts and orders — one cart per seller org per buyer. NULL for other operation types.';
ALTER TABLE asset_logs ADD COLUMN IF NOT EXISTS item_data JSONB;
COMMENT ON COLUMN asset_logs.item_data IS 'Cross-org trading cart item metadata frozen at add-to-cart time. NULL for non-cross-org logs.';
ALTER TABLE archive.archive_operations ADD COLUMN IF NOT EXISTS portal_seller_org_id INTEGER;
ALTER TABLE archive.archive_asset_logs ADD COLUMN IF NOT EXISTS item_data JSONB;
