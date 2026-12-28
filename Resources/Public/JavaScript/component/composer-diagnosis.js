import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { fetchDiagnosis } from '@ochorocho/package-manager/api/composer-api.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

/**
 * `<typo3-package-manager-composer-diagnosis>`
 *
 * Runs `composer diagnose` on demand, as it contacts the package servers.
 */
export class ComposerDiagnosis extends LitElement {
    static properties = {
        diagnosis: { type: Object, state: true },
        running: { type: Boolean, state: true },
        error: { type: String, state: true },
    };

    constructor() {
        super();
        this.diagnosis = null;
        this.running = false;
        this.error = null;
    }

    createRenderRoot() {
        return this;
    }

    async run() {
        this.running = true;
        this.diagnosis = null;
        this.error = null;
        try {
            this.diagnosis = await fetchDiagnosis();
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        } finally {
            this.running = false;
        }
    }

    render() {
        return renderCard({
            icon: 'actions-check',
            title: labels.get('diagnosis.title'),
            subtitle: labels.get('diagnosis.description'),
            actions: html`
                <button type="button" class="btn btn-default btn-sm" name="diagnose"
                    ?disabled=${this.running} @click=${() => this.run()}>${labels.get('diagnosis.button')}</button>
            `,
            body: html`<div role="status">${this.renderResult()}</div>`,
        });
    }

    renderResult() {
        if (this.error !== null) {
            return renderError({ message: labels.get('diagnosis.error'), detail: this.error, retry: () => this.run() });
        }
        if (this.running) {
            return html`<typo3-backend-spinner size="small"></typo3-backend-spinner> ${labels.get('diagnosis.running')}`;
        }
        if (this.diagnosis === null) {
            return nothing;
        }
        const { checks, output } = this.diagnosis;
        const findings = checks.filter(({ status }) => status !== 'ok');
        return html`
            <p>${labels.get('diagnosis.passed', [checks.length - findings.length, checks.length])}</p>
            ${findings.length > 0 ? html`
                <ul class="list-unstyled">
                    ${findings.map(({ name, status, details }) => html`
                        <li class="mb-2">
                            <span class="badge ${status === 'error' ? 'badge-danger' : 'badge-warning'}">${labels.get(status === 'error' ? 'diagnosis.failed' : 'diagnosis.warning')}</span>
                            <strong>${name}</strong>
                            ${details.split('\n').map((line) => html`<div>${line}</div>`)}
                        </li>
                    `)}
                </ul>
            ` : nothing}
            <details>
                <summary>${labels.get('diagnosis.output')}</summary>
                <div class="pm-output-block pm-scroll-250 mt-2" tabindex="0" role="region"
                    aria-label="${labels.get('diagnosis.title')}">${output}</div>
            </details>
        `;
    }
}

customElements.define('typo3-package-manager-composer-diagnosis', ComposerDiagnosis);
