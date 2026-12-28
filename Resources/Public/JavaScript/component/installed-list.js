import { html, LitElement, nothing } from 'lit';
import { repeat } from 'lit/directives/repeat.js';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import {
    fetchInstalledPackages,
    fetchOutdatedPackages,
} from '@ochorocho/package-manager/api/package-api.js';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { showPackageDetails } from '@ochorocho/package-manager/util/package-details-modal.js';
import '@ochorocho/package-manager/component/security-audit.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { formatCount } from '@ochorocho/package-manager/util/format.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { sortRows } from '@ochorocho/package-manager/util/sort.js';
import { renderSortableHeader } from '@ochorocho/package-manager/util/sortable-header.js';
import { updateType } from '@ochorocho/package-manager/util/version.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';

const COLUMNS = {
    name: { value: ({ name }) => name },
    version: { value: ({ version }) => version, type: 'version' },
};
const UPDATE_BADGE_CLASSES = { major: 'badge-warning', minor: 'badge-info', patch: 'badge-success' };

/**
 * `<typo3-package-manager-installed-list>`
 *
 * Shows the list of installed `typo3-cms-extension` packages with per-row
 * Info/Update/Remove buttons. Update availability comes from a separate
 * `/outdated` AJAX call that is kicked off after the initial render — so
 * the table paints immediately while `composer outdated` runs in the
 * background. The subtitle shows a small spinner while that call is in
 * flight.
 *
 * Auto-refreshes after any operation completes by listening for
 * `typo3:package-manager:operation-completed` on `document`.
 */
export class InstalledList extends BusyState(LitElement) {
    static properties = {
        packages: { type: Array, state: true },
        outdated: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        loadingUpdates: { type: Boolean, state: true },
        error: { type: String, state: true },
        updatesError: { type: String, state: true },
        filter: { type: String, state: true },
        updatesOnly: { type: Boolean, state: true },
        selected: { type: Object, state: true },
        patchOnly: { type: Boolean, state: true },
        minimalChanges: { type: Boolean, state: true },
        sort: { type: Object, state: true },
    };

