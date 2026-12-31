#!/bin/sh
# SPDX-License-Identifier: GPL-2.0-or-later
# Configures test listeners inside the disposable Alpine app image only (as root).
set -eu
umask 022
here=/opt/opng-test
mkdir -p /tmp/test-cert /run/apache2
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -keyout /tmp/test-cert/privkey.pem -out /tmp/test-cert/fullchain.pem >/dev/null 2>&1
sed -e 's|/etc/letsencrypt/live/paste.example.com|/tmp/test-cert|g' \
    -e 's@proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost@proxy:fcgi://127.0.0.1:9000@g' \
    "$here/apache-site.conf" > /tmp/apache-vhost.conf
# The same virtual host without .htaccess files, on port 444.
sed -e '/<VirtualHost \*:80>/,/<\/VirtualHost>/d' -e 's/<VirtualHost \*:443>/<VirtualHost *:444>/' \
    -e 's/AllowOverride All/AllowOverride None/' /tmp/apache-vhost.conf > /tmp/apache-vhost-static.conf
sed '/^IncludeOptional .*conf.d/d' /etc/apache2/httpd.conf > /tmp/httpd.conf
for module in ssl socache_shmcb proxy proxy_fcgi rewrite deflate unique_id; do
    grep -q "^LoadModule ${module}_module" /tmp/httpd.conf \
        || echo "LoadModule ${module}_module modules/mod_${module}.so" >> /tmp/httpd.conf
done
printf '%s\n' 'Define APACHE_LOG_DIR /var/log/apache2' 'Listen 443' 'Listen 444' 'ServerName localhost' \
    'Include /tmp/apache-vhost.conf' 'Include /tmp/apache-vhost-static.conf' >> /tmp/httpd.conf
httpd -t -f /tmp/httpd.conf
httpd -f /tmp/httpd.conf
sed -e 's|/etc/letsencrypt/live/pastebin.example.com|/tmp/test-cert|g' \
    -e 's|unix:/run/php/php8.3-fpm.sock|127.0.0.1:9000|g' \
    -e 's|listen 443 ssl|listen 8443 ssl|' -e 's|listen 80;|listen 8081;|' \
    "$here/nginx-site.conf" > /tmp/nginx-vhost.conf
mkdir -p /tmp/classic
{
    echo 'user www-data; pid /tmp/classic.pid; error_log /tmp/classic-error.log; events {}'
    echo 'http { include /etc/nginx/mime.types; include /tmp/nginx-vhost.conf;'
    for kind in client_body proxy fastcgi uwsgi scgi; do echo "${kind}_temp_path /tmp/classic/$kind;"; done
    echo '}'
} > /etc/nginx/classic.conf
nginx -t -c /etc/nginx/classic.conf
nginx -c /etc/nginx/classic.conf
# Capture the pool's real access.format even if the process manager discards stdout.
touch /tmp/contract-fpm.log
chown www-data /tmp/contract-fpm.log
sed -i '/^access.log =/c\access.log = /tmp/contract-fpm.log' /usr/local/etc/php-fpm.d/zz-opng.conf
supervisorctl -c /etc/supervisord.conf restart php-fpm
