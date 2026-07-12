#!/bin/bash
# =============================================================================
# bot-entrypoint.sh — Script di avvio del container Bot unico
# =============================================================================
# Responsabilità:
#   1. Clona/aggiorna il codice bot/ dal repo GitHub (git clone o git pull)
#   2. pip install -r requirements.txt
#   3. Avvia il bot (python dsc_portal.py)
# =============================================================================
set -euo pipefail

DSC_REPO_URL="${DSC_REPO_URL:?DSC_REPO_URL non impostato}"
DSC_REPO_BRANCH="${DSC_REPO_BRANCH:-main}"
# Il bot usa un repo separato (MobiOrg-Bot) con una chiave SSH diversa
BOT_REPO_URL="${BOT_REPO_URL:-${DSC_REPO_URL}}"
BOT_REPO_BRANCH="${BOT_REPO_BRANCH:-${DSC_REPO_BRANCH}}"
BOT_DIR="/opt/bot"

log() {
    echo "[bot-entrypoint] $*"
}

# ---------------------------------------------------------------------------
# 0. Configura SSH per GitHub se la chiave è montata (repo privati)
# Usa alias Host (github-bot) come nel vecchio progetto, per supportare
# chiavi diverse per repo diversi sullo stesso host github.com
# ---------------------------------------------------------------------------
SSH_KEY="/etc/ssh/github_bot_key"
if [ -f "${SSH_KEY}" ]; then
    log "Configurazione autenticazione GitHub via SSH..."
    mkdir -p /root/.ssh /home/dscbot/.ssh
    cp "${SSH_KEY}" /root/.ssh/github_bot_key
    cp "${SSH_KEY}" /home/dscbot/.ssh/github_bot_key
    chmod 600 /root/.ssh/github_bot_key /home/dscbot/.ssh/github_bot_key
    chown dscbot:dscbot /home/dscbot/.ssh/github_bot_key
    ssh-keyscan -t ed25519 github.com > /root/.ssh/known_hosts 2>/dev/null
    cp /root/.ssh/known_hosts /home/dscbot/.ssh/known_hosts
    chown dscbot:dscbot /home/dscbot/.ssh/known_hosts
    cat > /root/.ssh/config <<'SSHEOF'
Host github-bot
    HostName github.com
    User git
    IdentityFile ~/.ssh/github_bot_key
    StrictHostKeyChecking no
    UserKnownHostsFile /dev/null
    LogLevel ERROR
    AddressFamily inet
    IPQoS throughput
    ServerAliveInterval 30
    ServerAliveCountMax 5
SSHEOF
    cp /root/.ssh/config /home/dscbot/.ssh/config
    chown dscbot:dscbot /home/dscbot/.ssh/config
    chmod 600 /root/.ssh/config /home/dscbot/.ssh/config
    # Converte URL HTTPS → SSH con alias Host
    BOT_REPO_URL_SSH=$(echo "${BOT_REPO_URL}" | sed 's|https://github.com/|git@github-bot:|')
    BOT_REPO_URL="${BOT_REPO_URL_SSH}"
    log "Bot repo URL convertito a SSH (alias github-bot): ${BOT_REPO_URL}"
fi

# ---------------------------------------------------------------------------
# 1. Clona/aggiorna il codice dal repo
# ---------------------------------------------------------------------------
if [ ! -d "${BOT_DIR}/.git" ]; then
    log "Primo avvio: git clone del repo ${BOT_REPO_URL} (branch ${BOT_REPO_BRANCH})..."
    cd /tmp
    # core.compression=0: evita "fetch-pack: unexpected disconnect while reading sideband packet"
    git -c core.compression=0 clone --branch "${BOT_REPO_BRANCH}" --depth 1 "${BOT_REPO_URL}" repo_clone
    # Copia solo la cartella bot/
    cp -a repo_clone/bot/. "${BOT_DIR}/"
    cp -a repo_clone/bot/.env.example "${BOT_DIR}/.env.example" 2>/dev/null || true
    rm -rf repo_clone
    cd "${BOT_DIR}"
    log "Bot clonato in ${BOT_DIR}"
else
    log "Aggiornamento codice bot: git pull..."
    cd "${BOT_DIR}"
    git -c core.compression=0 fetch --all
    git reset --hard "origin/${BOT_REPO_BRANCH}"
    log "Codice bot aggiornato"
fi

chown -R dscbot:dscbot "${BOT_DIR}"

# ---------------------------------------------------------------------------
# 2. pip install dipendenze
# ---------------------------------------------------------------------------
if [ -f "${BOT_DIR}/requirements.txt" ]; then
    log "pip install -r requirements.txt..."
    su -s /bin/bash dscbot -c "pip install --no-cache-dir -r ${BOT_DIR}/requirements.txt" || {
        log "WARNING: pip install fallito, continuo comunque"
    }
fi

# ---------------------------------------------------------------------------
# 3. Verifica variabili critiche
# ---------------------------------------------------------------------------
DISCORD_TOKEN="${DISCORD_TOKEN:?DISCORD_TOKEN non impostato}"
log "Avvio bot (token presente, lunghezza ${#DISCORD_TOKEN} chars)"

# ---------------------------------------------------------------------------
# 4. Avvia il bot
# ---------------------------------------------------------------------------
cd "${BOT_DIR}"
exec su -s /bin/bash dscbot -c "python dsc_portal.py"