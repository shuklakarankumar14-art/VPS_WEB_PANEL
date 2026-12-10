#!/bin/sh
# Railway ka $PORT Apache ko dena + /data folders auto-fix (har start par)
P="${PORT:-80}"
sed -i "s/Listen 80/Listen ${P}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${P}>/" /etc/apache2/sites-available/000-default.conf
echo "ServerName localhost" > /etc/apache2/conf-enabled/servername.conf
mkdir -p /data/uploads
rm -rf /var/www/html/uploads
ln -s /data/uploads /var/www/html/uploads
# sirf website ki files www-data ki; Bots ke folders (/data/botrun) ko haath nahi lagate (unki alag isolation hai)
chown www-data:www-data /data
chown -R www-data:www-data /data/uploads /var/www/html 2>/dev/null
for f in /data/*.db*; do [ -f "$f" ] && chown www-data:www-data "$f" && chmod 600 "$f"; done
chmod 711 /data; chmod 700 /data/uploads
# Telegram Bot Hosting supervisor (crash ho to apne aap dobara chalu)
( while true; do python3 /opt/botdeck/supervisor.py; echo "[BotDeck] supervisor restart ho raha hai"; sleep 2; done ) &
echo "[Boot] FileShare Pro + KeyGate + BotDeck starting on port ${P}"
exec apache2-foreground
