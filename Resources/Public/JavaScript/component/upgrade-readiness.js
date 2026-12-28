import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/copy-to-clipboard.js';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { fetchUpgradeReadiness } from '@ochorocho/package-manager/api/composer-api.js';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { rank, sortRows } from '@ochorocho/package-manager/util/sort.js';
import { renderSortableHeader } from '@ochorocho/package-manager/util/sortable-header.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { previewOnly, runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { confirmUpgrade } from '@ochorocho/package-manager/util/upgrade-modal.js';
import { renderWizards } from '@ochorocho/package-manager/util/upgrade-wizards.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

const UPGRADE_GUIDE = 'https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/Administration/Upgrade/Major/Index.html';
const BADGE_CLASSES = { ready: 'badge-success', update: 'badge-info', local: 'badge-warning', blocked: 'badge-danger', unknown: 'badge-warning' };
const COLUMNS = {
    name: { value: ({ name }) => name },
    version: { value: ({ version }) => version, type: 'version' },
    // What needs the most attention first
    status: { value: ({ status }) => rank(['blocked', 'unknown', 'local', 'update', 'ready'], status), type: 'number' },
};

/**
 * `<typo3-package-manager-upgrade-readiness>`
 *
 * Lists on demand what prevents the next major version of TYPO3.
 */
export class UpgradeReadiness extends BusyState(LitElement) {
    static properties = {
        readiness: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
        sort: { type: Object, state: true },
    };

    constructor() {
        super();
        this.readiness = null;
        this.loading = false;
        this.error = null;
        this.sort = { key: 'status', direction: 'ascending' };
        this._onOperationCompleted = ({ detail }) => {
            if (detail.kind === 'upgrade-wizard' && this.readiness !== null) {
                this.load();
            }
        };
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
    }

    createRenderRoot() {
        return this;
    }

