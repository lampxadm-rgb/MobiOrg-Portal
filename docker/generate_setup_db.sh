#!/bin/bash
# =============================================================================
# generate_setup_db.sh — Produce setup_db.sql (schema pulito) da dump_schema.sql
# =============================================================================
# Pipeline automatica:
#   1. Legge le credenziali DB da html/.env (DB_HOST, DB_PORT, DB_NAME, DB_USER,
#      DB_PASSWORD)
#   2. Esegue pg_dump --schema-only --clean --if-exists → dump_schema.sql
#   3. Ripulisce il dump rimuovendo istruzioni non necessarie per un DB nuovo:
#      - DROP SCHEMA/CONSTRAINT/INDEX/TABLE/SEQUENCE/FUNCTION/TYPE/VIEW
#        (non servono: il DB è vuoto al primo avvio)
#      - ALTER TABLE ... DROP CONSTRAINT
#      - ALTER TABLE ... ALTER COLUMN ... DROP DEFAULT
#      - \restrict / \unrestrict (meta-comandi psql non validi in tutte le versioni)
#      - righe vuote ripetute
#   4. Scrive setup_db.sql pronto per essere eseguito su un DB vuoto
#
# Output: setup_db.sql pronto per essere eseguito su un DB vuoto.
#
# Uso:
#   cd /var/www/dsc_new/portal/docker
#   ./generate_setup_db.sh                    # pg_dump automatico + cleanup
#   ./generate_setup_db.sh --no-dump          # salta pg_dump, ri-processa dump esistente
#   ./generate_setup_db.sh input.sql output.sql  # path personalizzati (salta pg_dump)
# =============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
DUMP_FILE="${SCRIPT_DIR}/dump_schema.sql"
OUTPUT="${SCRIPT_DIR}/setup_db.sql"
ENV_FILE="${SCRIPT_DIR}/../../html/.env"
NO_DUMP=0

# Parse argomenti: --no-dump o path personalizzati
if [ "${1:-}" = "--no-dump" ]; then
    NO_DUMP=1
    shift
fi
if [ "${1:-}" ] && [ "${2:-}" ]; then
    # Due argomenti = input + output personalizzati (salta pg_dump)
    NO_DUMP=1
    DUMP_FILE="${1}"
    OUTPUT="${2}"
elif [ "${1:-}" ]; then
    DUMP_FILE="${1}"
    NO_DUMP=1
fi

# ---------------------------------------------------------------------------
# Funzione: estrae un valore da un file .env (KEY=value → value)
# Usa cut -d= -f2- per gestire password con caratteri speciali (!, $, ecc.)
# ---------------------------------------------------------------------------
env_value() {
    local key="$1"
    local file="$2"
    grep "^${key}=" "$file" 2>/dev/null | head -1 | cut -d= -f2-
}

# ---------------------------------------------------------------------------
# Step 1: pg_dump automatico (se non --no-dump e .env disponibile)
# ---------------------------------------------------------------------------
if [ "$NO_DUMP" -eq 0 ]; then
    if [ ! -f "$ENV_FILE" ]; then
        echo "[generate_setup_db] WARNING: ${ENV_FILE} non trovato — uso dump_schema.sql esistente"
        NO_DUMP=1
    else
        DB_HOST="$(env_value DB_HOST "$ENV_FILE")"
        DB_PORT="$(env_value DB_PORT "$ENV_FILE")"
        DB_NAME="$(env_value DB_NAME "$ENV_FILE")"
        DB_USER="$(env_value DB_USER "$ENV_FILE")"
        DB_PASSWORD="$(env_value DB_PASSWORD "$ENV_FILE")"

        if [ -z "$DB_NAME" ] || [ -z "$DB_USER" ]; then
            echo "[generate_setup_db] WARNING: credenziali DB incomplete in .env — uso dump_schema.sql esistente"
            NO_DUMP=1
        else
            echo "[generate_setup_db] pg_dump da ${DB_NAME} (user: ${DB_USER})..."
            export PGPASSWORD="$DB_PASSWORD"
            export PGHOST="${DB_HOST:-/var/run/postgresql}"
            export PGPORT="${DB_PORT:-5432}"
            export PGUSER="$DB_USER"
            export PGDATABASE="$DB_NAME"
            pg_dump --schema-only --clean --if-exists > "$DUMP_FILE"
            unset PGPASSWORD PGHOST PGPORT PGUSER PGDATABASE
            echo "[generate_setup_db] Dump scritto: ${DUMP_FILE} ($(wc -c < "$DUMP_FILE") bytes)"
        fi
    fi
