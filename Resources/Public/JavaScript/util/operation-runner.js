import Notification from '@typo3/backend/notification.js';
import ClientStorage from '@typo3/backend/storage/client.js';
import labels from '~labels/package_manager.module';
import { fetchDependents, fetchOperation, startOperation } from '@ochorocho/package-manager/api/package-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import {
    joinOutput,
    showConfirmModal,
    showDryRunModal,
    showOperationErrorModal,
} from '@ochorocho/package-manager/util/operation-modal.js';

/**
 * Single shared lock so concurrent components can't double-trigger an
 * operation. The attribute on `<html>` is the source of truth — child
 * components read it via `isBusy()` and re-render on `EVENTS.BUSY_CHANGED`.
 * The server has its own lock for other tabs and users.
 */
const BUSY_ATTR = 'data-package-manager-busy';

const SHOWN_KEY = 'package-manager.shown-operation';
/**
 * Composer can't preview these, so they only need a confirmation.
 */
const KINDS_WITHOUT_DRY_RUN = [
    'reinstall', 'dump-autoload', 'clear-cache', 'self-update',
    'upgrade-continue', 'upgrade-wizard', 'reference-index', 'language-packs',
];

const POLL_INTERVAL_MS = 1000;
/**
 * The backend may not answer while Composer replaces its files.
 */
const GIVE_UP_AFTER_MS = 5 * 60 * 1000;

function setBusy(busy, message = '') {
    if (busy) {
        document.documentElement.setAttribute(BUSY_ATTR, '');
    } else {
        document.documentElement.removeAttribute(BUSY_ATTR);
    }
    document.dispatchEvent(new CustomEvent(EVENTS.BUSY_CHANGED, { detail: { message } }));
}

export function isBusy() {
    return document.documentElement.hasAttribute(BUSY_ATTR);
}

/**
 * What the texts call the packages of an operation.
 */
function describePackages(kind, packages) {
    if (packages.length === 0) {
        return labels.get(KINDS_WITHOUT_DRY_RUN.includes(kind) ? 'operation.project' : 'operation.allPackages');
    }
    return packages.length === 1 ? packages[0] : labels.get('operation.packages', [packages.length]);
}

function progressMessage({ kind, dryRun }, displayName) {
    return labels.get(dryRun ? 'operation.progress.dryRun' : 'operation.progress.message', [labels.get(`action.${kind}`), displayName]);
}

/**
 * Poll until the operation is done.
 *
 * @returns the result, or null if it is lost because another operation was started
 */
async function waitForResult(operation, displayName) {
    const { id } = operation;
    const wasRunning = !operation.isDone;
    const message = progressMessage(operation, displayName);
    let current = operation;
    let lastAnswer = Date.now();
    let connected = true;
    setBusy(true, message);

    while (!current.isDone) {
        await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
        try {
            current = await fetchOperation();
            lastAnswer = Date.now();
            if (!connected) {
                connected = true;
                setBusy(true, message);
            }
        } catch (error) {
            console.warn('Package Manager: no answer, trying again', error);
            if (Date.now() - lastAnswer > GIVE_UP_AFTER_MS) {
                throw new Error(labels.get('operation.progress.lost'));
            }
            if (connected) {
                connected = false;
                setBusy(true, labels.get('operation.progress.connection'));
            }
            continue;
        }
        if (current?.id !== id) {
            return null;
        }
    }

    if (wasRunning && !current.dryRun && current.kind === 'upgrade' && current.result?.success) {
        // This page belongs to the old version of TYPO3. The new one shows the result.
        top.location.reload();
        return new Promise(() => {});
    }

    // Shared by all tabs, so a page that is opened later doesn't show it again.
    ClientStorage.set(SHOWN_KEY, id);
    return current.result;
}

/**
 * Run a composer operation with a two-step dry-run → confirm flow, or only the
 * confirmation if Composer has no dry run for it. The steps run in the background on the server.
 *
 * On success, dispatches `typo3:package-manager:operation-completed` on
 * `document` so any open child component can refetch its data.
 *
 * @param kind         'require' | 'update' | 'remove' | 'install' | 'reinstall' | 'dump-autoload' | 'clear-cache' | 'bump' | 'self-update'
 * @param packages     package names, for 'require' also "name:version".
 *                     Empty for the whole project.
 * @param displayName  what the texts call the packages
 * @param options      further parameters of the endpoint, e.g. `patchOnly`
 * @param isConfirmed  the user was already asked
 * @param confirmPreview asks further questions after the preview, resolves to more parameters or null
 * @returns true if the operation completed successfully, false otherwise.
 */
export async function runOperation(kind, packages, {
    displayName = describePackages(kind, packages), options = {}, isConfirmed = false, confirmPreview = async () => ({}),
} = {}) {
    if (isBusy()) {
        return false;
    }
    setBusy(true);

    const actionLabel = labels.get(`action.${kind}`);
    const parameters = packages.length > 0 ? { ...options, packages } : { ...options, all: true };

    try {
        let confirmation = { confirmed: true };
        if (!isConfirmed) {
            confirmation = KINDS_WITHOUT_DRY_RUN.includes(kind)
                ? await confirmOperation(kind, displayName)
                : await previewOperation(kind, packages, parameters, displayName);
        }
        const answers = confirmation === null ? null : await confirmPreview();
        if (answers === null) {
            return false;
        }

        const operation = await startOperation(kind, { ...parameters, ...confirmation, ...answers, dryRun: false });
        return showResult(kind, packages, await waitForResult(operation, displayName));
    } catch (error) {
        await showFailure(error, actionLabel);
        return false;
    } finally {
        setBusy(false);
    }
}

