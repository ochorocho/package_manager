import { html, LitElement, nothing } from 'lit';
import { repeat } from 'lit/directives/repeat.js';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import BrowserSession from '@typo3/backend/storage/browser-session.js';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import {
    fetchSuggestions,
    searchPackages,
} from '@ochorocho/package-manager/api/package-api.js';
import { runOperation, isBusy } from '@ochorocho/package-manager/util/operation-runner.js';
import { EVENTS, SEARCH_DEBOUNCE_MS } from '@ochorocho/package-manager/util/constants.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';

const MAX_VISIBLE_PAGES = 5;
const SESSION_KEY = 'package-manager.search';

/**
 * `<typo3-package-manager-search-panel>`
 *
 * Owns the cross-source package search: a debounced query input, paginated
 * Packagist results merged with results from any configured local
 * repositories, and per-row Install/Update buttons. Refetches the current
 * page after any operation completes so installed-state badges stay
 * accurate.
 */
export class SearchPanel extends LitElement {
    static properties = {
        query: { type: String, state: true },
        packagistResults: { type: Array, state: true },
        localResults: { type: Array, state: true },
        sources: { type: Array, state: true },
        total: { type: Number, state: true },
        page: { type: Number, state: true },
        totalPages: { type: Number, state: true },
        loading: { type: Boolean, state: true },
        busy: { type: Boolean, state: true },
        error: { type: String, state: true },
        extensionsOnly: { type: Boolean, state: true },
        dev: { type: Boolean, state: true },
    };

    constructor() {
        super();
        this.query = '';
        this.packagistResults = [];
        this.localResults = [];
        this.sources = [];
        this.total = 0;
        this.page = 1;
        this.totalPages = 0;
        this.loading = false;
        this.error = null;
        this.extensionsOnly = true;
        this.dev = false;
        this._requestId = 0;
        this.busy = isBusy();
        this._onBusyChanged = () => {
            this.busy = isBusy();
        };
        this._debounceHandle = null;
        this._onOperationCompleted = (event) => {
            if (event.detail?.success && this.query.length >= 2) {
                this.performSearch(this.page);
            }
        };
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.restoreSearch();
    }

    /**
     * Continue with the last search after a reload of the module.
     */
    restoreSearch() {
        const stored = BrowserSession.get(SESSION_KEY);
        if (!stored) {
            return;
        }
        const { query, page, extensionsOnly } = JSON.parse(stored);
        this.query = query;
        this.extensionsOnly = extensionsOnly;
        this.performSearch(page);
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        if (this._debounceHandle !== null) {
            clearTimeout(this._debounceHandle);
        }
    }

    handleInput(event) {
        this.query = event.target.value;
        if (this._debounceHandle !== null) {
            clearTimeout(this._debounceHandle);
        }
        if (this.query.length >= 2) {
            this._debounceHandle = setTimeout(() => this.performSearch(), SEARCH_DEBOUNCE_MS);
        } else {
            this._requestId++;
            this.packagistResults = [];
            this.localResults = [];
            this.sources = [];
            this.total = 0;
            this.loading = false;
            this.error = null;
            BrowserSession.unset(SESSION_KEY);
        }
    }

    async performSearch(page = 1) {
        if (this.query.length < 2) {
            return;
        }
        // A slow response must not replace the results of a later search.
        const requestId = ++this._requestId;
        this.loading = true;
        this.error = null;
        this.page = page;
        BrowserSession.set(SESSION_KEY, JSON.stringify({ query: this.query, page, extensionsOnly: this.extensionsOnly }));
        try {
            const data = await searchPackages(this.query, page, this.extensionsOnly);
            if (requestId !== this._requestId) {
                return;
            }
            this.packagistResults = data.packages;
            this.localResults = data.localResults;
            this.sources = data.sources;
            this.total = data.total;
            this.totalPages = data.totalPages;
        } catch (error) {
            console.error(error);
            const message = await resolveErrorMessage(error);
            if (requestId === this._requestId) {
                this.error = message;
            }
        } finally {
            if (requestId === this._requestId) {
                this.loading = false;
            }
        }
    }

    async handleInstall(packageName, isPublic) {
        let suggestData;
        try {
            suggestData = await fetchSuggestions(packageName, isPublic);
        } catch (error) {
            console.error('Failed to fetch suggestions:', error);
            await runOperation('require', [packageName], { options: { dev: this.dev } });
            return;
        }
        const hasSuggestions =
            suggestData?.status === 'ok' && Object.keys(suggestData.suggestions || {}).length > 0;
        if (!hasSuggestions) {
            await runOperation('require', [packageName], { options: { dev: this.dev } });
            return;
        }
        this.openSuggestionsModal(packageName, suggestData.suggestions);
    }

    async handleUpdate(packageName) {
        await runOperation('update', [packageName]);
    }

