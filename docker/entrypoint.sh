#!/bin/bash
# =============================================================================
# entrypoint.sh — Script di avvio del container DSC (una istanza per org)
# =============================================================================
# Responsabilità (in ordine):
#   1. Clona/aggiorna il codice html/ dal repo GitHub (git clone o git pull)
#   2. Esegue composer install
#   3. Configura PostgreSQL (utente + DB per questa org)
#   4. Esegue le migration setup_*.sql (se il DB è nuovo)
#   5. Configura Apache (DocumentRoot → /var/www/html/public)
#   6. Avvia supervisord (PG + Apache + cron)
# =============================================================================
set -uo pipefail

# ---------------------------------------------------------------------------
# Variabili d'ambiente (iniettate dal docker-compose generato dal portal)
# ---------------------------------------------------------------------------
DSC_REPO_URL="${DSC_REPO_URL:?DSC_REPO_URL non impostato}"
DSC_REPO_BRANCH="${DSC_REPO_BRANCH:-main}"
DB_NAME="${DB_NAME:?DB_NAME non impostato}"
DB_USER="${DB_USER:?DB_USER non impostato}"
DB_PASSWORD="${DB_PASSWORD:?DB_PASSWORD non impostato}"
ORG_SLUG="${ORG_SLUG:-default}"
ORG_TIMEZONE="${ORG_TIMEZONE:-Europe/Rome}"
# DISCORD_CLIENT_ID, DISCORD_CLIENT_SECRET, BOT_SECRET, ORG_DISCORD_GUILD_ID, ecc.
# vengono scritti dall'entrypoint nel file .env di html/

HTML_DIR="/var/www/html"
SETUP_DB_FILE="/usr/local/share/setup_db.sql"
ENV_FILE="${HTML_DIR}/.env"

log() {
    echo "[entrypoint] $*"
}

# ---------------------------------------------------------------------------
# 1. Clona/aggiorna il codice dal repo GitHub
# ---------------------------------------------------------------------------
clone_or_pull_repo() {
    # Configura SSH per GitHub se la chiave è montata (repo privati)
    # Usa alias Host (github-portal) come nel vecchio progetto, per supportare
    # chiavi diverse per repo diversi sullo stesso host github.com
    SSH_KEY="/etc/ssh/github_key"
    if [ -f "${SSH_KEY}" ]; then
        log "Configurazione autenticazione GitHub via SSH..."
        mkdir -p /root/.ssh /home/dsc/.ssh
        cp "${SSH_KEY}" /root/.ssh/github_key
        cp "${SSH_KEY}" /home/dsc/.ssh/github_key
        chmod 600 /root/.ssh/github_key /home/dsc/.ssh/github_key
        chown dsc:dsc /home/dsc/.ssh/github_key
        # known_hosts per github.com
        ssh-keyscan -t ed25519 github.com > /root/.ssh/known_hosts 2>/dev/null
        cp /root/.ssh/known_hosts /home/dsc/.ssh/known_hosts
        chown dsc:dsc /home/dsc/.ssh/known_hosts
        # SSH config: alias github-portal → github.com porta 22 (come nel vecchio progetto)
        # UserKnownHostsFile /dev/null: evita blocchi su fingerprint/conferma interattiva
        cat > /root/.ssh/config <<'SSHEOF'
Host github-portal
    HostName github.com
    User git
    IdentityFile ~/.ssh/github_key
    StrictHostKeyChecking no
    UserKnownHostsFile /dev/null
    LogLevel ERROR
    AddressFamily inet
    IPQoS throughput
    ServerAliveInterval 30
    ServerAliveCountMax 5
SSHEOF
        cp /root/.ssh/config /home/dsc/.ssh/config
        chown dsc:dsc /home/dsc/.ssh/config
        chmod 600 /root/.ssh/config /home/dsc/.ssh/config
        # Riscrive l'URL HTTPS → SSH con alias Host
        # https://github.com/user/repo.git → git@github-portal:user/repo.git
        DSC_REPO_URL_SSH=$(echo "${DSC_REPO_URL}" | sed 's|https://github.com/|git@github-portal:|')
        DSC_REPO_URL="${DSC_REPO_URL_SSH}"
        log "Repo URL convertito a SSH (alias github-portal): ${DSC_REPO_URL}"
    fi

    if [ ! -d "${HTML_DIR}/.git" ]; then
        log "Primo avvio: git clone del repo ${DSC_REPO_URL} (branch ${DSC_REPO_BRANCH})..."
        # Clona in directory temporanea poi sposta (evita conflitti con WORKDIR)
        cd /tmp
        # core.compression=0: evita "fetch-pack: unexpected disconnect while reading sideband packet"
        git -c core.compression=0 clone --branch "${DSC_REPO_BRANCH}" --depth 1 "${DSC_REPO_URL}" repo_clone
        # Copia il codice: se il repo ha html/ come sottodirectory, copia html/;
        # altrimenti copia tutto. In entrambi i casi copia anche migration/ se esiste.
        if [ -f "repo_clone/html/public/index.php" ]; then
            cp -a repo_clone/html/. "${HTML_DIR}/"
            # Copia anche migration/ dal root del repo se esiste
            if [ -d "repo_clone/migration" ]; then
                cp -a repo_clone/migration "${HTML_DIR}/migration"
            fi
        else
            cp -a repo_clone/. "${HTML_DIR}/"
        fi
        rm -rf repo_clone
        cd "${HTML_DIR}"
        log "Repo clonato in ${HTML_DIR}"
    else
        log "Aggiornamento codice: git pull..."
        cd "${HTML_DIR}"
        git config --global --add safe.directory "${HTML_DIR}" 2>/dev/null || true
        git -c core.compression=0 fetch --all
        git reset --hard "origin/${DSC_REPO_BRANCH}"
        log "Codice aggiornato"
    fi

    # Fix permessi: dsc owns i file, www-data può leggerli
    chown -R dsc:www-data "${HTML_DIR}"
    chmod -R g+r "${HTML_DIR}"
}

