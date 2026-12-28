import { html, LitElement, nothing } from 'lit';
import labels from '~labels/package_manager.module';
import { fetchUpgradeState, finishUpgrade } from '@ochorocho/package-manager/api/composer-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { renderCommands } from '@ochorocho/package-manager/util/upgrade-modal.js';
import { renderWizards } from '@ochorocho/package-manager/util/upgrade-wizards.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

const TASKS = ['reference-index', 'language-packs'];

/**
 * `<typo3-package-manager-upgrade-progress>`
 *
 * Shows an upgrade of TYPO3 until the user finishes it: what is left to do,
 * or how to go on if it failed. Empty if there is none.
 */
export class UpgradeProgress extends BusyState(LitElement) {
    static properties = {
        upgrade: { type: Object, state: true },
        error: { type: String, state: true },
    };

    constructor() {
        super();
        this.upgrade = null;
        this.error = null;
        this._onOperationCompleted = () => this.refresh();
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        this.refresh();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
    }

    refresh() {
        return this.load(fetchUpgradeState);
    }

    finish() {
        return this.load(async () => {
            await finishUpgrade();
            return null;
        });
    }

    async load(request) {
        this.error = null;
        try {
            this.upgrade = await request();
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        }
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('upgrade.progress.error'), detail: this.error, retry: () => this.refresh() });
        }
        // The module shows the running operation itself.
        if (this.upgrade === null || this.upgrade.isRunning) {
            return nothing;
        }
        const { from, version, step } = this.upgrade;
        const isDone = step === 'done';
        return renderCard({
            icon: isDone ? 'actions-check' : 'actions-exclamation-triangle',
            title: isDone ? labels.get('upgrade.progress.done', [from, version]) : labels.get('upgrade.progress.failed', [from]),
            body: html`
                ${isDone ? this.renderTasks(this.upgrade) : this.renderFailure(this.upgrade)}
                <button type="button" class="btn btn-default" name="finish-upgrade" ?disabled=${this.busy || this.upgrade.isInterrupted}
                    @click=${() => this.finish()}>${labels.get('upgrade.progress.finish')}</button>
            `,
        });
    }

    renderFailure({ step, isFailed, continue: continueCommands, restore }) {
        const canContinue = step !== 'composer';
        const reason = canContinue || isFailed ? `failed.${step}` : 'interrupted';
        return html`
            <p>${labels.get(`upgrade.progress.${reason}`)}</p>
            ${canContinue ? html`
                <button type="button" class="btn btn-primary" name="continue-upgrade" ?disabled=${this.busy}
                    @click=${() => runOperation('upgrade-continue', [], { isConfirmed: true })}>${labels.get('action.upgrade-continue')}</button>
                ${renderCommands(labels.get('upgrade.commands.continue'), continueCommands)}
            ` : nothing}
            ${renderCommands(labels.get('upgrade.commands.restore'), restore)}
            <p>${labels.get('upgrade.commands.restore.database')}</p>
        `;
    }

    renderTasks({ wizards, modules, restore }) {
        return html`
            <h3 class="h4">${labels.get('upgrade.tasks.wizards')}</h3>
            ${wizards.length === 0 ? html`<p>${labels.get('upgrade.wizards.none')}</p>` : renderWizards(wizards, this.busy)}
            <h3 class="h4">${labels.get('upgrade.tasks')}</h3>
            <ul class="list-unstyled">
                ${TASKS.map((kind) => html`
                    <li class="mb-2">
                        <button type="button" class="btn btn-default btn-sm" name="${kind}" ?disabled=${this.busy}
                            @click=${() => runOperation(kind, [], { isConfirmed: true })}>${labels.get(`action.${kind}`)}</button>
                    </li>
                `)}
            </ul>
            <h3 class="h4">${labels.get('upgrade.checklist')}</h3>
            <ul>
                <li>${this.renderLink(modules.maintenance, labels.get('upgrade.checklist.database'))}</li>
                <li>${this.renderLink(modules.upgrade, labels.get('upgrade.checklist.scanner'))}</li>
                <li>${labels.get('upgrade.checklist.preferences')}</li>
                <li>${labels.get('upgrade.checklist.htaccess')}</li>
            </ul>
            <details class="mb-3">
                <summary>${labels.get('upgrade.commands.restore')}</summary>
                <pre class="pm-upgrade-command mt-2">${restore.join('\n')}</pre>
                <p class="mb-0">${labels.get('upgrade.commands.restore.database')}</p>
            </details>
        `;
    }

    renderLink(url, text) {
        return url ? html`<a href="${url}">${text}</a>` : text;
    }
}

customElements.define('typo3-package-manager-upgrade-progress', UpgradeProgress);