    openSuggestionsModal(packageName, suggestions) {
        const entries = Object.entries(suggestions);
        const content = html`
            <div class="install-with-suggestions">
                <p>${labels.get('search.suggestions.intro', [packageName])}</p>
                <h2 class="h5 mt-3 mb-2">${labels.get('search.suggestions.heading')}</h2>
                <p>${labels.get('search.suggestions.description', [packageName])}</p>
                <div class="suggestions-list pm-scroll-300">
                    ${entries.map(([name, description]) => html`
                        <div class="form-check mb-2">
                            <input class="form-check-input suggestion-checkbox" type="checkbox"
                                value="${name}" id="suggest-${name.replace(/\//g, '-')}">
                            <label class="form-check-label" for="suggest-${name.replace(/\//g, '-')}">
                                <code>${name}</code>
                                ${description ? html`<br><small>${description}</small>` : nothing}
                            </label>
                        </div>
                    `)}
                </div>
            </div>
        `;
        Modal.advanced({
            title: labels.get('search.suggestions.modal.title', [packageName]),
            content,
            size: Modal.sizes.medium,
            severity: SeverityEnum.info,
            buttons: [
                {
                    text: labels.get('modal.button.cancel'),
                    btnClass: 'btn-default',
                    name: 'cancel',
                    trigger: (_e, modal) => modal.hideModal(),
                },
                {
                    text: labels.get('search.suggestions.install'),
                    btnClass: 'btn-primary',
                    name: 'install',
                    trigger: async (_e, modal) => {
                        const root = modal.querySelector ? modal : modal.currentModal;
                        const checked = root.querySelectorAll('.suggestion-checkbox:checked');
                        const selected = Array.from(checked).map((cb) => cb.value);
                        modal.hideModal();
                        await runOperation('require', [packageName, ...selected], {
                            options: { dev: this.dev },
                            displayName: selected.length > 0
                                ? labels.get('operation.suggested', [packageName, selected.length])
                                : packageName,
                        });
                    },
                },
            ],
        });
    }

    render() {
        const hasQuery = this.query.length >= 2;
        return html`
            ${this.renderSearchBar()}
            <p class="visually-hidden" role="status">${this.announcement(hasQuery)}</p>
            ${hasQuery ? this.renderResults() : this.renderPlaceholder()}
        `;
    }

    announcement(hasQuery) {
        if (!hasQuery || this.error !== null) {
            return '';
        }
        return this.loading
            ? labels.get('search.results.loading')
            : labels.get('search.results.count', [this.localResults.length + this.total]);
    }

    renderSearchBar() {
        const disabled = this.busy;
        return html`
            <div class="mb-4">
                <div class="input-group">
                    <input type="search" class="form-control"
                        aria-label="${labels.get('search.input.label')}"
                        placeholder="${labels.get('search.input.placeholder')}"
                        .value=${this.query}
                        @input=${(e) => this.handleInput(e)}
                        ?disabled=${disabled}>
                    ${this.loading ? html`
                        <span class="input-group-text">
                            <typo3-backend-spinner size="small"></typo3-backend-spinner>
                        </span>
                    ` : nothing}
                </div>
                ${this.query && this.query.length < 2 ? html`
                    <small class="text-muted">${labels.get('search.input.hint')}</small>
                ` : nothing}
                <div class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" id="pm-extensions-only"
                        .checked=${this.extensionsOnly} ?disabled=${disabled}
                        @change=${(e) => { this.extensionsOnly = e.target.checked; this.performSearch(); }}>
                    <label class="form-check-label" for="pm-extensions-only">${labels.get('search.extensionsOnly')}</label>
                </div>
                <div class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" id="pm-dev"
                        .checked=${this.dev} ?disabled=${disabled}
                        @change=${(e) => { this.dev = e.target.checked; }}>
                    <label class="form-check-label" for="pm-dev">${labels.get('search.dev')}</label>
                </div>
            </div>
        `;
    }

    renderPlaceholder() {
        return html`
            <div class="card">
                <div class="card-body text-center py-5">
                    <typo3-backend-icon identifier="actions-search" size="large" class="mb-3"></typo3-backend-icon>
                    <h2 class="h5">${labels.get('search.placeholder.title')}</h2>
                    <p class="mb-0">${labels.get('search.placeholder.body')}</p>
                </div>
            </div>
        `;
    }

