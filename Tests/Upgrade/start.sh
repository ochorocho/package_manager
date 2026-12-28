#!/usr/bin/env bash
# Starts a TYPO3 14 with this extension that can be upgraded to TYPO3 15.
# Runs in the web container, apart from the installation in Build/:
#   ddev exec -d /var/www/html bash Tests/Upgrade/start.sh
set -euo pipefail

EXTENSION=/var/www/html
PROJECT=/tmp/upgrade
SERVER=/tmp/upgrade-server
PORT=8099
export TYPO3_CONTEXT=Development

# TYPO3 15 needs a newer PHP than this project.
mkdir -p /tmp/upgrade-bin
ln -sf /usr/bin/php8.5 /tmp/upgrade-bin/php
export PATH="/tmp/upgrade-bin:${PATH}"

pkill -f "${SERVER}" || true
rm -rf "${PROJECT}" "${SERVER}"
mkdir -p "${PROJECT}/config/system" "${SERVER}"
cd "${PROJECT}"

cat > composer.json <<JSON
{
    "name": "ochorocho/upgrade-test",
    "type": "project",
    "require": {
        "ochorocho/package-manager": "@dev",
        "ochorocho/upgrade-wizards": "@dev",
        "typo3/cms-backend": "^14.3",
        "typo3/cms-core": "^14.3",
        "typo3/cms-extbase": "^14.3",
        "typo3/cms-filelist": "^14.3",
        "typo3/cms-fluid": "^14.3",
        "typo3/cms-frontend": "^14.3",
        "typo3/cms-install": "^14.3",
        "typo3/cms-setup": "^14.3"
    },
    "require-dev": {
        "typo3/cms-lowlevel": "^14.3"
    },
    "repositories": [
        {"type": "path", "url": "${EXTENSION}"},
        {"type": "path", "url": "${EXTENSION}/Tests/Upgrade/packages/*"}
    ],
    "config": {
        "allow-plugins": {"typo3/class-alias-loader": true, "typo3/cms-composer-installers": true}
    }
}
JSON
composer install --no-interaction --no-progress --quiet
vendor/bin/typo3 setup --driver=sqlite --admin-username=admin --admin-user-password='Password.1' \
    --admin-email=admin@example.com --project-name='Upgrade test' --create-site="https://web:${PORT}/" \
    --server-type=other --force --no-interaction --quiet
cp "${EXTENSION}/.ddev/typo3/additional.php" config/system/additional.php
# The setup marks all wizards as done.
vendor/bin/typo3 upgrade:mark:undone testWithQuestion --no-interaction
vendor/bin/typo3 --version

# A web server of its own, as the one of this project uses its PHP version.
# With HTTPS, because TYPO3 needs headers that browsers only send with it.
cd "${SERVER}"
openssl req -x509 -newkey rsa:2048 -nodes -keyout key.pem -out cert.pem -days 30 -subj /CN=web 2> /dev/null
cat > fpm.conf <<CONF
[global]
pid = ${SERVER}/fpm.pid
error_log = ${SERVER}/fpm.log
[www]
listen = ${SERVER}/fpm.sock
pm = static
pm.max_children = 6
clear_env = no
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 240
CONF
cat > nginx.conf <<CONF
pid ${SERVER}/nginx.pid;
error_log ${SERVER}/nginx.log;
events {}
http {
    include /etc/nginx/mime.types;
    access_log off;
    client_body_temp_path ${SERVER}/body;
    fastcgi_temp_path ${SERVER}/fastcgi;
    proxy_temp_path ${SERVER}/proxy;
    uwsgi_temp_path ${SERVER}/uwsgi;
    scgi_temp_path ${SERVER}/scgi;
    server {
        listen ${PORT} ssl;
        ssl_certificate ${SERVER}/cert.pem;
        ssl_certificate_key ${SERVER}/key.pem;
        root ${PROJECT}/public;
        location / {
            try_files \$uri /index.php\$is_args\$args;
        }
        location = /index.php {
            include /etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME ${PROJECT}/public/index.php;
            fastcgi_param HTTPS on;
            fastcgi_pass unix:${SERVER}/fpm.sock;
            fastcgi_read_timeout 240s;
            fastcgi_buffers 16 32k;
            fastcgi_buffer_size 64k;
        }
    }
}
CONF
/usr/sbin/php-fpm8.5 --fpm-config "${SERVER}/fpm.conf"
nginx -c "${SERVER}/nginx.conf"
curl -skf -o /dev/null "https://localhost:${PORT}/typo3/" || { tail -20 "${SERVER}"/*.log; exit 1; }
