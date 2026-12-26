<?php

// Development only: copied to Build/config/system/ by .ddev/scripts/setup-typo3.sh.
$GLOBALS['TYPO3_CONF_VARS'] = array_replace_recursive($GLOBALS['TYPO3_CONF_VARS'], [
    'GFX' => [
        'processor' => 'ImageMagick',
        'processor_path' => '/usr/bin/',
    ],
    // Mailpit
    'MAIL' => [
        'transport' => 'smtp',
        'transport_smtp_encrypt' => false,
        'transport_smtp_server' => 'localhost:1025',
    ],
    'SYS' => [
        // Any host: a renamed or CI project has its own.
        'trustedHostsPattern' => '.*',
        'devIPmask' => '*',
        'displayErrors' => 1,
    ],
]);
