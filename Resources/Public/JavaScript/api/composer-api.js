import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import { url } from './ajax-urls.js';

/**
 * AJAX wrapper for the composer-info, dependency-tree and cache endpoints.
 */

export async function fetchComposerInfo() {
    const response = await new AjaxRequest(url('composer_info')).get();
    return response.resolve();
}

export async function fetchComposerChecks() {
    const response = await new AjaxRequest(url('composer_checks')).get();
    return response.resolve();
}

export async function downloadComposer() {
    const response = await new AjaxRequest(url('download_composer')).post({ confirmed: '1' });
    return response.resolve();
}

export async function fetchDiagnosis() {
    const response = await new AjaxRequest(url('diagnose')).post({});
    return response.resolve();
}

export async function fetchLicenses() {
    const response = await new AjaxRequest(url('licenses')).get();
    return response.resolve();
}

export async function fetchUpgradeReadiness() {
    const response = await new AjaxRequest(url('upgrade_readiness')).get();
    return response.resolve();
}

/**
 * The upgrade of TYPO3 that is not finished yet, null if there is none.
 */
export async function fetchUpgradeState() {
    const response = await new AjaxRequest(url('upgrade_state')).get();
    return (await response.resolve()).upgrade;
}

export async function finishUpgrade() {
    const response = await new AjaxRequest(url('upgrade_finish')).post({});
    return response.resolve();
}

export async function fetchDependencyTree() {
    const response = await new AjaxRequest(url('dependency_tree')).get();
    return response.resolve();
}

/**
 * @param page "search" or "composer", the others have no cache of their own
 */
export async function clearCache(page) {
    const response = await new AjaxRequest(url('clear_cache')).post({ page });
    return response.resolve();
}