/**
 * Show what a command would change, without a way to run it.
 */
export async function previewOnly(kind, packages, displayName) {
    if (isBusy()) {
        return;
    }
    setBusy(true);
    try {
        await previewOperation(kind, packages, { packages }, displayName, true);
    } catch (error) {
        await showFailure(error, labels.get(`action.${kind}`));
    } finally {
        setBusy(false);
    }
}

/**
 * @returns the parameter that confirms the operation, null if the user cancels
 */
async function confirmOperation(kind, displayName) {
    const choice = await showConfirmModal({ kind, actionLabel: labels.get(`action.${kind}`), displayName });
    return choice === 'confirm' ? { confirmed: true } : null;
}

/**
 * Run the dry run and let the user decide. The server only accepts the ID of this preview.
 *
 * @returns the parameter that confirms the operation, null if the user cancels
 */
async function previewOperation(kind, packages, parameters, displayName, isPreviewOnly = false) {
    const preview = await startOperation(kind, { ...parameters, dryRun: true });
    const [dryRunData, dependents] = await Promise.all([
        waitForResult(preview, displayName),
        kind === 'remove' ? loadOtherDependents(packages[0]) : [],
    ]);
    if (dryRunData === null) {
        throw new Error(labels.get('operation.aborted.dryRun'));
    }

    setBusy(true);
    const choice = await showDryRunModal({ kind, dryRunData, dependents, actionLabel: labels.get(`action.${kind}`), displayName, isPreviewOnly });
    return choice === 'confirm' ? { previewId: preview.id } : null;
}

/**
 * Continue to show an operation that was started before the page was loaded,
 * or by another user.
 */
export async function resumeOperation() {
    let operation;
    try {
        operation = await fetchOperation();
    } catch (error) {
        console.error('Failed to load the running operation:', error);
        return;
    }
    if (!operation || isBusy()) {
        return;
    }
    if (operation.isDone && (!operation.isOwn || operation.dryRun || ClientStorage.get(SHOWN_KEY) === operation.id)) {
        return;
    }

    const { kind, packages, dryRun, isOwn } = operation;
    try {
        const result = await waitForResult(operation, describePackages(kind, packages));
        if (dryRun) {
            return;
        }
        if (isOwn) {
            showResult(kind, packages, result);
        } else {
            notifyCompleted(kind, packages, true);
        }
    } catch (error) {
        await showFailure(error, labels.get(`action.${kind}`));
    } finally {
        setBusy(false);
    }
}

function notifyCompleted(kind, packages, success) {
    document.dispatchEvent(new CustomEvent(EVENTS.OPERATION_COMPLETED, { detail: { kind, packages, success } }));
}

/**
 * @param data the result, null if it is lost
 * @returns true if the operation was successful
 */
function showResult(kind, packages, data) {
    const actionLabel = labels.get(`action.${kind}`);
    const success = data === null || data.status === 'ok';
    if (data !== null && success) {
        notifySuccess(actionLabel, data);
    } else if (!success) {
        showOperationErrorModal({
            title: labels.get('operation.error.modal.title', [actionLabel]),
            message: data.parsed?.errors?.[0] || data.parsed?.summary,
            output: joinOutput(data),
        });
        Notification.error(
            labels.get('notification.error'),
            labels.get('operation.failure.message', [actionLabel, data.parsed?.errors?.[0] || labels.get('operation.failure.unknown')]),
        );
    }
    notifyCompleted(kind, packages, success);
    return success;
}

async function showFailure(error, actionLabel) {
    console.error('Operation failed:', error);
    const message = error instanceof Error ? error.message : await resolveErrorMessage(error);
    Notification.error(labels.get('notification.error'), message || labels.get('operation.failure.generic', [actionLabel]));
}

/**
 * Installed packages that keep a package after it was removed from the project.
 *
 * @returns null if they are not known
 */
async function loadOtherDependents(packageName) {
    try {
        const { dependents } = await fetchDependents(packageName);
        return dependents.filter((dependent) => !dependent.isProject);
    } catch (error) {
        console.error('Failed to load dependents:', error);
        return null;
    }
}

function notifySuccess(actionLabel, data) {
    const message = buildSuccessMessage(actionLabel, data);
    if (data.extensionSetupSuccess && data.cacheFlushSuccess) {
        Notification.success(labels.get('notification.success'), message);
        return;
    }
    Notification.warning(labels.get('notification.warning'), message);
    if (!data.extensionSetupSuccess) {
        showOperationErrorModal({
            title: labels.get('operation.setupFailed.title'),
            message: labels.get('operation.setupFailed.message'),
            output: data.extensionSetupOutput,
        });
    }
}

function buildSuccessMessage(actionLabel, data) {
    if (!data.extensionSetupRan) {
        return data.cacheFlushSuccess
            ? labels.get('operation.success.default', [actionLabel])
            : labels.get('operation.success.cacheWarn', [actionLabel]);
    }
    const setupOk = data.extensionSetupSuccess;
    const cacheOk = data.cacheFlushSuccess !== false;
    if (setupOk && cacheOk) {
        return labels.get('operation.success.setupAndCache', [actionLabel]);
    }
    if (setupOk) {
        return labels.get('operation.success.setupOnly', [actionLabel]);
    }
    return labels.get('operation.success.setupWarn', [actionLabel]);
}
