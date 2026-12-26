import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import { url, operationUrl } from './ajax-urls.js';
import { isConnectionLost } from '@typo3/package-manager/util/ajax-error.js';

const RESULT_POLL_MS = 3000;
const MAX_RESULT_MISSES = 3;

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

export async function fetchPackageInfo(packageName) {
    const response = await new AjaxRequest(url('package_info'))
        .withQueryArguments({ package: packageName })
        .get();
    return response.resolve();
}

export async function fetchSuggestions(packageName) {
    const response = await new AjaxRequest(url('suggestions'))
        .withQueryArguments({ package: packageName })
        .get();
    return response.resolve();
}

export async function searchPackages(query, page = 1) {
    const response = await new AjaxRequest(url('search'))
        .withQueryArguments({ q: query, page })
        .get();
    return response.resolve();
}

/**
 * POST a require/update/remove operation. `kind` matches the route key,
 * `body` is whatever the endpoint expects (packages, dryRun flag…).
 *
 * Proxies often give up after 60 seconds, but the operation keeps running.
 * If the connection is lost, its result is fetched separately.
 */
export async function postOperation(kind, body) {
    const operationId = createOperationId();
    try {
        const response = await new AjaxRequest(operationUrl(kind)).post({ ...body, operationId });
        return await response.resolve();
    } catch (error) {
        if (await isConnectionLost(error)) {
            return waitForResult(operationId, error);
        }
        throw error;
    }
}

function createOperationId() {
    // crypto.randomUUID() is missing on sites without HTTPS
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

async function waitForResult(operationId, originalError) {
    let misses = 0;
    while (misses < MAX_RESULT_MISSES) {
        await new Promise((resolve) => setTimeout(resolve, RESULT_POLL_MS));
        try {
            const response = await new AjaxRequest(url('operation_result')).withQueryArguments({ operationId }).get();
            const result = await response.resolve();
            if (result.state === 'finished') {
                return result.response;
            }
            misses = result.state === 'running' ? 0 : misses + 1;
        } catch {
            misses++;
        }
    }
    throw originalError;
}