    async load() {
        this.loading = true;
        this.error = null;
        try {
            this.readiness = (await fetchUpgradeReadiness()).readiness;
        } catch (error) {
            console.error(error);
            this.readiness = null;
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
    }

    render() {
        const hasResult = this.readiness !== null && this.readiness.version !== null && !this.loading;
        return renderCard({
            icon: 'actions-arrow-up',
            title: labels.get('upgrade.title'),
            subtitle: labels.get('upgrade.description'),
            actions: html`
                <button type="button" class="btn btn-default btn-sm" name="upgrade-readiness"
                    ?disabled=${this.loading} @click=${() => this.load()}>${labels.get('upgrade.button')}</button>
            `,
            body: html`
                <div role="status">${this.renderStatus()}</div>
                ${hasResult && this.readiness.packages.length > 0 ? this.renderTable(this.readiness.packages) : nothing}
                ${hasResult ? html`
                    ${this.renderCommands(this.readiness)}
                    <p class="mt-3 mb-0"><a href="${UPGRADE_GUIDE}" target="_blank" rel="noopener noreferrer">${labels.get('upgrade.guide')}</a></p>
                ` : nothing}
            `,
        });
    }

    renderStatus() {
        if (this.error !== null) {
            return renderError({ message: labels.get('upgrade.error'), detail: this.error, retry: () => this.load() });
        }
        if (this.loading) {
            return html`<typo3-backend-spinner size="small"></typo3-backend-spinner> ${labels.get('upgrade.loading')}`;
        }
        if (this.readiness === null) {
            return nothing;
        }
        const { major, version, isReleased, php, missingExtensions, freeSpace, wizards, packages } = this.readiness;
        if (version === null) {
            return html`<p class="mb-0">${labels.get('upgrade.none', [major])}</p>`;
        }
        const ready = packages.filter(({ status }) => status === 'ready').length;
        return html`
            <p>${labels.get(isReleased ? 'upgrade.released' : 'upgrade.unreleased', [major, version])}</p>
            <ul class="list-unstyled">
                <li>${this.renderResult(php.isMet)}
                    ${labels.get(php.isMet ? 'upgrade.php.met' : 'upgrade.php.failed', [php.version, php.constraint])}</li>
                ${missingExtensions.length > 0 ? html`
                    <li>${this.renderResult(false)} ${labels.get('upgrade.extensions', [missingExtensions.join(', ')])}</li>
                ` : nothing}
                ${freeSpace !== null ? html`
                    <li>${this.renderResult(freeSpace.isMet)} ${labels.get('upgrade.space', [freeSpace.megabytes])}</li>
                ` : nothing}
                <li>${this.renderResult(wizards.length === 0)}
                    ${labels.get(wizards.length === 0 ? 'upgrade.wizards.none' : 'upgrade.wizards')}
                    ${renderWizards(wizards, this.busy)}</li>
                <li>${this.renderResult(ready === packages.length)}
                    ${labels.get('upgrade.packages', [ready, packages.length, major])}</li>
            </ul>
        `;
    }

    renderResult(isMet) {
        return html`<span class="badge ${isMet ? 'badge-success' : 'badge-warning'}">${labels.get(isMet ? 'upgrade.met' : 'upgrade.open')}</span>`;
    }

    renderCommands({ major, upgrade }) {
        const commands = upgrade.commands.join('\n');
        return html`
            <h3 class="h4 mt-3">${labels.get('upgrade.command')}</h3>
            <p>${labels.get('upgrade.command.hint')}</p>
            <pre class="pm-upgrade-command">${commands}</pre>
            <typo3-copy-to-clipboard class="btn btn-default btn-sm" text="${commands}">
                <typo3-backend-icon identifier="actions-clipboard" size="small"></typo3-backend-icon> ${labels.get('upgrade.command.copy')}
            </typo3-copy-to-clipboard>
            <button type="button" class="btn btn-default btn-sm" name="upgrade-preview" ?disabled=${this.busy}
                @click=${() => previewOnly('require', upgrade.packages, `TYPO3 ${major}`)}>
                <typo3-backend-icon identifier="actions-eye" size="small"></typo3-backend-icon> ${labels.get('upgrade.preview')}
            </button>
            ${upgrade.isAllowed ? html`
                <h3 class="h4 mt-4">${labels.get('upgrade.start')}</h3>
                <p>${labels.get('upgrade.start.hint')}</p>
                <button type="button" class="btn btn-warning" name="upgrade" ?disabled=${this.busy} @click=${() => runOperation('upgrade', [], {
                    displayName: `TYPO3 ${major}`,
                    confirmPreview: () => confirmUpgrade(major, upgrade),
                })}>${labels.get('upgrade.start.button', [major])}</button>
            ` : html`<p class="mt-3 mb-0">${labels.get('upgrade.notAllowed')}</p>`}
        `;
    }

    renderTable(packages) {
        const header = (column, label) => renderSortableHeader({
            table: 'upgrade', column, label, sort: this.sort, onSort: (sort) => { this.sort = sort; },
        });
        return html`
            <div class="pm-sticky-table mb-0">
                <table class="table table-sm table-striped mb-0">
                    <thead>
                        <tr>
                            ${header('name', labels.get('installed.column.package'))}
                            ${header('version', labels.get('installed.column.version'))}
                            <th>${labels.get('upgrade.column.constraint')}</th>
                            ${header('status', labels.get('upgrade.column.result'))}
                        </tr>
                    </thead>
                    <tbody>
                        ${sortRows(packages, this.sort, COLUMNS).map(({ name, version, constraint, status, newVersion }) => html`
                            <tr>
                                <td>${name}</td>
                                <td>${version}</td>
                                <td><code class="pm-code-small">${constraint}</code></td>
                                <td>
                                    <span class="badge ${BADGE_CLASSES[status]}">${labels.get(`upgrade.status.${status}`)}</span>
                                    ${status === 'ready' ? nothing : html`<div><small>${labels.get(`upgrade.status.${status}.hint`, [newVersion])}</small></div>`}
                                </td>
                            </tr>
                        `)}
                    </tbody>
                </table>
            </div>
        `;
    }
}

customElements.define('typo3-package-manager-upgrade-readiness', UpgradeReadiness);
