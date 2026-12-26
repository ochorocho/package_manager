# Security

## Report a vulnerability

Please don't open a public issue. Use
[Report a vulnerability](https://github.com/ochorocho/package_manager/security/advisories/new)
in the *Security* tab of this repository. The report is only visible to the
maintainers.

Helpful are the version of the extension, of TYPO3 and of Composer, the steps to
reproduce the problem, and what an attacker gains.

## Supported versions

Only the latest release gets security fixes.

## Scope

The module can install any code, so only system maintainers have access to it, and
TYPO3 asks them for their password. That a system maintainer can run code is
therefore no vulnerability. Everything that works without this access is, and so
is everything that sends credentials to a host they are not meant for.
