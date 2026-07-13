# =============================================================================
# DSC Instance — Base Image (Apache + PHP 8.4 + PostgreSQL 17 + git + composer)
# =============================================================================
# Questa immagine viene buildata UNA sola volta. Ogni org avvia un container
# da questa immagine. Il codice html/ viene scaricato dal repo GitHub al
# primo avvio del container (git clone) e aggiornato con git pull.
#
# Build (sull'host, una volta sola):
#   docker build -t dsc-instance:base /var/www/dsc_new/portal/docker/
# =============================================================================

FROM debian:trixie

# Evita prompt interattivi durante apt
ENV DEBIAN_FRONTEND=noninteractive

# ---------------------------------------------------------------------------
# 1) Pacchetti di sistema: Apache, PHP 8.4 + estensioni, PostgreSQL 17, git,
#    composer, supervisord (process manager), cron, sudo
# ---------------------------------------------------------------------------
RUN apt-get update && apt-get install -y --no-install-recommends \
        apache2 \
        libapache2-mod-php \
        php8.4 \
        php8.4-pgsql \
        php8.4-mbstring \
        php8.4-curl \
        php8.4-gd \
        php8.4-bcmath \
        php8.4-intl \
        php8.4-xml \
        php8.4-zip \
        postgresql-17 \
        postgresql-client-17 \
        git \
        openssh-client \
        composer \
        supervisor \
        cron \
        sudo \
        ca-certificates \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# 2) Configurazione Apache
#    - abilita mod_rewrite (necessario per il .htaccess di html/)
#    - ServerName default (evita warning)
#    - espone la porta 80 (sito pubblico) e 81 (API bot, rete interna dsc-net)
# ---------------------------------------------------------------------------
RUN a2enmod rewrite proxy proxy_http ssl headers \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

EXPOSE 80 81

# ---------------------------------------------------------------------------
# 3) Directory di lavoro: /var/www/html è dove verrà clonato il repo.
#    Il volume persistente verrà montato qui (contiene il codice + vendor).
# ---------------------------------------------------------------------------
RUN mkdir -p /var/www/html /var/log/supervisor /var/www/scripts
WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# 4) Utente non-root per git clone (evita permessi sbagliati su Apache)
#    'dsc' uid 1000, nel gruppo www-data
# ---------------------------------------------------------------------------
RUN useradd -m -u 1000 -G www-data dsc

# ---------------------------------------------------------------------------
# 5) Configurazione PostgreSQL (locale al container)
#    - cluster già inizializzato dal pacchetto Debian
#    - permette connessioni locali via socket + TCP 127.0.0.1
# ---------------------------------------------------------------------------
RUN pg_createcluster 17 main --start 2>/dev/null || true
# password di default per il superuser 'postgres' (verrà cambiata per-org via env)
# La configurazione pg_hba viene gestita dall'entrypoint in base a DB_USER/DB_PASSWORD

# ---------------------------------------------------------------------------
# 6) Supervisord config — avvia PostgreSQL + Apache + cron nel container
# ---------------------------------------------------------------------------
COPY supervisord.conf /etc/supervisor/conf.d/dsc.conf

# ---------------------------------------------------------------------------
# 7) Script di avvio del container (entrypoint)
#    - git clone (se cartella vuota) o git pull (aggiornamento)
#    - composer install
#    - crea DB + utente + esegue migration setup_*.sql
#    - avvia servizi via supervisord
# ---------------------------------------------------------------------------
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# ---------------------------------------------------------------------------
# 8) Script di init DB (eseguito dall'entrypoint)
#    Esegue i file setup_*.sql in ordine per creare lo schema base
# ---------------------------------------------------------------------------
COPY init-db.sh /usr/local/bin/init-db.sh
RUN chmod +x /usr/local/bin/init-db.sh

# ---------------------------------------------------------------------------
# 9) Cron jobs DSC (event_notification + wipe_check)
#    Il crontab viene generato dall'entrypoint in base ai path reali
# ---------------------------------------------------------------------------
COPY dsc-cron /etc/cron.d/dsc-cron
RUN chmod 0644 /etc/cron.d/dsc-cron && \
    echo "" >> /etc/cron.d/dsc-cron && \
    crontab /etc/cron.d/dsc-cron

# ---------------------------------------------------------------------------
# 10) Healthcheck (verifica che Apache risponda)
# ---------------------------------------------------------------------------
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]