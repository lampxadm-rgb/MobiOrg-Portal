# =============================================================================
# Vhost Apache template — SUSPENDED state for an org instance
# =============================================================================
# Questo file è un TEMPLATE. Il portal lo compila per ogni org sospesa
# sostituendo i placeholder {SLUG}, {VHOST_DOMAIN}, {PORTAL_BASE_URL},
# {CERT_PATH}, {KEY_PATH} e lo scrive in
# /etc/apache2/sites-available/{slug}-suspended.conf
# poi: a2ensite {slug}-suspended && systemctl reload apache2
#
# Quando l'org è sospesa, il vhost normale ({slug}.conf) viene disabilitato
# e questo vhost fa redirect 302 alla pagina "Servizio Sospeso" sul portale.
# Il container Docker è anche fermato (docker stop), ma il redirect garantisce
# un UX pulito anche se il container non risponde.
# =============================================================================

<VirtualHost *:443>
    ServerName {VHOST_DOMAIN}
    ServerAdmin webmaster@{VHOST_DOMAIN}

    # --- SSL (stesso cert multi-dominio) ---
    SSLEngine on
    SSLCertificateFile      {CERT_PATH}
    SSLCertificateKeyFile   {KEY_PATH}

    # --- Redirect 302 alla pagina "Servizio Sospeso" sul portale ---
    # 302 (non 301) così i browser non cachano il redirect permanentemente;
    # quando l'org viene riattivata il vhost normale riprende il posto.
    Redirect 302 / {PORTAL_BASE_URL}/suspended?slug={SLUG}

    # --- ACME challenge (deve essere servita dall'host, non redirectata) ---
    ProxyPass        /.well-known/acme-challenge/ !
    Alias /.well-known/acme-challenge/ /var/www/letsencrypt/.well-known/acme-challenge/

    ErrorLog  ${APACHE_LOG_DIR}/{SLUG}-suspended-error.log
    CustomLog ${APACHE_LOG_DIR}/{SLUG}-suspended-access.log combined
</VirtualHost>

# --- Redirect HTTP → HTTPS (stesso del vhost normale) ---
<VirtualHost *:80>
    ServerName {VHOST_DOMAIN}
    ServerAdmin webmaster@{VHOST_DOMAIN}

    # ACME challenge non viene redirectata
    Alias /.well-known/acme-challenge/ /var/www/letsencrypt/.well-known/acme-challenge/
    <Directory /var/www/letsencrypt/.well-known/acme-challenge/>
        Require all granted
    </Directory>

    # Tutto il resto → HTTPS
    RewriteEngine on
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [R=301,L]
</VirtualHost>