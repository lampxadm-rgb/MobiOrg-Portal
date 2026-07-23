#!/bin/bash
# =============================================================================
# init-db.sh — Esegue setup_db.sql per inizializzare lo schema del DB
# =============================================================================
# Viene chiamato da entrypoint.sh quando il DB è nuovo (nessuna tabella).
# Esegue il file singolo setup_db.sql (schema completo generato da dump_schema.sql
# ripulito tramite generate_setup_db.sh). Sostituisce la vecchia cartella
# migration/ con i singoli setup_*.sql.
# =============================================================================
set -euo pipefail

DB_NAME="${DB_NAME:?DB_NAME non impostato}"
DB_USER="${DB_USER:?DB_USER non impostato}"
SETUP_DB_FILE="${SETUP_DB_FILE:-/usr/local/share/setup_db.sql}"

log() {
    echo "[init-db] $*"
}

if [ ! -f "${SETUP_DB_FILE}" ]; then
    log "ERROR: file setup_db.sql non trovato (${SETUP_DB_FILE})"
    exit 1
fi

log "Esecuzione: setup_db.sql..."
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -v ON_ERROR_STOP=1 -f ${SETUP_DB_FILE}"

# ---------------------------------------------------------------------------
# Least-privilege grants per l'utente app (dsc_{slug})
# ---------------------------------------------------------------------------
# L'app html/ ha bisogno di:
#   - DML (SELECT/INSERT/UPDATE/DELETE) su tutte le tabelle esistenti
#   - USAGE + SELECT sulle sequenze (per INSERT in colonne SERIAL/IDENTITY)
#   - TRUNCATE su 14 tabelle specifiche (usate da WipeService.php con
#     TRUNCATE ... RESTART IDENTITY CASCADE)
#   - USAGE (non CREATE) sullo schema public
#
# NON ha bisogno di: CREATE, ALTER, DROP, TRUNCATE su tutte le tabelle,
#   ALL sulle sequenze (nextval/currval/setval non sono usate a runtime).
#
# Per TRUNCATE ... RESTART IDENTITY, solo l'owner della sequenza può
# resettarla. setup_db.sql è eseguito come postgres, quindi le sequenze
# sono owned by postgres. Trasferiamo l'ownership delle sequenze delle
# 14 tabelle wipe all'utente app (il table owner resta postgres).
#
# ALTER DEFAULT PRIVILEGES: le future tabelle create da update_db.sql
# (eseguito come postgres) erediteranno automaticamente i grant DML.
#
# REVOKE CREATE: rimuove la capacità di creare nuove tabelle nello schema.
# REVOKE ALL + GRANT USAGE: resetta i privilegi schema a USAGE solo.
# ---------------------------------------------------------------------------
log "Applicazione least-privilege grants all'utente ${DB_USER}..."

# Tabelle truncate da WipeService.php (TRUNCATE ... RESTART IDENTITY CASCADE)
WIPE_TABLES="bank_transactions, operations, asset_logs, user_credits, discord_event_assignments, discord_event_signups, discord_event_squad_members, discord_event_squads, discord_events, notifications, system_logs, user_sessions, login_security, assets"

su -s /bin/bash postgres -c "psql -d ${DB_NAME}" <<EOF
-- DML su tutte le tabelle esistenti
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ${DB_USER};

-- Sequenze: USAGE (per INSERT SERIAL) + SELECT (currval-equivalent)
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ${DB_USER};

-- TRUNCATE solo sulle 14 tabelle wipe
GRANT TRUNCATE ON TABLE ${WIPE_TABLES} TO ${DB_USER};

-- Default privileges: future tabelle/sequenze create da postgres
ALTER DEFAULT PRIVILEGES FOR ROLE postgres GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${DB_USER};
ALTER DEFAULT PRIVILEGES FOR ROLE postgres GRANT USAGE, SELECT ON SEQUENCES TO ${DB_USER};

-- Reset privilegi schema: USAGE only (no CREATE)
REVOKE ALL ON SCHEMA public FROM ${DB_USER};
GRANT USAGE ON SCHEMA public TO ${DB_USER};

-- ---------------------------------------------------------------------------
-- Schema archive: tabelle archive_* + db_backups (spostate da update_db.sql
-- o create direttamente in archive da setup_db.sql rigenerato).
-- L'app ha bisogno di DML (INSERT per archiviazione, SELECT per browsing)
-- ma NON di TRUNCATE (le tabelle archive non vengono mai troncate).
-- ---------------------------------------------------------------------------
GRANT USAGE ON SCHEMA archive TO ${DB_USER};
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA archive TO ${DB_USER};

-- Default privileges: future tabelle create da postgres nello schema archive
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA archive
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${DB_USER};

-- Trasferisci ownership delle sequenze delle 14 tabelle wipe all'app user
-- (necessario per TRUNCATE ... RESTART IDENTITY). Idempotente: ALTER OWNER
-- allo stesso owner è un no-op.
DO \$\$
DECLARE r RECORD;
BEGIN
  FOR r IN
    SELECT seq.oid::regclass AS seq_name
    FROM pg_sequences seq
    JOIN pg_depend d ON d.objid = seq.oid AND d.deptype = 'a'
    JOIN pg_class t ON t.oid = d.refobjid
    WHERE t.relname IN ('bank_transactions','operations','asset_logs','user_credits',
      'discord_event_assignments','discord_event_signups','discord_event_squad_members',
      'discord_event_squads','discord_events','notifications','system_logs','user_sessions',
      'login_security','assets')
      AND t.relkind = 'r'
  LOOP
    EXECUTE format('ALTER SEQUENCE %s OWNER TO ${DB_USER}', r.seq_name);
  END LOOP;
END \$\$;
EOF

log "Init DB completato"