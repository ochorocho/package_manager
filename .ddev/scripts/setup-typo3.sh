#!/usr/bin/env bash
# Installs TYPO3 in Build/ with EXT:package_manager.
# Runs on every "ddev start"; what is there already is kept.
set -euo pipefail

ROOT=/var/www/html
BUILD="${ROOT}/Build"
TYPO3="${BUILD}/vendor/bin/typo3"
TEMPLATE="${ROOT}/.ddev/typo3/composer.json"
APPLIED_TEMPLATE="${BUILD}/.composer-template.json"
APPLIED_EXTENSION="${BUILD}/.composer-extension.json"
ADMIN_USER=admin
ADMIN_PASS='Password.1'

mkdir -p "${BUILD}/config/system"

echo "--- composer"
# The module under test edits Build/composer.json, so only a changed template
# overwrites it, not a difference between the two files.
if [ ! -f "${BUILD}/composer.json" ] || ! cmp -s "${TEMPLATE}" "${APPLIED_TEMPLATE}"; then
    cp "${TEMPLATE}" "${BUILD}/composer.json"
    composer update --working-dir="${BUILD}" --no-interaction --no-progress
    cp "${TEMPLATE}" "${APPLIED_TEMPLATE}"
elif [ ! -x "${TYPO3}" ]; then
    composer install --working-dir="${BUILD}" --no-interaction --no-progress
fi
# Installs what the extension itself newly requires.
if ! cmp -s "${ROOT}/composer.json" "${APPLIED_EXTENSION}"; then
    composer update ochorocho/package-manager --with-dependencies --working-dir="${BUILD}" --no-interaction --no-progress
    cp "${ROOT}/composer.json" "${APPLIED_EXTENSION}"
fi

echo "--- node packages"
cd "${ROOT}"
if [ ! -f node_modules/.package-lock.json ] || [ package-lock.json -nt node_modules/.package-lock.json ]; then
    npm ci --no-audit --no-fund
fi

echo "--- database"
tables=$(mysql -h db -u db -pdb -sN -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'db';")
if [ ! -f "${BUILD}/config/system/settings.php" ] || [ "${tables}" -eq 0 ]; then
    # typo3 setup wants an empty database: one left from a deleted Build/ goes.
    mysql -h db -u root -proot -e "DROP DATABASE IF EXISTS db; CREATE DATABASE db;"
    "${TYPO3}" setup \
        --driver=mysqli --host=db --port=3306 --dbname=db --username=db --password=db \
        --admin-username="${ADMIN_USER}" --admin-user-password="${ADMIN_PASS}" \
        --admin-email=admin@example.com --project-name='Package Manager' \
        --create-site="${DDEV_PRIMARY_URL}/" \
        --server-type=other --force --no-interaction
else
    "${TYPO3}" extension:setup --no-interaction --quiet
fi
cp "${ROOT}/.ddev/typo3/additional.php" "${BUILD}/config/system/additional.php"

"${TYPO3}" cache:flush

echo
echo "Package Manager: ${DDEV_PRIMARY_URL}/typo3/module/system/package-manager  (${ADMIN_USER} / ${ADMIN_PASS})"
echo "Tests:           ddev playwright test"