# ---------------------------------------------------------------------------
# 2. Composer install
# ---------------------------------------------------------------------------
run_composer() {
    if [ -f "${HTML_DIR}/composer.json" ]; then
        log "composer install..."
        cd "${HTML_DIR}"
        su -s /bin/bash dsc -c "composer install --no-dev --optimize-autoloader" || {
            log "WARNING: composer install fallito, continuo comunque"
        }
        chown -R dsc:www-data "${HTML_DIR}/vendor" 2>/dev/null || true
    fi
}

# ---------------------------------------------------------------------------
# 3. Genera il file .env di html/ con le variabili di questa org
#    Le variabili arrivano come env vars del container (da docker-compose)
# ---------------------------------------------------------------------------
write_env_file() {
    log "Scrittura ${ENV_FILE}..."
    cat > "${ENV_FILE}" <<EOF
# Generato automaticamente dal container DSC per org: ${ORG_SLUG}
# Non modificare manualmente — viene rigenerato ad ogni avvio del container.

DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASSWORD=${DB_PASSWORD}

DISCORD_CLIENT_ID=${DISCORD_CLIENT_ID:-}
DISCORD_CLIENT_SECRET=${DISCORD_CLIENT_SECRET:-}
DISCORD_REDIRECT_URI=${DISCORD_REDIRECT_URI:-}

REGISTER_SECRET=${BOT_SECRET:-}

DISCORD_BOT_HOST=${DISCORD_BOT_HOST:-bot}
DISCORD_BOT_PORT=${DISCORD_BOT_PORT:-8081}
# Porta interna del vhost Apache dedicato alle API bot ( rete interna dsc-net )
# Il port guard di html/public/index.php confronta SERVER_PORT con PORTAL_PORT:
#   - richiesta pubblica (reverse proxy host:443 -> container:80) -> 80 != 81 -> bot routes bloccate
#   - richiesta bot (container:81) -> 81 == 81 -> bot routes permesse
PORTAL_PORT=81

WEB_PUSH_MAIL=${WEB_PUSH_MAIL:-mailto:admin@dsc.com}
VAPID_PUBLIC_KEY=${VAPID_PUBLIC_KEY:-}
VAPID_PRIVATE_KEY=${VAPID_PRIVATE_KEY:-}

ORG_DISCORD_GUILD_ID=${ORG_DISCORD_GUILD_ID:-}

# --- SSO (Centralized OAuth via Portal) ---
# PORTAL_URL: the portal's public HTTPS URL (browser redirects for SSO login)
PORTAL_URL=${PORTAL_URL:-}
# ORG_SLUG: this org's slug (used in SSO consume request for org identity binding)
ORG_SLUG=${ORG_SLUG:-}
# ORG_NAME: the org's display name (from Star Citizen API at registration)
# Quoted: org names may contain spaces (e.g. "Star Fleet Orion"); unquoted
# values with spaces break phpdotenv parsing (Dotenv\\Exception\InvalidFileException).
ORG_NAME="${ORG_NAME:-}"
# STAR_CITIZEN_API_ID: API key for Star Citizen API (homepage generation, branding)
STAR_CITIZEN_API_ID=${STAR_CITIZEN_API_ID:-}
# BASE_DOMAIN: full public domain of this org instance ({slug}.{portal BASE_DOMAIN})
BASE_DOMAIN=${BASE_DOMAIN:-}

# --- Registry API (portal, reached locally via Docker gateway) ---
# REGISTRY_URL: local Docker gateway URL for SSO token consume + bot routing
# REGISTRY_API_KEY: shared secret for X-REGISTRY-KEY header auth
REGISTRY_URL=${REGISTRY_URL:-}
REGISTRY_API_KEY=${REGISTRY_API_KEY:-}

# --- Timezone (per-org, configured at registration) ---
TIMEZONE=${ORG_TIMEZONE:-Europe/Rome}
EOF
    chown dsc:www-data "${ENV_FILE}"
    chmod 640 "${ENV_FILE}"
}

