FROM php:8.2-apache

# Python 3 (Telegram bots chalane ke liye)
RUN apt-get update && apt-get install -y --no-install-recommends python3 python3-pip ca-certificates \
 && rm -rf /var/lib/apt/lists/*

# Upload limits + errors Railway Logs me dikhein
RUN printf "upload_max_filesize=100M\npost_max_size=105M\nmemory_limit=256M\ndisplay_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\n" \
    > /usr/local/etc/php/conf.d/app.ini \
 && a2enmod rewrite headers

ENV DB_FILE=/data/database.db
ENV KEYGATE_DB=/data/keygate.db
ENV BOTDECK_DIR=/data/botdeck
ENV BOTRUN_DIR=/data/botrun

# Repo me files kisi bhi folder me hon, login.php / start.sh / supervisor.py khud dhundh lega
COPY . /app_src
RUN set -e; \
    L="$(find /app_src -name login.php | head -n 1)"; \
    [ -n "$L" ] || { echo "ERROR: login.php repo me nahi mila - saari files upload karo"; exit 1; }; \
    cp -r "$(dirname "$L")"/. /var/www/html/; \
    S="$(find /app_src -name start.sh | head -n 1)"; \
    [ -n "$S" ] || { echo "ERROR: start.sh repo me nahi mila"; exit 1; }; \
    cp "$S" /start.sh; sed -i 's/\r$//' /start.sh; chmod +x /start.sh; \
    P="$(find /app_src -name supervisor.py | head -n 1)"; \
    [ -n "$P" ] || { echo "ERROR: supervisor.py repo me nahi mila"; exit 1; }; \
    mkdir -p /opt/botdeck; cp "$P" /opt/botdeck/supervisor.py; \
    rm -rf /var/www/html/uploads /app_src

EXPOSE 80
CMD ["/start.sh"]
