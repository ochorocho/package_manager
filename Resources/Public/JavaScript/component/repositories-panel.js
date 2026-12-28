import { html, LitElement } from 'lit';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { checkAuth, fetchRepositoriesAndAuth } from '@ochorocho/package-manager/api/repository-api.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { formatCount } from '@ochorocho/package-manager/util/format.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { renderRefreshButton } from '@ochorocho/package-manager/util/refresh-button.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';
import {
    openAddRepositoryModal,
    openRemoveRepositoryModal,
    openSetAuthModal,
    openRemoveAuthModal,
} from '@ochorocho/package-manager/modal/repository-modals.js';

const STATUS_BADGES = {
    valid: 'badge-success',
    invalid: 'badge-danger',
    unreachable: 'badge-warning',
    failed: 'badge-warning',
};
const authKey = ({ type, host }) => `${type}|${host}`;

/**
 * `<typo3-package-manager-repositories>`
 *
 * Renders the entire Repositories page — both the configured Composer
 * repositories and the project's auth.json credentials. Both lists share
 * a single AJAX endpoint (`package_manager_repositories`), so they live
 * in one component. The status of credentials is loaded for each entry on its
 * own, so a slow server does not block the list.
 */
export class RepositoriesPanel extends BusyState(LitElement) {
    static properties = {
        repositories: { type: Array, state: true },
        auth: { type: Array, state: true },
        authTypes: { type: Array, state: true },
        authStatus: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
    };