    constructor() {
        super();
        this.packages = [];
        this.outdated = {};
        this.loading = false;
        this.loadingUpdates = false;
        this.error = null;
        this.updatesError = null;
        this.filter = '';
        this.updatesOnly = false;
        this.selected = new Set();
        this.patchOnly = false;
        this.minimalChanges = false;
        this.sort = { key: 'name', direction: 'ascending' };
        this._onOperationCompleted = () => {
            this.refresh();
        };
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

    async refresh({ force = false } = {}) {
        this.loading = true;
        this.error = null;
        try {
            this.packages = (await fetchInstalledPackages()).packages;
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
            return;
        } finally {
            this.loading = false;
        }
        this.refreshOutdated({ force });
    }

    /**
     * Everything on this page, with new results of Composer
     */
    checkForUpdates() {
        this.refresh({ force: true });
        this.querySelector('typo3-package-manager-security-audit')?.refresh({ force: true });
    }

    async refreshOutdated({ force = false } = {}) {
        this.loadingUpdates = true;
        this.updatesError = null;
        try {
            this.outdated = (await fetchOutdatedPackages({ force })).outdated;
        } catch (error) {
            console.error(error);
            this.outdated = {};
            this.updatesError = await resolveErrorMessage(error);
        } finally {
            this.loadingUpdates = false;
        }
    }

    /**
     * @param packages package names, empty for all
     */
    async handleUpdate(packages) {
        const options = { patchOnly: this.patchOnly, minimalChanges: this.minimalChanges };
        if (await runOperation('update', packages, { options })) {
            this.selected = new Set();
        }
    }

    toggleSelection(packageName) {
        const selected = new Set(this.selected);
        if (!selected.delete(packageName)) {
            selected.add(packageName);
        }
        this.selected = selected;
    }

    async handleRemove(packageName) {
        await runOperation('remove', [packageName]);
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('installed.load.error'), detail: this.error, retry: () => this.refresh() });
        }
        if (this.loading && this.packages.length === 0) {
            return renderLoading(labels.get('installed.loading'));
        }
        const filter = this.filter.trim().toLowerCase();
        const visible = this.packages.filter((pkg) =>
            (!this.updatesOnly || this.outdated[pkg.name] !== undefined)
            && `${pkg.name} ${pkg.description}`.toLowerCase().includes(filter));

        return html`
            <typo3-package-manager-security-audit></typo3-package-manager-security-audit>
            ${this.updatesError !== null ? renderError({
                message: labels.get('installed.updates.error'),
                detail: this.updatesError,
                retry: () => this.refreshOutdated({ force: true }),
            }) : nothing}
            ${this.renderCard(this.packages.length === 0
                ? html`<div class="card-body"><p class="mb-0">${labels.get('installed.empty')}</p></div>`
                : html`
                    <div class="card-body d-flex flex-wrap gap-3 align-items-center">
                        ${this.renderFilter()}
                        ${this.renderUpdateActions()}
                    </div>
                    ${visible.length === 0
                        ? html`<div class="card-body"><p class="mb-0" role="status">${labels.get('installed.filter.empty')}</p></div>`
                        : this.renderTable(visible)}
                `)}
        `;
    }

    renderFilter() {
        const updateCount = this.packages.filter((pkg) => this.outdated[pkg.name] !== undefined).length;
        return html`
            <input type="search" class="form-control pm-filter"
                aria-label="${labels.get('installed.filter.label')}"
                placeholder="${labels.get('installed.filter.label')}"
                .value=${this.filter}
                @input=${(e) => { this.filter = e.target.value; }}>
            <div class="form-check mb-0">
                <input type="checkbox" class="form-check-input" id="pm-updates-only"
                    .checked=${this.updatesOnly}
                    @change=${(e) => { this.updatesOnly = e.target.checked; }}>
                <label class="form-check-label" for="pm-updates-only">${labels.get('installed.filter.updates', [updateCount])}</label>
            </div>
        `;
    }

    /**
     * Other packages of the project can have updates too, so "Update all" is always available.
     */
    renderUpdateActions() {
        const selected = [...this.selected].filter((name) => this.outdated[name]?.installable);
        const activeOptions = [this.patchOnly, this.minimalChanges].filter(Boolean).length;
        const option = (id, property, label) => html`
            <div class="form-check mb-0">
                <input type="checkbox" class="form-check-input" id="${id}" .checked=${this[property]}
                    ?disabled=${this.busy} @change=${(e) => { this[property] = e.target.checked; }}>
                <label class="form-check-label" for="${id}">${label}</label>
            </div>
        `;
        return html`
            <div class="btn-group ms-auto">
                ${selected.length > 0 ? html`
                    <button type="button" class="btn btn-primary" name="update-selected" ?disabled=${this.busy}
                        @click=${() => this.handleUpdate(selected)}>${labels.get('update.selected', [selected.length])}</button>
                ` : nothing}
                <button type="button" class="btn btn-default" name="update-all" ?disabled=${this.busy}
                    @click=${() => this.handleUpdate([])}>${labels.get('update.all')}</button>
                <button type="button" class="btn btn-default dropdown-toggle" popovertarget="pm-update-options">
                    ${activeOptions > 0 ? labels.get('update.options.active', [activeOptions]) : labels.get('update.options')}
                </button>
                <div class="dropdown-menu pm-update-options" id="pm-update-options" popover>
                    ${option('pm-patch-only', 'patchOnly', labels.get('update.patchOnly'))}
                    ${option('pm-minimal-changes', 'minimalChanges', labels.get('update.minimalChanges'))}
                </div>
            </div>
        `;
    }

    renderCard(content) {
        return renderCard({
            icon: 'actions-folder',
            title: labels.get('installed.card.title'),
            subtitle: html`
                ${formatCount('installed.card.subtitle', this.packages.length)}
                ${this.loadingUpdates ? html`
                    <span class="ms-2" role="status">
                        <typo3-backend-spinner size="small"></typo3-backend-spinner>
                        <small>${labels.get('installed.updates.checking')}</small>
                    </span>
                ` : nothing}
            `,
            actions: html`
                <button type="button" class="btn btn-default btn-sm"
                    title="${labels.get('installed.updates.button.title')}"
                    @click=${() => this.checkForUpdates()}
                    ?disabled=${this.busy || this.loading || this.loadingUpdates}>
                    <typo3-backend-icon identifier="actions-refresh" size="small"></typo3-backend-icon>
                    ${labels.get('installed.updates.button')}
                </button>
            `,
            content,
        });
    }

    renderTable(extensions) {
        const header = (column, label) => renderSortableHeader({
            table: 'installed', column, label, sort: this.sort, onSort: (sort) => { this.sort = sort; },
        });
        return html`
            <div class="pm-sticky-table">
                <table class="table table-striped table-hover mb-0">
                    <thead>
                        <tr>
                            <th class="col-checkbox"><span class="visually-hidden">${labels.get('update.select.column')}</span></th>
                            ${header('name', labels.get('installed.column.package'))}
                            ${header('version', labels.get('installed.column.version'))}
                            <th class="d-none d-md-table-cell">${labels.get('installed.column.description')}</th>
                            <th class="col-control"><span class="visually-hidden">${labels.get('column.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        ${repeat(sortRows(extensions, this.sort, COLUMNS), (pkg) => pkg.name, (pkg) => this.renderRow(pkg))}
                    </tbody>
                </table>
            </div>
        `;
    }

    renderRow(pkg) {
        const outdatedInfo = this.outdated[pkg.name];
        const hasUpdate = outdatedInfo !== undefined;
        // An update keeps the version constraints, so it may not install the latest version.
        const installable = outdatedInfo?.installable ?? null;
        const newVersion = installable ?? outdatedInfo?.latest ?? null;
        const type = hasUpdate ? updateType(pkg.version, newVersion) : null;
        const disabled = this.busy;
        return html`
            <tr>
                <td class="col-checkbox">
                    ${installable ? html`
                        <span class="form-check form-check-type-toggle">
                            <input type="checkbox" class="form-check-input"
                                aria-label="${labels.get('update.select', [pkg.name])}"
                                .checked=${this.selected.has(pkg.name)} ?disabled=${disabled}
                                @change=${() => this.toggleSelection(pkg.name)}>
                        </span>
                    ` : nothing}
                </td>
                <td>
                    <div class="pm-package">
                        <strong>${pkg.name}</strong>
                        ${pkg.isProtected ? html`
                            <span class="badge badge-warning">
                                <typo3-backend-icon identifier="actions-lock" size="small"></typo3-backend-icon>
                                ${labels.get('installed.badge.protected')}
                            </span>
                        ` : nothing}
                        ${hasUpdate ? html`
                            <span class="badge ${UPDATE_BADGE_CLASSES[type] ?? 'badge-info'}"
                                title="${labels.get(installable ? 'installed.badge.update.title' : 'installed.badge.update.blocked', [newVersion])}">
                                <typo3-backend-icon identifier="actions-arrow-up" size="small"></typo3-backend-icon>
                                ${labels.get(type ? `installed.badge.update.${type}` : 'action.update')}
                            </span>
                        ` : nothing}
                    </div>
                </td>
                <td>
                    ${pkg.version}
                    ${hasUpdate ? html`
                        → <strong>${newVersion}</strong>
                    ` : nothing}
                </td>
                <td class="d-none d-md-table-cell">
                    ${pkg.description || '-'}
                </td>
                <td class="col-control">
                    <div class="btn-group" role="group">
                        <button type="button" class="btn btn-default" title="${labels.get('action.details.of', [pkg.name])}"
                            aria-label="${labels.get('action.details.of', [pkg.name])}"
                            @click=${() => showPackageDetails(pkg.name)} ?disabled=${disabled}>
                            <typo3-backend-icon identifier="actions-info" size="small"></typo3-backend-icon>
                        </button>
                        ${installable ? html`
                            <button type="button" class="btn btn-primary"
                                title="${labels.get('installed.action.update.title', [installable])}"
                                aria-label="${labels.get('action.update.of', [pkg.name])}"
                                @click=${() => this.handleUpdate([pkg.name])} ?disabled=${disabled}>
                                <typo3-backend-icon identifier="actions-synchronize" size="small"></typo3-backend-icon>
                            </button>
                        ` : nothing}
                        ${!pkg.isProtected ? html`
                            <button type="button" class="btn btn-danger"
                                title="${labels.get('action.remove.of', [pkg.name])}"
                                aria-label="${labels.get('action.remove.of', [pkg.name])}"
                                @click=${() => this.handleRemove(pkg.name)} ?disabled=${disabled}>
                                <typo3-backend-icon identifier="actions-delete" size="small"></typo3-backend-icon>
                            </button>
                        ` : nothing}
                    </div>
                </td>
            </tr>
        `;
    }
}

customElements.define('typo3-package-manager-installed-list', InstalledList);