# ---------------------------------------------------------------------------
# 4. PostgreSQL: crea utente + DB per questa org, esegue migration
# ---------------------------------------------------------------------------
setup_database() {
    log "Configurazione PostgreSQL..."
    
    # Se il volume PG è vuoto (primo avvio), inizializza il cluster
    PG_DATA="/var/lib/postgresql/17/main"
    if [ ! -f "${PG_DATA}/PG_VERSION" ]; then
        log "Inizializzazione cluster PostgreSQL (volume vuoto)..."
        mkdir -p "${PG_DATA}"
        chown postgres:postgres "${PG_DATA}"
        chmod 700 "${PG_DATA}"
        su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/initdb -D ${PG_DATA} --auth-local peer --auth-host scram-sha-256 --no-instructions"
        # Genera postgresql.conf minimo
        su -s /bin/bash postgres -c "cat >> ${PG_DATA}/postgresql.conf" <<'PGCONF'
listen_addresses = 'localhost'
unix_socket_directories = '/var/run/postgresql'
PGCONF
    fi

    # Assicurati che la dir del socket esista
    mkdir -p /var/run/postgresql
    chown postgres:postgres /var/run/postgresql

    # Avvia PG temporaneamente per creare utente/DB
    log "Avvio PostgreSQL temporaneo..."
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main -l /tmp/pg-init.log -o '-c config_file=/etc/postgresql/17/main/postgresql.conf' start" 2>&1 || true
    sleep 5

    # Crea utente se non esiste, e comunque sincronizza la password
    # (la password potrebbe essere cambiata nel docker-compose/.env)
    su -s /bin/bash postgres -c "psql -tAc \"SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'\"" | grep -q 1 || \
        su -s /bin/bash postgres -c "psql -c \"CREATE USER ${DB_USER} WITH PASSWORD '${DB_PASSWORD}';\""
    su -s /bin/bash postgres -c "psql -c \"ALTER USER ${DB_USER} WITH PASSWORD '${DB_PASSWORD}';\""

    # Crea DB se non esiste
    su -s /bin/bash postgres -c "psql -tAc \"SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'\"" | grep -q 1 || \
        su -s /bin/bash postgres -c "createdb -O ${DB_USER} ${DB_NAME}"

    # Grant
    su -s /bin/bash postgres -c "psql -c \"ALTER DATABASE ${DB_NAME} OWNER TO ${DB_USER};\""
    # USAGE only (no CREATE): l'app non fa DDL a runtime. I grant DML/sequenze
    # sono applicati da apply_least_privilege_grants() dopo init-db.sh.
    su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"GRANT USAGE ON SCHEMA public TO ${DB_USER};\""

    # Esegue setup_db.sql se il DB è vuoto (0 tabelle = nuovo)
    TABLE_COUNT=$(su -s /bin/bash postgres -c "psql -d ${DB_NAME} -tAc \"SELECT count(*) FROM information_schema.tables WHERE table_schema='public'\"" 2>/dev/null | tr -d '[:space:]')
    TABLE_COUNT="${TABLE_COUNT:-0}"
    if [ "${TABLE_COUNT}" = "0" ] && [ -f "${SETUP_DB_FILE}" ]; then
        log "DB nuovo (0 tabelle) — esecuzione setup_db.sql..."
        /usr/local/bin/init-db.sh

        # First-boot: populate Star Citizen org members roster from the SC API
        if [ -f "/var/www/html/cron/sc_members_sync.php" ]; then
            log "First-boot: sincronizzazione rosa org Star Citizen..."
            su -s /bin/bash www-data -c "cd /var/www/html && /usr/bin/php cron/sc_members_sync.php" 2>&1 || true
        fi
    else
        log "DB già inizializzato (${TABLE_COUNT} tabelle) — setup saltato"
    fi

    # Configura pg_hba per allow TCP locale con password
    PG_HBA="/etc/postgresql/17/main/pg_hba.conf"
    if ! grep -q "host.*${DB_NAME}.*${DB_USER}.*md5" "${PG_HBA}" 2>/dev/null; then
        echo "host    ${DB_NAME}    ${DB_USER}    127.0.0.1/32    md5" >> "${PG_HBA}"
        echo "host    ${DB_NAME}    ${DB_USER}    ::1/128         md5" >> "${PG_HBA}"
    fi

    # Ferma PG temporaneo (supervisord lo riavvierà)
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main stop" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# 4a. Re-applica i least-privilege grants ad ogni boot
# ---------------------------------------------------------------------------
# Deve girare DOPO setup_database/init-db (che crea le tabelle) e DOPO
# run_db_update (che può creare nuove tabelle). Idempotente: GRANT/REVOKE
# e ALTER SEQUENCE OWNER sono no-op se già nello stato desiderato.
# ---------------------------------------------------------------------------
apply_least_privilege_grants() {
    log "Re-applicazione least-privilege grants a ${DB_USER}..."

    # Avvia PG temporaneamente (setup_database/run_db_update lo hanno fermato)
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main -l /tmp/pg-grants.log -o '-c config_file=/etc/postgresql/17/main/postgresql.conf' start" 2>&1 || true
    sleep 3

    # Tabelle truncate da WipeService.php
    local WIPE_TABLES="bank_transactions, operations, asset_logs, user_credits, discord_event_assignments, discord_event_signups, discord_event_squad_members, discord_event_squads, discord_events, notifications, system_logs, user_sessions, login_security, assets"

    su -s /bin/bash postgres -c "psql -d ${DB_NAME}" <<EOF
-- DML su tutte le tabelle (incluso quelle nuove da update_db.sql)
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ${DB_USER};

-- Sequenze: USAGE + SELECT
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ${DB_USER};

-- TRUNCATE solo sulle 14 tabelle wipe
GRANT TRUNCATE ON TABLE ${WIPE_TABLES} TO ${DB_USER};

-- Default privileges: future tabelle/sequenze create da postgres
ALTER DEFAULT PRIVILEGES FOR ROLE postgres GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${DB_USER};
ALTER DEFAULT PRIVILEGES FOR ROLE postgres GRANT USAGE, SELECT ON SEQUENCES TO ${DB_USER};

-- Reset privilegi schema: USAGE only (no CREATE)
REVOKE ALL ON SCHEMA public FROM ${DB_USER};
GRANT USAGE ON SCHEMA public TO ${DB_USER};

-- Schema archive: DML su tabelle archive_* + db_backups (no TRUNCATE)
GRANT USAGE ON SCHEMA archive TO ${DB_USER};
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA archive TO ${DB_USER};
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA archive
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${DB_USER};

-- Trasferisci ownership delle 14 tabelle wipe all'app user.
-- Questo trasferisce automaticamente anche la ownership delle sequenze
-- collegate (IDENTITY/serial), necessario per TRUNCATE ... RESTART IDENTITY.
-- ALTER SEQUENCE ... OWNER non funziona su sequenze collegate a una tabella.
DO \$\$
DECLARE r RECORD;
BEGIN
  FOR r IN
    SELECT tablename FROM pg_tables
    WHERE schemaname = 'public'
      AND tablename IN ('bank_transactions','operations','asset_logs','user_credits',
      'discord_event_assignments','discord_event_signups','discord_event_squad_members',
      'discord_event_squads','discord_events','notifications','system_logs','user_sessions',
      'login_security','assets')
  LOOP
    EXECUTE format('ALTER TABLE %I OWNER TO ${DB_USER}', r.tablename);
  END LOOP;
END \$\$;
EOF

    # Ferma PG (supervisord lo riavvierà)
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main stop" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# 4b. Esegue update_db.sql se presente e non già applicato (update schema)
#     Il file viene copiato nell'immagine (portal/docker/update_db.sql).
#     Tracking via hash nella tabella _applied_db_updates — se il hash
#     cambia (nuovo contenuto), l'update viene ri-eseguito.
# ---------------------------------------------------------------------------
run_db_update() {
    local UPDATE_FILE="/usr/local/share/update_db.sql"
    local TRACKING_TABLE="_applied_db_updates"
    
    if [ ! -f "${UPDATE_FILE}" ]; then
        log "Nessun file update_db.sql trovato — salto update DB"
        return 0
    fi
    
    # Skip if file is empty or only comments/whitespace
    if [ ! -s "${UPDATE_FILE}" ] || ! grep -vE '^\s*(--|#|$)' "${UPDATE_FILE}" | grep -q .; then
        log "update_db.sql vuoto o solo commenti — salto update DB"
        return 0
    fi
    
    # Avvia PG temporaneamente (setup_database lo ha fermato)
    log "Avvio PostgreSQL per update DB..."
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main -l /tmp/pg-update.log -o '-c config_file=/etc/postgresql/17/main/postgresql.conf' start" 2>&1 || true
    sleep 3
    
    # Crea tabella di tracking se non esiste
    su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"CREATE TABLE IF NOT EXISTS ${TRACKING_TABLE} (id SERIAL PRIMARY KEY, filename TEXT NOT NULL, file_hash TEXT NOT NULL, applied_at TIMESTAMPTZ DEFAULT now());\"" 2>/dev/null || true
    
    # Calcola hash del file
    local FILE_HASH
    FILE_HASH=$(sha256sum "${UPDATE_FILE}" | awk '{print $1}')
    
    # Verifica se questo exact content è già stato applicato
    local ALREADY
    ALREADY=$(su -s /bin/bash postgres -c "psql -d ${DB_NAME} -tAc \"SELECT 1 FROM ${TRACKING_TABLE} WHERE filename = 'update_db.sql' AND file_hash = '${FILE_HASH}'\"" 2>/dev/null | tr -d '[:space:]')
    
    if [ "${ALREADY}" = "1" ]; then
        log "update_db.sql già applicato (hash ${FILE_HASH:0:12}...) — salto"
    else
        log "Esecuzione update_db.sql (hash ${FILE_HASH:0:12}...)..."
        if su -s /bin/bash postgres -c "psql -d ${DB_NAME} -v ON_ERROR_STOP=1 -f ${UPDATE_FILE}"; then
            su -s /bin/bash postgres -c "psql -d ${DB_NAME} -c \"INSERT INTO ${TRACKING_TABLE} (filename, file_hash) VALUES ('update_db.sql', '${FILE_HASH}');\"" 2>/dev/null
            log "update_db.sql applicato con successo"
        else
            log "ERROR: update_db.sql fallito — il DB potrebbe essere in stato inconsistente"
        fi
    fi
    
    # Ferma PG (supervisord lo riavvierà)
    su -s /bin/bash postgres -c "/usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/17/main stop" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# 5. Configura Apache: DocumentRoot → /var/www/html/public
# ---------------------------------------------------------------------------
setup_apache() {
    log "Configurazione Apache..."
    
    # Pulisci PID file e socket directory stale.
    # docker restart NON ricrea il container: il filesystem /var/run persiste,
    # quindi apache2.pid sopravvive contenente il PID del run precedente.
    # Supervisord avvia postgresql (priority=10) prima di Apache (priority=20):
    # se postgresql riceve lo stesso PID del file stale, Apache rifiuta di
    # partire ("httpd (pid X) already running") ed esce con status 0,
    # mandando Apache in FATAL state dopo i retry.
    rm -f /var/run/apache2/apache2.pid /var/run/apache2/*.pid 2>/dev/null
    rm -rf /var/run/apache2/socks 2>/dev/null
    mkdir -p /var/run/apache2/socks
    chown www-data:root /var/run/apache2/socks 2>/dev/null

    # Aggiunge la porta 81 per il vhost delle API bot ( rete interna dsc-net )
    if ! grep -q '^Listen 81' /etc/apache2/ports.conf 2>/dev/null; then
        echo 'Listen 81' >> /etc/apache2/ports.conf
    fi

    # Configura mod_remoteip per fidarsi del reverse proxy host (Docker gateway).
    # Il reverse proxy host (mod_proxy) inoltra le richieste al container sulla
    # rete dsc-net, aggiungendo X-Forwarded-For con l'IP reale del client.
    # Senza mod_remoteip, REMOTE_ADDR e' sempre 172.18.0.1 (Docker gateway),
    # rendendo inutilizzabili brute-force protection, IP logging, ecc.
    # RemoteIPTrustedProxy dice ad Apache di fidarsi dell'header X-Forwarded-For
    # solo quando la richiesta proviene da questi IP (il gateway Docker).
    # RemoteIPHeader e' messo nel vhost :80 (pubblico) e NON nel :81 (bot API),
    # per evitare spoofing sull'API bot interna.
    if ! grep -q 'RemoteIPTrustedProxy' /etc/apache2/conf-available/remoteip.conf 2>/dev/null; then
        cat > /etc/apache2/conf-available/remoteip.conf <<'RIPCONF'
# Trust X-Forwarded-For from the Docker gateway (host reverse proxy)
RemoteIPTrustedProxy 172.18.0.0/16
RIPCONF
        a2enconf remoteip
    fi
    
    # Sostituisci il vhost default con DocumentRoot corretto + vhost :81 per le API bot
    cat > /etc/apache2/sites-available/000-default.conf <<'EOF'
# Vhost pubblico (porta 80) — raggiungibile via reverse proxy host:443
# mod_remoteip riscrive REMOTE_ADDR dall'header X-Forwarded-For inviato dal
# reverse proxy host, ripristinando l'IP reale del client.
<VirtualHost *:80>
    DocumentRoot /var/www/html/public
    RemoteIPHeader X-Forwarded-For
    <Directory /var/www/html>
        AllowOverride All
        Require all granted
    </Directory>
    <Directory /var/www/html/public>
        AllowOverride All
        Require all granted
    </Directory>
    
    ErrorLog ${APACHE_LOG_DIR}/error.log
    CustomLog ${APACHE_LOG_DIR}/access.log combined
</VirtualHost>

# Vhost API bot (porta 81) — raggiungibile solo dalla rete interna dsc-net
# (dal container dsc-bot). NON esposto sull'host (nessun ports: mapping nel compose).
# Il bot non passa dal reverse proxy host, quindi X-Forwarded-For non e' presente:
# REMOTE_ADDR resta l'IP reale del container dsc-bot su dsc-net.
# RemoteIPHeader NON e' attivato qui (solo nel vhost :80) per evitare spoofing.
<VirtualHost *:81>
    DocumentRoot /var/www/html/public
    <Directory /var/www/html>
        AllowOverride All
        Require all granted
    </Directory>
    <Directory /var/www/html/public>
        AllowOverride All
        Require all granted
    </Directory>
    
    ErrorLog ${APACHE_LOG_DIR}/bot-error.log
    CustomLog ${APACHE_LOG_DIR}/bot-access.log combined
</VirtualHost>
EOF

    a2ensite 000-default.conf
}

# ---------------------------------------------------------------------------
# 6. Aggiorna i path del cron per i job DSC
# ---------------------------------------------------------------------------
setup_cron() {
    mkdir -p /var/log/cron
    chown www-data:www-data /var/log/cron 2>/dev/null
    if [ -f /etc/cron.d/dsc-cron ]; then
        # Sostituisci i placeholder con i path reali
        sed -i "s|__HTML_DIR__|${HTML_DIR}|g" /etc/cron.d/dsc-cron
        chmod 0644 /etc/cron.d/dsc-cron
        # Non usare `crontab` qui: il file in /etc/cron.d/ è già letto
        # nativamente dal daemon cron in formato system crontab (7 campi).
        # `crontab` lo caricarebbe nel crontab personale di root (6 campi)
        # interpretando la colonna user come comando -> job fallisce.
    fi
}

# ---------------------------------------------------------------------------
# Timezone Setup — configure system, PHP, and PostgreSQL timezone
# ---------------------------------------------------------------------------
setup_timezone() {
    local tz="${ORG_TIMEZONE:-Europe/Rome}"

    # Validate the timezone string
    if [ -f "/usr/share/zoneinfo/${tz}" ]; then
        ln -sf "/usr/share/zoneinfo/${tz}" /etc/localtime
        echo "${tz}" > /etc/timezone
        log "Timezone impostato: ${tz}"
    else
        log "WARNING: timezone '${tz}' non valido, uso Europe/Rome"
        ln -sf /usr/share/zoneinfo/Europe/Rome /etc/localtime
        echo "Europe/Rome" > /etc/timezone
    fi

    # PHP: set date.timezone + variables_order = EGPCS in all php.ini versions
    # variables_order = EGPCS ensures $_ENV is populated from the process
    # environment (Debian default GPCS omits E), which is required for
    # Dotenv\Dotenv::createImmutable() to work correctly with container env vars.
    for ini in $(find /etc/php -name php.ini -type f 2>/dev/null); do
        sed -i "s|;*date\.timezone.*|date.timezone = ${tz}|" "$ini"
        sed -i 's/variables_order[[:space:]]*=[[:space:]]*"\?GPCS"\?/variables_order = EGPCS/' "$ini"
    done

    # PostgreSQL: set timezone in postgresql.conf
    local pgconf="/etc/postgresql/17/main/postgresql.conf"
    if [ -f "$pgconf" ]; then
        sed -i "s|^timezone.*|timezone = '${tz}'|" "$pgconf"
        if ! grep -q "^timezone" "$pgconf"; then
            echo "timezone = '${tz}'" >> "$pgconf"
        fi
        log "PostgreSQL timezone impostato: ${tz}"
    fi
}

# ---------------------------------------------------------------------------
# MAIN
# ---------------------------------------------------------------------------
log "Avvio container DSC per org: ${ORG_SLUG}"

setup_timezone
clone_or_pull_repo
run_composer
write_env_file
setup_database
run_db_update      # apply schema updates if update_db.sql exists
apply_least_privilege_grants  # re-apply DML/TRUNCATE grants (idempotent)
setup_apache
setup_cron

log "Tutto pronto — avvio supervisord (PG + Apache + cron)"
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/dsc.conf