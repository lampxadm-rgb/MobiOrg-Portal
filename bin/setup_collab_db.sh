#!/usr/bin/env bash
# ============================================================================
# setup_collab_db.sh — Create the collab_db database and apply the schema.
#
# Usage:
#   sudo bash portal/bin/setup_collab_db.sh
#
# This script creates the collab_db database (if it does not exist) on the
# host PostgreSQL instance and applies the collab_schema.sql migration.
# It reuses the existing `portal` role (same as uex_db) for access.
#
# Idempotent: safe to run multiple times (uses CREATE DATABASE IF NOT EXISTS
# equivalent via psql check, and schema uses IF NOT EXISTS).
# ============================================================================

set -euo pipefail

DB_NAME="collab_db"
SCHEMA_FILE="$(dirname "$0")/../migration/collab_schema.sql"

if [ ! -f "$SCHEMA_FILE" ]; then
    echo "ERROR: Schema file not found: $SCHEMA_FILE"
    exit 1
fi

echo "Checking if database '$DB_NAME' exists..."
DB_EXISTS=$(sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='$DB_NAME'" 2>/dev/null || echo "")

if [ "$DB_EXISTS" != "1" ]; then
    echo "Creating database '$DB_NAME'..."
    sudo -u postgres createdb "$DB_NAME"
    echo "Database '$DB_NAME' created."
else
    echo "Database '$DB_NAME' already exists."
fi

echo "Applying schema from $SCHEMA_FILE..."
sudo -u postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$SCHEMA_FILE"

# Apply event sharing schema (extension to the base collab schema)
EVENT_SHARES_FILE="$(dirname "$0")/../migration/collab_event_shares.sql"
if [ -f "$EVENT_SHARES_FILE" ]; then
    echo "Applying event shares schema from $EVENT_SHARES_FILE..."
    sudo -u postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$EVENT_SHARES_FILE"
else
    echo "WARNING: Event shares schema not found: $EVENT_SHARES_FILE (skipping)"
fi

# Apply cross-org trading schema (extension to the base collab schema)
TRADING_FILE="$(dirname "$0")/../migration/collab_trading.sql"
if [ -f "$TRADING_FILE" ]; then
    echo "Applying cross-org trading schema from $TRADING_FILE..."
    sudo -u postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$TRADING_FILE"
else
    echo "WARNING: Trading schema not found: $TRADING_FILE (skipping)"
fi

# Apply trade independent confirmations (auec_confirmed / receipt_confirmed flags)
TRADE_CONFIRMATIONS_FILE="$(dirname "$0")/../migration/collab_trade_independent_confirmations.sql"
if [ -f "$TRADE_CONFIRMATIONS_FILE" ]; then
    echo "Applying trade confirmations schema from $TRADE_CONFIRMATIONS_FILE..."
    sudo -u postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$TRADE_CONFIRMATIONS_FILE"
else
    echo "WARNING: Trade confirmations schema not found: $TRADE_CONFIRMATIONS_FILE (skipping)"
fi

# Apply trade order items (multi-item / cart orders)
TRADE_ITEMS_FILE="$(dirname "$0")/../migration/collab_trade_order_items.sql"
if [ -f "$TRADE_ITEMS_FILE" ]; then
    echo "Applying trade order items schema from $TRADE_ITEMS_FILE..."
    sudo -u postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$TRADE_ITEMS_FILE"
else
    echo "WARNING: Trade order items schema not found: $TRADE_ITEMS_FILE (skipping)"
fi

echo ""
echo "Done. collab_db is ready."
echo "Ensure portal/.env has COLLAB_DB_NAME=collab_db (falls back to DB_* for host/user/password)."