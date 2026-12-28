import { html, nothing } from 'lit';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { renderDependents } from '@ochorocho/package-manager/util/dependents.js';
import { actionBadgeClass } from '@ochorocho/package-manager/util/format.js';

const MAX_CHANGED_FILES = 5;

/**
 * Usage of the command, which Composer adds to an error: "require [--dev] [--dry-run] …"
 */
const USAGE_LINE = /^[a-z][a-z-]* \[-.*$/gm;

/**
 * Composer writes most of its regular output to stderr, so both belong together.
 */
export function joinOutput({ output, errorOutput }) {
    return [errorOutput, output].filter(Boolean).join('\n')
        .replace(USAGE_LINE, '')
        .replace(/[ \t]+$/gm, '')
        .trim();
}

function renderCallout(severity, icon, title, body, role = nothing) {
    return html`
        <div class="callout callout-${severity} mb-3" role=${role}>
            <div class="callout-icon">
                <span class="icon-emphasized">
                    <typo3-backend-icon identifier="${icon}" size="small"></typo3-backend-icon>
                </span>
            </div>
            <div class="callout-content">
                <div class="callout-title">${title}</div>
                <div class="callout-body">${body}</div>
            </div>
        </div>
    `;
}

function renderList(items) {
    return html`<ul class="mb-0 ps-3">${items.map((item) => html`<li>${item}</li>`)}</ul>`;
}

function renderOperations(operations, summary) {
    return html`
        <h2 class="h4 fw-bold mb-2">${labels.get('operation.dryRun.changes')}</h2>
        <p class="mb-2">${summary}</p>
        <div class="table-fit mb-3">
            <table class="table table-sm table-striped mb-0">
                <thead>
                    <tr>
                        <th>${labels.get('operation.dryRun.column.action')}</th>
                        <th>${labels.get('operation.dryRun.column.package')}</th>
                        <th>${labels.get('operation.dryRun.column.version')}</th>
                    </tr>
                </thead>
                <tbody>
                    ${operations.map((op) => html`
                        <tr>
                            <td><span class="badge ${actionBadgeClass(op.action)}">${labels.get(`operation.change.${op.action}`)}</span></td>
                            <td>${op.package}</td>
                            <td>${op.newVersion ? html`${op.version} → <strong>${op.newVersion}</strong>` : op.version}</td>
                        </tr>
                    `)}
                </tbody>
            </table>
        </div>
    `;
}

/**
 * Name the side effect of a removal: dependencies nothing else needs go too.
 */
function renderRemovalWarning(kind, operations) {
    const others = operations.filter((op) => op.action === 'removing').length - 1;
    if (kind !== 'remove' || others < 1) {
        return nothing;
    }
    return html`<p><strong>${others === 1
        ? labels.get('operation.dryRun.removesOther')
        : labels.get('operation.dryRun.removesOthers', [others])}</strong></p>`;
}

/**
 * Composer keeps a removed package if others still need it.
 */
function renderRemainingDependents(dependents) {
    if (dependents === null) {
        return html`<p>${labels.get('operation.dryRun.dependents.error')}</p>`;
    }
    return dependents.length > 0
        ? renderCallout('warning', 'actions-exclamation-triangle', labels.get('operation.dryRun.stays'), renderDependents(dependents))
        : nothing;
}

function describeChanges(changes) {
    const shown = changes.slice(0, MAX_CHANGED_FILES).join(', ');
    const hidden = changes.length - MAX_CHANGED_FILES;
    return hidden > 0 ? labels.get('operation.dryRun.localChanges.more', [shown, hidden]) : shown;
}

/**
 * Composer replaces changed files without asking.
 */
function renderLocalChanges(localChanges) {
    const packages = Object.entries(localChanges);
    return packages.length > 0
        ? renderCallout('warning', 'actions-exclamation-triangle', labels.get('operation.dryRun.localChanges'), html`
            <p>${labels.get('operation.dryRun.localChanges.body')}</p>
            ${renderList(packages.map(([name, changes]) => `${name}: ${describeChanges(changes)}`))}
        `)
        : nothing;
}

function isUpToDate(kind, dryRunData) {
    return ['update', 'install', 'bump'].includes(kind) && dryRunData.success && (dryRunData.parsed?.operations ?? []).length === 0;
}

/**
 * Render the dry-run preview of a composer operation. A failed dry run shows
 * the reason instead of the changes.
 */
function renderDryRunPreview(kind, dryRunData, dependents) {
    const { operations = [], errors = [], warnings = [], summary = '' } = dryRunData.parsed ?? {};

    return html`
        <div class="package-manager-operation-preview">
            ${dryRunData.success
                ? html`
                    ${renderRemovalWarning(kind, operations)}
                    ${renderRemainingDependents(dependents)}
                    ${renderLocalChanges(dryRunData.localChanges ?? {})}
                    ${operations.length > 0 ? renderOperations(operations, summary) : html`<p>${summary}</p>`}
                    ${kind === 'update' && isUpToDate(kind, dryRunData) ? html`<p>${labels.get('operation.dryRun.update.hint')}</p>` : nothing}
                `
                : renderCallout('danger', 'actions-exclamation-circle', labels.get('operation.dryRun.failed'), html`
                    <p class="mb-1">${errors[0] ?? summary}</p>
                    ${errors.length > 1 ? renderList(errors.slice(1)) : nothing}
                    <p class="mt-2 mb-0">${labels.get('operation.dryRun.failed.hint')}</p>
                `, 'alert')}
            ${warnings.length > 0
                ? renderCallout('warning', 'actions-exclamation-triangle', labels.get('operation.dryRun.warnings'), renderList(warnings))
                : nothing}
            ${dryRunData.command ? html`<p class="mb-2">${labels.get('operation.dryRun.command')}: <code class="pm-code-small">${dryRunData.command}</code></p>` : nothing}
            <details class="mt-3">
                <summary>${labels.get('operation.dryRun.rawOutput')}</summary>
                <div class="pm-output-block pm-scroll-250 mt-2" tabindex="0" role="region"
                    aria-label="${labels.get('operation.error.modal.output')}">${joinOutput(dryRunData) || labels.get('operation.dryRun.noOutput')}</div>
            </details>
        </div>
    `;
}

/**
 * Open the dry-run preview modal and resolve to either 'confirm' or 'cancel'
 * once the user chooses. Closing it in any other way counts as 'cancel', and
 * a failed dry run can't be confirmed. The caller handles what to do on
 * confirm (typically call the operation again with `dryRun: false`).
 */
export function showDryRunModal({ kind, dryRunData, dependents = [], actionLabel, displayName }) {
    return new Promise((resolve) => {
        let choice = 'cancel';
        const canConfirm = dryRunData.success && !isUpToDate(kind, dryRunData);
        const buttons = [{
            text: labels.get(canConfirm ? 'modal.button.cancel' : 'operation.modal.close'),
            btnClass: 'btn-default',
            name: 'cancel',
            trigger: (_e, modal) => modal.hideModal(),
        }];
        if (canConfirm) {
            buttons.push({
                text: labels.get('operation.dryRun.confirmButton', [actionLabel]),
                btnClass: kind === 'remove' ? 'btn-danger' : 'btn-primary',
                name: 'confirm',
                trigger: (_e, modal) => {
                    choice = 'confirm';
                    modal.hideModal();
                },
            });
        }
        const modal = Modal.advanced({
            title: labels.get('operation.dryRun.title', [actionLabel, displayName]),
            content: renderDryRunPreview(kind, dryRunData, dependents),
            size: Modal.sizes.medium,
            severity: dryRunData.success ? SeverityEnum.info : SeverityEnum.error,
            buttons,
        });
        modal.addEventListener('typo3-modal-hidden', () => resolve(choice), { once: true });
    });
}

/**
 * Ask before an operation that Composer can't preview. Resolves like `showDryRunModal`.
 */
export function showConfirmModal({ kind, actionLabel, displayName }) {
    return new Promise((resolve) => {
        let choice = 'cancel';
        const modal = Modal.advanced({
            title: labels.get('operation.confirm.title', [actionLabel, displayName]),
            content: html`<p>${labels.get(`operation.confirm.${kind}`)}</p><p class="mb-0">${labels.get('operation.confirm.noPreview')}</p>`,
            size: Modal.sizes.small,
            severity: SeverityEnum.warning,
            buttons: [
                {
                    text: labels.get('modal.button.cancel'),
                    btnClass: 'btn-default',
                    name: 'cancel',
                    trigger: (_e, currentModal) => currentModal.hideModal(),
                },
                {
                    text: actionLabel,
                    btnClass: 'btn-warning',
                    name: 'confirm',
                    trigger: (_e, currentModal) => {
                        choice = 'confirm';
                        currentModal.hideModal();
                    },
                },
            ],
        });
        modal.addEventListener('typo3-modal-hidden', () => resolve(choice), { once: true });
    });
}

/**
 * Open a modal showing the raw output of a failed command.
 */
export function showOperationErrorModal({ title, message, output }) {
    Modal.advanced({
        title,
        content: html`
            <div>
                ${message ? html`<p>${message}</p>` : nothing}
                <h2 class="h4 fw-bold">${labels.get('operation.error.modal.output')}</h2>
                <div class="pm-output-block pm-scroll-200" tabindex="0" role="region"
                    aria-label="${labels.get('operation.error.modal.output')}">${output || labels.get('operation.dryRun.noOutput')}</div>
            </div>
        `,
        size: Modal.sizes.medium,
        severity: SeverityEnum.error,
        buttons: [
            {
                text: labels.get('operation.modal.close'),
                btnClass: 'btn-default',
                name: 'close',
                trigger: (_e, modal) => modal.hideModal(),
            },
        ],
    });
}