    renderResults() {
        const allResults = [
            ...this.localResults.map((pkg) => ({ ...pkg, _source: pkg.source || 'Local' })),
            ...this.packagistResults.map((pkg) => ({ ...pkg, _source: 'packagist.org' })),
        ];

        if (this.error !== null) {
            return renderError({ message: labels.get('search.error'), detail: this.error, retry: () => this.performSearch(this.page) });
        }
        if (this.loading && allResults.length === 0) {
            return this.renderResultsCard(renderLoading(labels.get('search.results.loading')));
        }
        if (allResults.length === 0) {
            return this.renderResultsCard(html`
                <div class="card-body">
                    <p class="mb-0">${labels.get('search.results.empty', [this.query])}</p>
                    ${this.extensionsOnly ? html`<p class="mt-2 mb-0">${labels.get('search.results.empty.hint')}</p>` : nothing}
                </div>
            `);
        }

        const subtitle = this.sources.map((s) => `${s.label} (${s.count})`).join(', ');

        return html`
            <div class="card mb-4">
                ${this.renderResultsCardHeader(subtitle)}
                <div class="table-fit">
                    <table class="table table-striped table-hover mb-0">
                        <thead>
                            <tr>
                                <th>${labels.get('search.column.package')}</th>
                                <th>${labels.get('search.column.description')}</th>
                                <th>${labels.get('search.column.source')}</th>
                                <th class="col-control"><span class="visually-hidden">${labels.get('column.actions')}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            ${repeat(allResults, (pkg) => pkg._source + '/' + pkg.name, (pkg) => this.renderRow(pkg))}
                        </tbody>
                    </table>
                </div>
                ${this.totalPages > 1 ? this.renderPagination() : nothing}
            </div>
        `;
    }

    renderResultsCard(body) {
        return html`
            <div class="card mb-4">
                ${this.renderResultsCardHeader()}
                ${body}
            </div>
        `;
    }

    renderResultsCardHeader(subtitle = '') {
        return html`
            <div class="card-header">
                <div class="card-icon">
                    <typo3-backend-icon identifier="actions-search" size="small"></typo3-backend-icon>
                </div>
                <div class="card-header-body">
                    <h2 class="card-title">${labels.get('search.results.title')}</h2>
                    ${subtitle ? html`<span class="card-subtitle">${subtitle}</span>` : nothing}
                </div>
            </div>
        `;
    }

    renderRow(pkg) {
        const disabled = this.busy;
        return html`
            <tr>
                <td>
                    <strong>${pkg.name}</strong>
                    ${pkg.isInstalled ? html`
                        <span class="badge badge-success ms-2">${labels.get('search.results.badge.installed', [pkg.installedVersion])}</span>
                    ` : nothing}
                    ${pkg.isProtected ? html`
                        <span class="badge badge-warning ms-2">
                            <typo3-backend-icon identifier="actions-lock" size="small"></typo3-backend-icon>
                            ${labels.get('installed.badge.protected')}
                        </span>
                    ` : nothing}
                </td>
                <td>${pkg.description || '-'}</td>
                <td><span class="badge badge-default">${pkg._source}</span></td>
                <td class="col-control">
                    <div class="btn-group" role="group">
                        ${pkg.isInstalled ? html`
                            <button type="button" class="btn btn-default"
                                title="${labels.get('action.update.of', [pkg.name])}"
                                aria-label="${labels.get('action.update.of', [pkg.name])}"
                                @click=${() => this.handleUpdate(pkg.name)} ?disabled=${disabled}>
                                <typo3-backend-icon identifier="actions-synchronize" size="small"></typo3-backend-icon>
                            </button>
                        ` : html`
                            <button type="button" class="btn btn-primary"
                                aria-label="${labels.get('action.require.of', [pkg.name])}"
                                @click=${() => this.handleInstall(pkg.name, pkg._source === 'packagist.org')} ?disabled=${disabled}>
                                <typo3-backend-icon identifier="actions-download" size="small"></typo3-backend-icon>
                                ${labels.get('search.action.install')}
                            </button>
                        `}
                    </div>
                </td>
            </tr>
        `;
    }

    renderPagination() {
        let startPage = Math.max(1, this.page - Math.floor(MAX_VISIBLE_PAGES / 2));
        const endPage = Math.min(this.totalPages, startPage + MAX_VISIBLE_PAGES - 1);
        if (endPage - startPage < MAX_VISIBLE_PAGES - 1) {
            startPage = Math.max(1, endPage - MAX_VISIBLE_PAGES + 1);
        }
        const pages = [];
        for (let i = startPage; i <= endPage; i++) {
            pages.push(i);
        }
        const isFirst = this.page === 1;
        const isLast = this.page === this.totalPages;
        const step = (page, label, disabled) => html`
            <li class="page-item ${disabled ? 'disabled' : ''}">
                <button type="button" class="page-link" @click=${() => this.performSearch(page)} ?disabled=${disabled}>${label}</button>
            </li>
        `;
        return html`
            <div class="card-footer">
                <nav aria-label="${labels.get('search.pagination.label')}">
                    <ul class="pagination mb-0 justify-content-center flex-wrap">
                        ${step(this.page - 1, labels.get('search.pagination.previous'), isFirst)}
                        ${pages.map((page) => html`
                            <li class="page-item ${this.page === page ? 'active' : ''}">
                                <button type="button" class="page-link"
                                    aria-label="${labels.get('search.pagination.page', [page, this.totalPages])}"
                                    aria-current=${this.page === page ? 'page' : nothing}
                                    @click=${() => this.performSearch(page)}>${page}</button>
                            </li>
                        `)}
                        ${step(this.page + 1, labels.get('search.pagination.next'), isLast)}
                    </ul>
                </nav>
            </div>
        `;
    }
}

customElements.define('typo3-package-manager-search-panel', SearchPanel);