    constructor() {
        super();
        this.repositories = [];
        this.auth = [];
        this.authTypes = [];
        this.authStatus = {};
        this.loading = false;
        this.error = null;
        this._refresh = () => this.refresh();
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.REPOSITORIES_CHANGED, this._refresh);
        document.addEventListener(EVENTS.AUTH_CHANGED, this._refresh);
        this.refresh();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.REPOSITORIES_CHANGED, this._refresh);
        document.removeEventListener(EVENTS.AUTH_CHANGED, this._refresh);
    }

    async refresh() {
        this.loading = true;
        this.error = null;
        try {
            const data = await fetchRepositoriesAndAuth();
            this.repositories = data.repositories;
            this.auth = data.auth;
            this.authTypes = data.authTypes;
            this.auth.filter((entry) => !this.authStatus[authKey(entry)]).forEach((entry) => this.checkAuth(entry));
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
    }

    async handleRefresh() {
        this.authStatus = {};
        await this.refresh();
    }

    async checkAuth(entry) {
        const key = authKey(entry);
        const setStatus = (status) => { this.authStatus = { ...this.authStatus, [key]: status }; };
        // Only the latest check counts, the credentials may have changed since then.
        const check = { name: 'checking' };
        setStatus(check);
        let name = 'failed';
        try {
            name = await checkAuth(entry);
        } catch (error) {
            console.error(error);
        }
        if (this.authStatus[key] === check) {
            setStatus({ name });
        }
    }

    /**
     * After credentials were saved or removed. Without a status, they are checked again.
     */
    async reloadAuth(entry) {
        const { [authKey(entry)]: _outdated, ...others } = this.authStatus;
        this.authStatus = others;
        await this.refresh();
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('repositories.load.error'), detail: this.error, retry: () => this.refresh() });
        }
        if (this.loading && this.repositories.length === 0 && this.auth.length === 0) {
            return renderLoading(labels.get('repositories.loading'));
        }
        return html`
            ${this.renderRepositoryCard()}
            ${this.renderAuthCard()}
        `;
    }

    renderRepositoryCard() {
        return renderCard({
            icon: 'actions-database',
            title: labels.get('repositories.title'),
            subtitle: formatCount('repositories.subtitle', this.repositories.length),
            actions: html`
                ${renderRefreshButton({ disabled: this.busy || this.loading, onClick: () => this.handleRefresh() })}
                <button type="button" class="btn btn-primary btn-sm"
                    @click=${() => openAddRepositoryModal(() => this.refresh())}>
                    <typo3-backend-icon identifier="actions-plus" size="small"></typo3-backend-icon>
                    ${labels.get('repositories.action.add')}
                </button>
            `,
            ...(this.repositories.length > 0
                ? { content: this.renderRepositoryTable() }
                : { body: html`<p class="mb-0">${labels.get('repositories.empty')}</p>` }),
        });
    }

    renderRepositoryTable() {
        return html`
            <div class="pm-sticky-table">
                <table class="table table-striped table-hover mb-0">
                    <thead>
                        <tr>
                            <th>${labels.get('repositories.column.name')}</th>
                            <th>${labels.get('repositories.column.type')}</th>
                            <th>${labels.get('repositories.column.url')}</th>
                            <th class="col-control"><span class="visually-hidden">${labels.get('column.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        ${this.repositories.map((repo) => html`
                            <tr>
                                <td><strong>${repo.label}</strong></td>
                                <td><span class="badge badge-default">${repo.type}</span></td>
                                <td><code class="text-break pm-code-small">${repo.url}</code></td>
                                <td class="col-control">
                                    <button type="button" class="btn btn-danger btn-sm"
                                        title="${labels.get('action.removeRepository.of', [repo.label])}"
                                        aria-label="${labels.get('action.removeRepository.of', [repo.label])}"
                                        @click=${() => openRemoveRepositoryModal(repo, () => this.refresh())}>
                                        <typo3-backend-icon identifier="actions-delete" size="small"></typo3-backend-icon>
                                    </button>
                                </td>
                            </tr>
                        `)}
                    </tbody>
                </table>
            </div>
        `;
    }

    renderAuthCard() {
        return renderCard({
            icon: 'actions-lock',
            title: labels.get('auth.title'),
            subtitle: labels.get('auth.subtitle'),
            actions: html`
                <button type="button" class="btn btn-primary btn-sm"
                    @click=${() => openSetAuthModal(this.authTypes, (entry) => this.reloadAuth(entry))}>
                    <typo3-backend-icon identifier="actions-plus" size="small"></typo3-backend-icon>
                    ${labels.get('auth.action.add')}
                </button>
            `,
            ...(this.auth.length > 0
                ? { content: this.renderAuthTable() }
                : { body: html`<p class="mb-0">${labels.get('auth.empty')}</p>` }),
        });
    }

    renderAuthTable() {
        return html`
            <div class="pm-sticky-table">
                <table class="table table-striped table-hover mb-0">
                    <thead>
                        <tr>
                            <th>${labels.get('auth.column.host')}</th>
                            <th>${labels.get('auth.column.type')}</th>
                            <th>${labels.get('auth.column.status')}</th>
                            <th class="col-control"><span class="visually-hidden">${labels.get('column.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        ${this.auth.map((entry) => html`
                            <tr>
                                <td>${entry.host}</td>
                                <td><span class="badge badge-info">${labels.get(`auth.type.${entry.type}`)}</span></td>
                                <td role="status">${this.renderAuthStatus(entry)}</td>
                                <td class="col-control">
                                    <button type="button" class="btn btn-default btn-sm"
                                        title="${labels.get('action.checkAuth.of', [entry.host])}"
                                        aria-label="${labels.get('action.checkAuth.of', [entry.host])}"
                                        ?disabled=${this.authStatus[authKey(entry)]?.name === 'checking'}
                                        @click=${() => this.checkAuth(entry)}>
                                        <typo3-backend-icon identifier="actions-refresh" size="small"></typo3-backend-icon>
                                    </button>
                                    <button type="button" class="btn btn-danger btn-sm"
                                        title="${labels.get('action.removeAuth.of', [entry.host])}"
                                        aria-label="${labels.get('action.removeAuth.of', [entry.host])}"
                                        @click=${() => openRemoveAuthModal(entry.type, entry.host, () => this.reloadAuth(entry))}>
                                        <typo3-backend-icon identifier="actions-delete" size="small"></typo3-backend-icon>
                                    </button>
                                </td>
                            </tr>
                        `)}
                    </tbody>
                </table>
            </div>
        `;
    }

    renderAuthStatus(entry) {
        const name = this.authStatus[authKey(entry)]?.name ?? 'checking';
        if (name === 'checking') {
            return html`<typo3-backend-spinner size="small"></typo3-backend-spinner> ${labels.get('auth.status.checking')}`;
        }
        return html`
            <span class="badge ${STATUS_BADGES[name] ?? 'badge-default'}">${labels.get(`auth.status.${name}`)}</span>
            <div class="form-text">${labels.get(`auth.status.${name}.hint`)}</div>
        `;
    }
}

customElements.define('typo3-package-manager-repositories', RepositoriesPanel);
