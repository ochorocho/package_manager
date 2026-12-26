import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { fetchAudit } from '@ochorocho/package-manager/api/package-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { isBusy, runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

/**
 * `<typo3-package-manager-security-audit>`
 *
 * Shows known security problems and abandoned packages of the whole project,
 * so also of packages that are no TYPO3 extensions.
 */
export class SecurityAudit extends LitElement {
    static properties = {
        audit: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
        busy: { type: Boolean, state: true },
    };

    constructor() {
        super();
        this.audit = null;
        this.loading = false;
        this.error = null;
        this.busy = isBusy();
        this._onBusyChanged = () => {
            this.busy = isBusy();
        };
        this._onOperationCompleted = () => this.refresh();
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.refresh();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
    }

    async refresh({ force = false } = {}) {
        this.loading = true;
        this.error = null;
        try {
            this.audit = await fetchAudit({ force });
        } catch (error) {
            console.error(error);
            // An old result could hide a new problem.
            this.audit = null;
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('audit.error'), detail: this.error, retry: () => this.refresh({ force: true }) });
        }
        if (this.audit === null) {
            return html`
                <p role="status">
                    <typo3-backend-spinner size="small"></typo3-backend-spinner>
                    ${labels.get('audit.loading')}
                </p>
            `;
        }
        const { advisories } = this.audit;
        const abandoned = Object.entries(this.audit.abandoned);

        return html`
            ${advisories.length === 0
                ? html`
                    <p role="status">
                        <typo3-backend-icon identifier="actions-check" size="small"></typo3-backend-icon>
                        ${labels.get('audit.ok')}
                    </p>
                `
                : this.renderAdvisories(advisories)}
            ${abandoned.length > 0 ? this.renderAbandoned(abandoned) : nothing}
        `;
    }

    renderCallout(severity, icon, title, content) {
        return html`
            <div class="callout callout-${severity}">
                <div class="callout-icon">
                    <span class="icon-emphasized"><typo3-backend-icon identifier="${icon}" size="small"></typo3-backend-icon></span>
                </div>
                <div class="callout-content">
                    <h2 class="callout-title">${title}</h2>
                    <div class="callout-body">${content}</div>
                </div>
            </div>
        `;
    }

    renderAdvisories(advisories) {
        const title = advisories.length === 1
            ? labels.get('audit.advisories.one')
            : labels.get('audit.advisories.other', [advisories.length]);
        const packages = [...new Set(advisories.map((advisory) => advisory.package))];

        return this.renderCallout('danger', 'actions-exclamation-circle', title, packages.map((name) => html`
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-start mb-2">
                <div>
                    <strong>${name}</strong>
                    <ul class="mb-0 ps-3">
                        ${advisories.filter((advisory) => advisory.package === name).map((advisory) => html`
                            <li>
                                ${[advisory.severity, advisory.cve, advisory.title].filter(Boolean).join(' · ')}
                                ${advisory.link ? html`
                                    <a href="${advisory.link}" target="_blank" rel="noopener noreferrer"
                                        aria-label="${labels.get('audit.advisories.link')}: ${advisory.title}">${labels.get('audit.advisories.link')}</a>
                                ` : nothing}
                                <br><small>${labels.get('audit.affected', [advisory.affectedVersions])}</small>
                            </li>
                        `)}
                    </ul>
                </div>
                <button type="button" class="btn btn-default" ?disabled=${this.busy}
                    aria-label="${labels.get('action.update.of', [name])}"
                    @click=${() => runOperation('update', [name])}>${labels.get('action.update')}</button>
            </div>
        `));
    }

    renderAbandoned(abandoned) {
        return this.renderCallout('warning', 'actions-exclamation-triangle', labels.get('audit.abandoned.title'), html`
            <ul class="mb-0 ps-3">
                ${abandoned.map(([name, replacement]) => html`
                    <li>${replacement ? labels.get('audit.abandoned.replacement', [name, replacement]) : name}</li>
                `)}
            </ul>
        `);
    }
}

customElements.define('typo3-package-manager-security-audit', SecurityAudit);
