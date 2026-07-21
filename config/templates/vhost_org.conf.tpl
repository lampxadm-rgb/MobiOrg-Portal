# =============================================================================
# Vhost Apache template — Reverse proxy per un'istanza DSC di org
# =============================================================================
# Questo file è un TEMPLATE. Il portal lo compila per ogni org sostituendo
# i placeholder {SLUG}, {VHOST_DOMAIN}, {CONTAINER_IP}, {CERT_PATH}, {KEY_PATH}
# e lo scrive in /etc/apache2/sites-available/{slug}.dsc.mywire.org.conf
# poi: a2ensite {slug}.dsc.mywire.org && systemctl reload apache2
#
# NOTA: il certificato è un SAN multi-dominio espanso con certbot --expand.
# Tutti i vhost usano lo stesso cert (che copre tutti i sottodomini elencati).
# =============================================================================

<VirtualHost *:443>
    ServerName {VHOST_DOMAIN}
    ServerAdmin webmaster@{VHOST_DOMAIN}

    # --- SSL (cert multi-dominio esistente, espanso con certbot --expand) ---
    SSLEngine on
    SSLCertificateFile      {CERT_PATH}
    SSLCertificateKeyFile   {KEY_PATH}
    # SSLCertificateChainFile {CHAIN_PATH}

    # --- Reverse proxy verso il container dell'istanza ---
    # {CONTAINER_IP} è l'IP del container sulla rete dsc-net
    ProxyPreserveHost On
    ProxyRequests Off
    ProxyPass        / http://{CONTAINER_IP}:80/
    ProxyPassReverse / http://{CONTAINER_IP}:80/

    # Forward del protocollo HTTPS al container (per redirect OAuth, ecc.)
    RequestHeader set X-Forwarded-Proto "https"
    RequestHeader set X-Forwarded-Port "443"

    # Nota: mod_proxy_http aggiunge automaticamente X-Forwarded-For con
    # l'IP reale del client. Il container usa mod_remoteip per riscrivere
    # REMOTE_ADDR da questo header (vedi entrypoint.sh + remoteip.conf).

    # --- ACME challenge (per certbot --expand HTTP-01) ---
    # Certbot usa /.well-known/acme-challenge/ per verificare il dominio.
    # Deve essere servito dall'host, non proxato al container.
    ProxyPass        /.well-known/acme-challenge/ !
    Alias /.well-known/acme-challenge/ /var/www/letsencrypt/.well-known/acme-challenge/

    # --- ModSecurity: l'esclusione per cropped_image (base64 data URI di Cropper.js)
    #     e' nel file globale CRS sull'host:
    #     /etc/apache2/modsecurity-crs/coreruleset-4.20.0/rules/REQUEST-900-EXCLUSION-RULES-BEFORE-CRS.conf
    #     (id:888010 — ruleRemoveTargetByTag=OWASP_CRS;ARGS:cropped_image)
    LimitRequestBody 10485760

    ErrorLog  ${APACHE_LOG_DIR}/{SLUG}-error.log
    CustomLog ${APACHE_LOG_DIR}/{SLUG}-access.log combined
</VirtualHost>

# --- Redirect HTTP → HTTPS ---
<VirtualHost *:80>
    ServerName {VHOST_DOMAIN}
    ServerAdmin webmaster@{VHOST_DOMAIN}

    # ACME challenge non viene redirectata (certbot ha bisogno di HTTP)
    Alias /.well-known/acme-challenge/ /var/www/letsencrypt/.well-known/acme-challenge/
    <Directory /var/www/letsencrypt/.well-known/acme-challenge/>
        Require all granted
    </Directory>

    # Tutto il resto → HTTPS
    RewriteEngine on
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [R=301,L]
</VirtualHost>