fi

if [ ! -f "$DUMP_FILE" ]; then
    echo "ERROR: file di input non trovato: $DUMP_FILE" >&2
    echo "  Esegui senza --no-dump (richiede html/.env) o crea dump_schema.sql manualmente:" >&2
    echo "    pg_dump -U <user> -d <db> --schema-only --clean --if-exists > dump_schema.sql" >&2
    exit 1
fi

echo "[generate_setup_db] Leggo: $DUMP_FILE"
echo "[generate_setup_db] Scrivo: $OUTPUT"

# Pattern da rimuovere (linee intere):
#   \restrict ...        → meta-comando psql non standard
#   \unrestrict ...      → meta-comando psql non standard
#   ALTER TABLE ... DROP CONSTRAINT ...  → il DB è nuovo, non serve droppare
#   ALTER TABLE ... ALTER COLUMN ... DROP DEFAULT → idem
#   DROP SCHEMA ...      → non esiste nulla da droppare (incl. schema archive)
#   DROP TRIGGER ...     → non esiste nulla da droppare
#   DROP INDEX ...       → non esiste nulla da droppare
#   DROP TABLE ...       → non esiste nulla da droppare
#   DROP SEQUENCE ...    → non esiste nulla da droppare
#   DROP FUNCTION ...    → non esiste nulla da droppare
#   DROP TYPE ...        → non esiste nulla da droppare
#   DROP VIEW ...        → non esiste nulla da droppare
#   ALTER TABLE IF EXISTS ONLY ... DROP CONSTRAINT ... → idem

awk '
BEGIN { skip = 0 }
# Salta blocchi ALTER TABLE ... DROP CONSTRAINT (su una o più righe)
/^\s*\\restrict/ { next }
/^\s*\\unrestrict/ { next }
# Single-line DROP statements (incl. SCHEMA per schema archive)
/^\s*DROP (TRIGGER|INDEX|TABLE|SEQUENCE|FUNCTION|TYPE|VIEW|SCHEMA) / { next }
# ALTER TABLE ... DROP CONSTRAINT (single line)
/^\s*ALTER TABLE .* DROP CONSTRAINT / { next }
# ALTER TABLE ... ALTER COLUMN ... DROP DEFAULT
/^\s*ALTER TABLE .* ALTER COLUMN .* DROP DEFAULT/ { next }
# Salta SET statements all inizio (statement_timeout, lock_timeout, ecc.)
# ma solo se prima di qualsiasi CREATE
/^SET [a-z_]+ = / && !created_anything { next }
/^SELECT pg_catalog\.set_config/ && !created_anything { next }
# Salta commenti di riga pg_dump (iniziano con --)
/^--/ { next }
# Rimuovi righe vuote consecutive (tieni al max una)
/^[[:space:]]*$/ {
    if (!prev_blank) print ""
    prev_blank = 1
    next
}
# Replace OWNER TO dscu with OWNER TO postgres.
# dscu is the dev DB user; containers use dsc_{slug} (created by entrypoint.sh).
# All objects owned by postgres (superuser); apply_least_privilege_grants()
# handles granting DML to dsc_{slug} and transferring 14 wipe table ownership.
/OWNER TO dscu/ { sub(/OWNER TO dscu/, "OWNER TO postgres") }
{ prev_blank = 0; created_anything = 1; print }
' "$DUMP_FILE" > "$OUTPUT"

echo "[generate_setup_db] Finito. Dimensione: $(wc -c < "$OUTPUT") bytes, $(wc -l < "$OUTPUT") righe"
echo "[generate_setup_db] Prime 5 righe:"
head -5 "$OUTPUT" | sed 's/^/  /'
echo "[generate_setup_db] Verifica: nessun DROP rimasto:"
if grep -ciE '^\s*DROP (TRIGGER|INDEX|TABLE|SEQUENCE|FUNCTION|TYPE|VIEW|SCHEMA) ' "$OUTPUT" > /dev/null; then
    echo "  ATTENZIONE: trovate istruzioni DROP — controllare"
else
    echo "  OK — nessuna istruzione DROP"
fi