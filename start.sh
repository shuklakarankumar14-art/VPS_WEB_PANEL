#!/bin/sh
# Railway ka $PORT Apache ko dena + /data folders auto-fix (har start par) + Bot webhook/notification
P="${PORT:-80}"
sed -i "s/Listen 80/Listen ${P}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${P}>/" /etc/apache2/sites-available/000-default.conf

mkdir -p /data/uploads /data/logs /data/sessions
rm -rf /var/www/html/uploads
ln -s /data/uploads /var/www/html/uploads
chown -R www-data:www-data /data 2>/dev/null

echo "[Boot] FileShare Pro + KeyGate starting on port ${P}"

# Bot webhook auto-set + owner ko "Website start" notification (background, www-data user se)
( sleep 3; su -s /bin/sh www-data -c "php /var/www/html/keygate.php boot" ) 2>&1 &

exec apache2-foreground
