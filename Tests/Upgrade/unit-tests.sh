#!/usr/bin/env bash
# Runs the unit tests with the TYPO3 version that is installed after the upgrade:
#   ddev exec -d /var/www/html bash Tests/Upgrade/unit-tests.sh
set -euo pipefail

export PATH="/tmp/upgrade-bin:${PATH}"
cd /tmp/upgrade

jq '.["autoload-dev"]["psr-4"] = {"Ochorocho\\PackageManager\\Tests\\": "/var/www/html/Tests/"}' composer.json > composer.tmp
mv composer.tmp composer.json
# TYPO3 15 needs a version that is not released yet.
composer require --dev typo3/testing-framework:10.x-dev --with-all-dependencies --no-interaction --no-progress --quiet

vendor/bin/typo3 --version
vendor/bin/phpunit --bootstrap vendor/typo3/testing-framework/Resources/Core/Build/UnitTestsBootstrap.php \
    --fail-on-risky --fail-on-warning /var/www/html/Tests/Unit
