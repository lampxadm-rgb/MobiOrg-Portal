# =============================================================================
# DSC Bot — Image (Python 3 + discord.py + aiohttp)
# =============================================================================
# Il bot unico multi-guild. Un solo container, raggiunge tutte le istanze
# org via rete interna dsc-net.
#
# Build (sull'host, una volta sola):
#   docker build -t dsc-bot:latest -f /var/www/dsc_new/portal/docker/bot.Dockerfile /var/www/dsc_new/portal/docker/
# =============================================================================

FROM python:3.12-slim

ENV DEBIAN_FRONTEND=noninteractive
ENV PYTHONUNBUFFERED=1

# ---------------------------------------------------------------------------
# 1) Pacchetti di sistema minimi
# ---------------------------------------------------------------------------
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        curl \
        ca-certificates \
        openssh-client \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# 2) Directory di lavoro: /opt/bot contiene il codice del bot
# ---------------------------------------------------------------------------
RUN mkdir -p /opt/bot /var/log/dsc
WORKDIR /opt/bot

# ---------------------------------------------------------------------------
# 3) Utente non-root
# ---------------------------------------------------------------------------
RUN useradd -m -u 1001 -s /bin/bash dscbot

# ---------------------------------------------------------------------------
# 4) Clona/aggiorna il codice del bot al primo avvio.
#    Il requirements.txt viene installato durante la build.
#    Per aggiornare il codice, ricostruire l'immagine o git pull manuale.
# ---------------------------------------------------------------------------
COPY bot-entrypoint.sh /usr/local/bin/bot-entrypoint.sh
RUN chmod +x /usr/local/bin/bot-entrypoint.sh

# ---------------------------------------------------------------------------
# 5) Healthcheck (il bot espone un webserver aiohttp su BOT_PORT)
# ---------------------------------------------------------------------------
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
    CMD curl -f http://localhost:${BOT_PORT:-8081}/status || exit 1

ENTRYPOINT ["/usr/local/bin/bot-entrypoint.sh"]

# Docker sends SIGINT (like Ctrl+C) on stop/restart instead of the default SIGTERM.
# dsc_portal.py handles KeyboardInterrupt (raised by SIGINT) to trigger graceful
# shutdown (close Discord WS → stop background loops → drain tasks → cleanup).
# This mirrors the host systemd unit's KillSignal=SIGINT.
STOPSIGNAL SIGINT