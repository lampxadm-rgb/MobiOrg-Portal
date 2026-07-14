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

# Grant tabelle all'utente della org
log "Grant permessi all'utente ${DB_USER}..."
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT ALL ON ALL TABLES IN SCHEMA public TO ${DB_USER};\""
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO ${DB_USER};\""
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT USAGE ON SCHEMA public TO ${DB_USER};\""

log "Init DB completato"