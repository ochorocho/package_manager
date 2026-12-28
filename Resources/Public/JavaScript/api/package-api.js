import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import { url, operationUrl } from './ajax-urls.js';

/**
 * Thin wrapper around the package-related AJAX endpoints.
 *
 * Every method returns the parsed JSON payload (the same shape the
 * controller produces). Failures bubble up as the AjaxRequest errors —
 * callers decide how to surface them.
 */

export async function fetchInstalledPackages() {
    const response = await new AjaxRequest(url('installed')).get();
    return response.resolve();
}

/**
 * Fetch the cached `composer outdated` map for every installed package.
 * Pass `{ force: true }` to bypass the server-side cache (used by the
 * "Check for updates" button).
 */
export async function fetchOutdatedPackages({ force = false } = {}) {
    const request = new AjaxRequest(url('outdated'));
    const response = await (force
        ? request.withQueryArguments({ force: '1' }).get()
        : request.get());
    return response.resolve();
}

/**
 * Known security problems and abandoned packages.
 */
export async function fetchAudit({ force = false } = {}) {
    const response = await new AjaxRequest(url('audit'))
        .withQueryArguments({ force: force ? '1' : '0' })
        .get();
    return response.resolve();
}

/**
 * Packages that need the given one.
 */
export async function fetchDependents(packageName) {
    const response = await new AjaxRequest(url('dependents'))
        .withQueryArguments({ package: packageName })
        .get();
    return response.resolve();
}

/**
 * Packages that prevent the version of the given one.
 */
export async function fetchBlockers(packageName, version) {
    const response = await new AjaxRequest(url('blockers'))
        .withQueryArguments({ package: packageName, version })
        .get();
    return response.resolve();
}

export async function fetchPackageInfo(packageName) {
    const response = await new AjaxRequest(url('package_info'))
        .withQueryArguments({ package: packageName })
        .get();
    return response.resolve();
}

/**
 * @param isPublic whether packagist.org lists the package, its name is not sent there otherwise
 */
export async function fetchSuggestions(packageName, isPublic) {
    const response = await new AjaxRequest(url('suggestions'))
        .withQueryArguments({ package: packageName, isPublic: isPublic ? '1' : '0' })
        .get();
    return response.resolve();
}

/**
 * @param all the results of all pages, as far as Packagist returns them
 */
export async function searchPackages(query, page = 1, extensionsOnly = false, all = false) {
    const response = await new AjaxRequest(url('search'))
        .withQueryArguments({ q: query, page, extensionsOnly: extensionsOnly ? '1' : '0', all: all ? '1' : '0' })
        .get();
    return response.resolve();
}

/**
 * Start an operation in the background, see `operationUrl()` for `kind`. `body` is whatever the endpoint expects (packages, dryRun…).
 */
export async function startOperation(kind, body) {
    const response = await new AjaxRequest(operationUrl(kind)).post({ ...body, kind });
    return (await response.resolve()).operation;
}

/**
 * The running or last operation, null if there is none.
 */
export async function fetchOperation() {
    const response = await new AjaxRequest(url('operation')).get();
    const { operation } = await response.resolve();
    // PHP can fail while Composer replaces its files. With "display_errors" the answer still has the status 200.
    if (operation === undefined) {
        throw new Error('The answer is not valid.');
    }
    return operation;
}
