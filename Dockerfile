FROM php:8.2-apache

# ZipArchive (website ZIP upload ke liye zaroori — pehle missing tha)
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev \
 && docker-php-ext-install zip \
 && rm -rf /var/lib/apt/lists/*

# Upload limits; PHP errors Apache error log -> Railway Logs me dikhte hain
RUN printf "upload_max_filesize=100M\npost_max_size=105M\nmemory_limit=256M\nmax_execution_time=300\ndisplay_errors=Off\nlog_errors=On\n" \
    > /usr/local/etc/php/conf.d/app.ini \
 && a2enmod rewrite headers >/dev/null 2>&1 || true

COPY apache-security.conf /etc/apache2/conf-available/app-security.conf
RUN a2enconf app-security

ENV DB_FILE=/data/database.db
ENV KEYGATE_DB=/data/keygate.db

COPY FileSharePro/ /var/www/html/
COPY start.sh /start.sh

RUN rm -rf /var/www/html/uploads && chmod +x /start.sh
EXPOSE 80
CMD ["/start.sh"]
