import Notification from '@typo3/backend/notification.js';
import labels from '~labels/package_manager.module';
import { postOperation } from '@ochorocho/package-manager/api/package-api.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import {
    joinOutput,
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
 * Run a composer operation with a two-step dry-run → confirm flow.
 *
 * On success, dispatches `typo3:package-manager:operation-completed` on
 * `document` so any open child component can refetch its data.
 *
 * @param kind                  composer route key: 'require' | 'update' | 'remove'
 * @param packageName           primary package name
 * @param actionLabel           user-facing verb ('Install', 'Update', …)
 * @param additionalPackages    extra packages to apply the operation to
 * @returns true if the operation completed successfully, false otherwise.
 */
export async function runOperation(kind, packageName, actionLabel, additionalPackages = []) {
    if (isBusy()) {
        return false;
    }
    setBusy(true);

    const allPackages = [packageName, ...additionalPackages];
    const displayName = additionalPackages.length > 0
        ? `${packageName} (+${additionalPackages.length} suggested)`
        : packageName;

    try {
        const dryRunData = await postOperation(kind, {
            packages: allPackages,
            dryRun: true,
        });

        const choice = await showDryRunModal({ dryRunData, actionLabel, displayName });
        if (choice !== 'confirm') {
            return false;
        }

        setBusy(true, labels.get('operation.progress.message', [actionLabel, displayName]));

        const data = await postOperation(kind, {
            packages: allPackages,
            dryRun: false,
            confirmed: true,
        });

        if (data.status === 'ok') {
            notifySuccess(actionLabel, data);
            document.dispatchEvent(
                new CustomEvent(EVENTS.OPERATION_COMPLETED, {
                    detail: { kind, packageName, additionalPackages, success: true },
                })
            );
            return true;
        }

        showOperationErrorModal({
            title: labels.get('operation.error.modal.title', [actionLabel]),
            message: data.parsed?.summary,
            output: joinOutput(data),
        });
        Notification.error(
            labels.get('notification.error'),
            labels.get('operation.failure.message', [actionLabel, data.parsed?.errors?.[0] || labels.get('operation.failure.unknown')]),
        );
        document.dispatchEvent(
            new CustomEvent(EVENTS.OPERATION_COMPLETED, {
                detail: { kind, packageName, additionalPackages, success: false },
            })
        );
        return false;
    } catch (error) {
        console.error('Operation failed:', error);
        Notification.error(
            labels.get('notification.error'),
            await resolveErrorMessage(error) || labels.get('operation.failure.generic', [actionLabel]),
        );
        return false;
    } finally {
        setBusy(false);
    }
}

/**
 * AjaxRequest rejects with the response for HTTP errors, e.g. when another
 * operation is still running. Returns the server's message, if there is one.
 */
async function resolveErrorMessage(error) {
    try {
        return (await error.resolve()).message;
    } catch {
        return undefined;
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
