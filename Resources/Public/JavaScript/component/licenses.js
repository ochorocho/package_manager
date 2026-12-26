import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { fetchLicenses } from '@ochorocho/package-manager/api/composer-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

/**
 * `<typo3-package-manager-licenses>`
 *
 * Lists licenses and funding links of all packages on demand, as the links
 * come from the package servers.
 */
export class Licenses extends LitElement {
    static properties = {
        overview: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
    };

    constructor() {
        super();
        this.overview = null;
        this.loading = false;
        this.error = null;
    }

    createRenderRoot() {
        return this;
    }

    async load() {
        this.loading = true;
        this.error = null;
        try {
            this.overview = await fetchLicenses();
        } catch (error) {
            console.error(error);
            this.overview = null;
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
    }

    render() {
        return html`
            <div class="card mb-4">
                <div class="card-header">
                    <div class="card-icon">
                        <typo3-backend-icon identifier="actions-list" size="small"></typo3-backend-icon>
                    </div>
                    <div class="card-header-body">
                        <h2 class="card-title">${labels.get('licenses.title')}</h2>
                        <span class="card-subtitle">${labels.get('licenses.description')}</span>
                    </div>
                </div>
                <div class="card-body">
                    <button type="button" class="btn btn-default" name="licenses"
                        ?disabled=${this.loading} @click=${() => this.load()}>${labels.get('licenses.button')}</button>
                    <div class="mt-3" role="status">${this.renderStatus()}</div>
                    ${this.overview && !this.loading ? this.renderTable(this.overview.packages) : nothing}
                </div>
            </div>
        `;
    }

    renderStatus() {
        if (this.error !== null) {
            return renderError({ message: labels.get('licenses.error'), detail: this.error, retry: () => this.load() });
        }
        if (this.loading) {
            return html`<typo3-backend-spinner size="small"></typo3-backend-spinner> ${labels.get('licenses.loading')}`;
        }
        if (this.overview === null) {
            return nothing;
        }
        const counts = {};
        for (const { licenses } of this.overview.packages) {
            const name = this.licenseName(licenses);
            counts[name] = (counts[name] ?? 0) + 1;
        }
        const summary = Object.entries(counts).sort(([, a], [, b]) => b - a).map(([name, count]) => `${name} (${count})`);
        return html`
            <p>${summary.join(', ')}</p>
            ${this.overview.hasFunding ? nothing : html`<p>${labels.get('licenses.funding.error')}</p>`}
        `;
    }

    licenseName(licenses) {
        return licenses.length > 0 ? licenses.join(` ${labels.get('licenses.or')} `) : labels.get('licenses.none');
    }

    renderTable(packages) {
        return html`
            <div class="pm-bordered pm-scroll-300" tabindex="0" role="region" aria-label="${labels.get('licenses.title')}">
                <table class="table table-sm table-striped mb-0">
                    <thead>
                        <tr>
                            <th>${labels.get('installed.column.package')}</th>
                            <th>${labels.get('installed.column.version')}</th>
                            <th>${labels.get('licenses.column.license')}</th>
                            <th>${labels.get('licenses.column.funding')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${packages.map(({ name, version, licenses, funding }) => html`
                            <tr>
                                <td>${name}</td>
                                <td>${version}</td>
                                <td>${this.licenseName(licenses)}</td>
                                <td>${funding.map((link) => html`
                                    <div><a href="${link}" target="_blank" rel="noopener noreferrer">${link.replace(/^https?:\/\//, '')}</a></div>
                                `)}</td>
                            </tr>
                        `)}
                    </tbody>
                </table>
            </div>
        `;
    }
}

customElements.define('typo3-package-manager-licenses', Licenses);
