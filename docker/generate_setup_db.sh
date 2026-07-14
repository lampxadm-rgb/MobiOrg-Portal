#!/bin/bash
# =============================================================================
# generate_setup_db.sh — Produce setup_db.sql (schema pulito) da dump_schema.sql
# =============================================================================
# Lo script legge dump_schema.sql (prodotto da pg_dump --schema-only --clean --if-exists)
# e rimuove tutte le istruzioni non necessarie per l'inizializzazione di un DB nuovo:
#   - DROP CONSTRAINT / DROP INDEX / DROP TABLE / DROP SEQUENCE / DROP FUNCTION / DROP TYPE
#     (non servono: il DB è vuoto al primo avvio)
#   - ALTER TABLE ... DROP CONSTRAINT
#   - ALTER TABLE ... ALTER COLUMN ... DROP DEFAULT
#   - \restrict / \unrestrict (meta-comandi psql non validi in tutte le versioni)
#   - righe vuote ripetute
#
# Output: setup_db.sql pronto per essere eseguito su un DB vuoto.
#
# Uso:
#   cd /var/www/dsc_new/portal/docker
#   ./generate_setup_db.sh
#   # oppure con path personalizzati:
#   ./generate_setup_db.sh input.sql output.sql
# =============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
INPUT="${1:-${SCRIPT_DIR}/dump_schema.sql}"
OUTPUT="${2:-${SCRIPT_DIR}/setup_db.sql}"

if [ ! -f "$INPUT" ]; then
    echo "ERROR: file di input non trovato: $INPUT" >&2
    exit 1
fi

echo "[generate_setup_db] Leggo: $INPUT"
echo "[generate_setup_db] Scrivo: $OUTPUT"

# Pattern da rimuovere (linee intere):
#   \restrict ...        → meta-comando psql non standard
#   \unrestrict ...      → meta-comando psql non standard
#   ALTER TABLE ... DROP CONSTRAINT ...  → il DB è nuovo, non serve droppare
#   ALTER TABLE ... ALTER COLUMN ... DROP DEFAULT → idem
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
# Single-line DROP statements
/^\s*DROP (TRIGGER|INDEX|TABLE|SEQUENCE|FUNCTION|TYPE|VIEW) / { next }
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
{ prev_blank = 0; created_anything = 1; print }
' "$INPUT" > "$OUTPUT"

echo "[generate_setup_db] Finito. Dimensione: $(wc -c < "$OUTPUT") bytes, $(wc -l < "$OUTPUT") righe"
echo "[generate_setup_db] Prime 5 righe:"
head -5 "$OUTPUT" | sed 's/^/  /'
echo "[generate_setup_db] Verifica: nessun DROP rimasto:"
if grep -ciE '^\s*DROP (TRIGGER|INDEX|TABLE|SEQUENCE|FUNCTION|TYPE|VIEW) ' "$OUTPUT" > /dev/null; then
    echo "  ATTENZIONE: trovate istruzioni DROP — controllare"
else
    echo "  OK — nessuna istruzione DROP"
fi