FROM php:8.2-apache

# ZipArchive (website ZIP upload ke liye zaroori)
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev \
 && docker-php-ext-install zip \
 && rm -rf /var/lib/apt/lists/*

# Upload limits; PHP errors Apache error log -> Railway Logs me dikhte hain
RUN printf "upload_max_filesize=100M\npost_max_size=105M\nmemory_limit=256M\nmax_execution_time=300\ndisplay_errors=Off\nlog_errors=On\n" \
    > /usr/local/etc/php/conf.d/app.ini \
 && a2enmod rewrite headers >/dev/null 2>&1 || true

ENV DB_FILE=/data/database.db
ENV KEYGATE_DB=/data/keygate.db

# Poori repo copy karo, phir FileSharePro / start.sh / apache-security.conf
# khud dhoondh lo (chahe repo root me ho ya kisi sub-folder me, chahe naam ka case alag ho).
COPY . /src/

RUN set -eux; \
    APP_DIR="$(find /src -type d -iname 'FileSharePro' | head -n 1)"; \
    [ -n "$APP_DIR" ] || { echo "ERROR: FileSharePro folder repo me nahi mila. GitHub me folder upload karo."; ls -R /src | head -50; exit 1; }; \
    START_SH="$(find /src -type f -name 'start.sh' | head -n 1)"; \
    [ -n "$START_SH" ] || { echo "ERROR: start.sh repo me nahi mili."; exit 1; }; \
    SEC_CONF="$(find /src -type f -name 'apache-security.conf' | head -n 1)"; \
    [ -n "$SEC_CONF" ] || { echo "ERROR: apache-security.conf repo me nahi mili."; exit 1; }; \
    cp -a "$APP_DIR"/. /var/www/html/; \
    cp "$SEC_CONF" /etc/apache2/conf-available/app-security.conf; \
    cp "$START_SH" /start.sh; \
    sed -i 's/\r$//' /start.sh; \
    chmod +x /start.sh; \
    rm -rf /var/www/html/uploads /src; \
    a2enconf app-security

EXPOSE 80
CMD ["/start.sh"]
