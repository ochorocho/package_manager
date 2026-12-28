import { html, LitElement } from 'lit';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { fetchRepositoriesAndAuth } from '@ochorocho/package-manager/api/repository-api.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { formatCount } from '@ochorocho/package-manager/util/format.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';
import {
    openAddRepositoryModal,
    openRemoveRepositoryModal,
    openSetAuthModal,
    openRemoveAuthModal,
} from '@ochorocho/package-manager/modal/repository-modals.js';

/**
 * `<typo3-package-manager-repositories>`
 *
 * Renders the entire Repositories tab — both the configured Composer
 * repositories and the project's auth.json credentials. Both lists share
 * a single AJAX endpoint (`package_manager_repositories`), so they live
 * in one component.
 */
export class RepositoriesPanel extends LitElement {
    static properties = {
        repositories: { type: Array, state: true },
        auth: { type: Array, state: true },
        authTypes: { type: Array, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
    };

    constructor() {
        super();
        this.repositories = [];
        this.auth = [];
        this.authTypes = [];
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
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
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
            <div class="table-fit">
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
                    @click=${() => openSetAuthModal(this.authTypes, () => this.refresh())}>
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
            <div class="table-fit">
                <table class="table table-striped table-hover mb-0">
                    <thead>
                        <tr>
                            <th>${labels.get('auth.column.host')}</th>
                            <th>${labels.get('auth.column.type')}</th>
                            <th class="col-control"><span class="visually-hidden">${labels.get('column.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        ${this.auth.map((entry) => html`
                            <tr>
                                <td>${entry.host}</td>
                                <td><span class="badge badge-info">${labels.get(`auth.type.${entry.type}`)}</span></td>
                                <td class="col-control">
                                    <button type="button" class="btn btn-danger btn-sm"
                                        title="${labels.get('action.removeAuth.of', [entry.host])}"
                                        aria-label="${labels.get('action.removeAuth.of', [entry.host])}"
                                        @click=${() => openRemoveAuthModal(entry.type, entry.host, () => this.refresh())}>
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
}

customElements.define('typo3-package-manager-repositories', RepositoriesPanel);
