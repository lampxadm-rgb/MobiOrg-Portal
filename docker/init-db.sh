#!/bin/bash
# =============================================================================
# init-db.sh — Esegue i file setup_*.sql per inizializzare lo schema del DB
# =============================================================================
# Viene chiamato da entrypoint.sh quando il DB è nuovo (nessuna tabella).
# Esegue i file setup_*.sql in ordine alfabetico (coincide con l'ordine di
# dipendenza: setup_db.sql prima degli altri).
# =============================================================================
set -euo pipefail

DB_NAME="${DB_NAME:?DB_NAME non impostato}"
DB_USER="${DB_USER:?DB_USER non impostato}"
MIGRATION_DIR="${MIGRATION_DIR:-/var/www/html/migration}"

log() {
    echo "[init-db] $*"
}

if [ ! -d "${MIGRATION_DIR}" ]; then
    log "WARNING: directory migration non trovata (${MIGRATION_DIR}), salto init DB"
    exit 0
fi

# Ordine di esecuzione dei setup_*.sql (alfabetico = ordine corretto)
SETUP_FILES=$(ls -1 "${MIGRATION_DIR}"/setup_*.sql 2>/dev/null | sort)

if [ -z "${SETUP_FILES}" ]; then
    log "Nessun file setup_*.sql trovato in ${MIGRATION_DIR}"
    exit 0
fi

# Ordine di esecuzione: setup_db.sql PRIMA (crea users), poi il resto
# Prima i file base, poi assets/bank che dipendono da users
ORDERED_FILES="setup_db.sql setup_events.sql setup_logs.sql setup_notifications.sql setup_security_db.sql setup_uex_db.sql migration_theme.sql setup_assets.sql setup_bank.sql"

for SQL_BASENAME in ${ORDERED_FILES}; do
    SQL_FILE="${MIGRATION_DIR}/${SQL_BASENAME}"
    if [ -f "${SQL_FILE}" ]; then
        log "Esecuzione: ${SQL_BASENAME}..."
        su -s /bin/bash postgres -c "psql -d ${DB_NAME} -f ${SQL_FILE}" || {
            log "WARNING: errore in ${SQL_BASENAME}, continuo con il prossimo"
        }
    fi
done

# Grant tabelle all'utente della org
log "Grant permessi all'utente ${DB_USER}..."
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT ALL ON ALL TABLES IN SCHEMA public TO ${DB_USER};\""
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO ${DB_USER};\""
su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT USAGE ON SCHEMA public TO ${DB_USER};\""

log "Init DB completato"