# Major upgrade of TYPO3 (#59)

## Stage 1: Support TYPO3 14 and 15
**Goal**: The extension can be installed with both versions
**Success Criteria**: PHPUnit, PHPStan and Playwright pass with TYPO3 14.3 and 15.0-dev
**Tests**: CI jobs for TYPO3 15 with PHP 8.5
**Status**: In Progress

## Stage 2: Upgrade
**Goal**: Upgrade TYPO3 in the module, in the Development context only
**Success Criteria**: Preview, confirmation of a backup, copies of composer.json and composer.lock, Composer, cache and extension setup with stored progress, commands to go back
**Tests**: Unit tests for each step and its failure, a real upgrade 14.3 -> 15.0-dev in CI
**Status**: Not Started

## Stage 3: After the upgrade
**Goal**: Run upgrade wizards one by one, update reference index and language packs, checklist with links
**Success Criteria**: Questions of the wizards are shown and answered by the user
**Tests**: Unit tests for the wizards, browser test of the list
**Status**: Not Started
