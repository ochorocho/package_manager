import { html, nothing } from 'lit';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { actionBadgeClass } from '@ochorocho/package-manager/util/format.js';

/**
 * Composer writes most of its regular output to stderr, so both belong together.
 */
export function joinOutput({ output, errorOutput }) {
    return [errorOutput, output].filter(Boolean).join('\n').trim();
}

/**
 * Render the dry-run preview Lit template for a composer operation.
 *
 * Pure view — no side effects, no event handlers wired to host state.
 * The caller decides how to mount it (typically passes it straight to
 * `Modal.advanced({ content: ... })`).
 */
export function renderDryRunPreview(dryRunData) {
    const parsed = dryRunData.parsed || {};
    const hasOperations = parsed.operations && parsed.operations.length > 0;
    const hasErrors = parsed.errors && parsed.errors.length > 0;
    const hasWarnings = parsed.warnings && parsed.warnings.length > 0;

    return html`
        <div class="package-manager-operation-preview">
            ${dryRunData.command ? html`
                <div class="callout callout-notice mb-3">
                    <div class="callout-icon">
                        <span class="icon-emphasized">
                            <typo3-backend-icon identifier="actions-terminal" size="small"></typo3-backend-icon>
                        </span>
                    </div>
                    <div class="callout-content">
                        <div class="callout-title">${labels.get('operation.dryRun.command')}</div>
                        <div class="callout-body">
                            <code class="pm-code-small">${dryRunData.command}</code>
                        </div>
                    </div>
                </div>
            ` : nothing}

            ${hasOperations ? html`
                <h5 class="mb-2">
                    <typo3-backend-icon identifier="actions-list-alternative" size="small"></typo3-backend-icon>
                    ${labels.get('operation.dryRun.changes')}
                </h5>
                <p class="text-muted small mb-2">${parsed.summary || ''}</p>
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
                            ${parsed.operations.map((op) => html`
                                <tr class="${op.action === 'removing' ? 'table-danger' : op.action === 'installing' ? 'table-success' : ''}">
                                    <td><span class="badge ${actionBadgeClass(op.action)}">${op.action}</span></td>
                                    <td><code>${op.package}</code></td>
                                    <td>
                                        ${op.newVersion ? html`
                                            <code>${op.version}</code>
                                            <span class="text-muted mx-1">→</span>
                                            <code class="text-success">${op.newVersion}</code>
                                        ` : html`<code>${op.version}</code>`}
                                    </td>
                                </tr>
                            `)}
                        </tbody>
                    </table>
                </div>
            ` : html`<p class="text-muted mb-3">${parsed.summary || labels.get('operation.dryRun.changes.empty')}</p>`}

            ${hasErrors ? html`
                <div class="callout callout-danger mb-3">
                    <div class="callout-icon">
                        <span class="icon-emphasized">
                            <typo3-backend-icon identifier="actions-exclamation-circle" size="small"></typo3-backend-icon>
                        </span>
                    </div>
                    <div class="callout-content">
                        <div class="callout-title">${labels.get('operation.dryRun.issues')}</div>
                        <div class="callout-body">
                            <ul class="mb-0 ps-3">
                                ${parsed.errors.map((err) => html`<li>${err}</li>`)}
                            </ul>
                        </div>
                    </div>
                </div>
            ` : nothing}

            ${hasWarnings ? html`
                <div class="callout callout-warning mb-3">
                    <div class="callout-icon">
                        <span class="icon-emphasized">
                            <typo3-backend-icon identifier="actions-exclamation-triangle" size="small"></typo3-backend-icon>
                        </span>
                    </div>
                    <div class="callout-content">
                        <div class="callout-title">${labels.get('operation.dryRun.warnings')}</div>
                        <div class="callout-body">
                            <ul class="mb-0 ps-3">
                                ${parsed.warnings.map((w) => html`<li>${w}</li>`)}
                            </ul>
                        </div>
                    </div>
                </div>
            ` : nothing}

            ${!dryRunData.success && !hasErrors ? html`
                <div class="callout callout-warning mb-3">
                    <div class="callout-icon">
                        <span class="icon-emphasized">
                            <typo3-backend-icon identifier="actions-exclamation-triangle" size="small"></typo3-backend-icon>
                        </span>
                    </div>
                    <div class="callout-content">
                        <div class="callout-body">
                            <p class="mb-0">${labels.get('operation.dryRun.mayFail')}</p>
                        </div>
                    </div>
                </div>
            ` : nothing}

            <details class="mt-3">
                <summary class="text-muted cursor-pointer">
                    <typo3-backend-icon identifier="actions-code" size="small"></typo3-backend-icon>
                    ${labels.get('operation.dryRun.rawOutput')}
                </summary>
                <div class="pm-output-block pm-scroll-250 mt-2">${joinOutput(dryRunData) || labels.get('operation.dryRun.noOutput')}</div>
            </details>
        </div>
    `;
}

/**
 * Open the dry-run preview modal and resolve to either 'confirm' or 'cancel'
 * once the user chooses. Closing it in any other way counts as 'cancel'. The
 * caller handles what to do on confirm (typically call the operation again
 * with `dryRun: false`).
 */
export function showDryRunModal({ dryRunData, actionLabel, displayName }) {
    return new Promise((resolve) => {
        let choice = 'cancel';
        const modal = Modal.advanced({
            title: labels.get('operation.dryRun.title', [actionLabel, displayName]),
            content: renderDryRunPreview(dryRunData),
            size: Modal.sizes.large,
            severity: dryRunData.success ? SeverityEnum.info : SeverityEnum.warning,
            buttons: [
                {
                    text: labels.get('modal.button.cancel'),
                    btnClass: 'btn-default',
                    name: 'cancel',
                    trigger: (_e, modal) => modal.hideModal(),
                },
                {
                    text: labels.get('operation.dryRun.confirmButton', [actionLabel]),
                    btnClass: dryRunData.success ? 'btn-primary' : 'btn-warning',
                    name: 'confirm',
                    trigger: (_e, modal) => {
                        choice = 'confirm';
                        modal.hideModal();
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
                <h5>${labels.get('operation.error.modal.output')}</h5>
                <div class="pm-output-block pm-scroll-200">${output || labels.get('operation.dryRun.noOutput')}</div>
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
