<?php

declare(strict_types=1);

$GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] = '^(?:v14\.)?records-list-types\.ddev\.site(?::[0-9]+)?$';

// TYPO3 v14 removed $GLOBALS['TYPO3_CONF_VARS']['BE']['defaultPageTSconfig'];
// the opt-in Canvas view is enabled for the local DDEV site via
// Build/Development/page.tsconfig, which `ddev install-v14` installs into
// .Build/v14/config/sites/*/page.tsconfig.
