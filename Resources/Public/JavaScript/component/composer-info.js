import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { clearCache, downloadComposer, fetchComposerChecks, fetchComposerInfo } from '@ochorocho/package-manager/api/composer-api.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import '@ochorocho/package-manager/component/composer-diagnosis.js';
import '@ochorocho/package-manager/component/composer-maintenance.js';
import '@ochorocho/package-manager/component/licenses.js';
import '@ochorocho/package-manager/component/upgrade-readiness.js';
import '@ochorocho/package-manager/component/upgrade-progress.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { formatAge, formatDate } from '@ochorocho/package-manager/util/format.js';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { openFormModal } from '@ochorocho/package-manager/modal/form-modal.js';
import { renderRefreshButton } from '@ochorocho/package-manager/util/refresh-button.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';

/**
 * `<typo3-package-manager-composer-info>`
 *
 * Panel showing composer binary info, diagnostics, maintenance actions, the
 * platform package list and the protected-packages list. Loads its own data on
 * connect — the shell only has to drop this element into the DOM when
 * the user opens the page Composer Info. `checks` needs Composer and
 * follows later.
 */
export class ComposerInfoPanel extends BusyState(LitElement) {
    static properties = {
        info: { type: Object, state: true },
        checks: { type: Object, state: true },
        error: { type: String, state: true },
        checksError: { type: String, state: true },
        refreshing: { type: Boolean, state: true },
    };

    constructor() {
        super();
        this.info = null;
        this.checks = null;
        this.error = null;
        this.checksError = null;
        this.refreshing = false;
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

    async refresh() {
        this.error = null;
        try {
            this.info = (await fetchComposerInfo()).info;
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
            return;
        }
        if (this.info.binaryInfo) {
            await this.refreshChecks();
        }
    }

    /**
     * PHP and Composer may have changed on the server, what is known about them is cached.
     */
    async handleRefresh() {
        this.refreshing = true;
        try {
            await clearCache('composer');
            await this.refresh();
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        } finally {
            this.refreshing = false;
        }
    }

    async refreshChecks() {
        this.checks = null;
        this.checksError = null;
        try {
            this.checks = (await fetchComposerChecks()).checks;
        } catch (error) {
            console.error(error);
            this.checksError = await resolveErrorMessage(error);
        }
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('composerInfo.load.error'), detail: this.error, retry: () => this.refresh() });
        }
        if (!this.info) {
            return renderLoading(labels.get('composerInfo.loading'));
        }

        const info = this.info;
        const binary = info.binaryInfo || {};

        return html`
            <div>
                <typo3-package-manager-upgrade-progress></typo3-package-manager-upgrade-progress>
                <div class="row">
                    ${this.renderBinaryCard(info, binary)}
                    ${info.binaryInfo ? this.renderDiagnosticsCard(binary) : nothing}
                </div>
                ${info.binaryInfo ? html`
                    <typo3-package-manager-composer-maintenance></typo3-package-manager-composer-maintenance>
                    <typo3-package-manager-composer-diagnosis></typo3-package-manager-composer-diagnosis>
                    <typo3-package-manager-licenses></typo3-package-manager-licenses>
                    <typo3-package-manager-upgrade-readiness></typo3-package-manager-upgrade-readiness>
                ` : nothing}
                ${this.renderProtectedPackagesCard(info.protectedPackages || [])}
            </div>
        `;
    }

    /**
     * A result of Composer, or a spinner until it is known.
     */
    renderCheck(render) {
        if (this.checks) {
            return render(this.checks);
        }
        return this.checksError !== null ? '-' : html`
            <typo3-backend-spinner size="small"></typo3-backend-spinner>
            <span class="visually-hidden">${labels.get('composerInfo.checks.loading')}</span>
        `;
    }

    renderBinaryCard(info, binary) {
        return html`
            <div class="col-md-6">
                ${renderCard({
                    icon: 'actions-package',
                    title: labels.get('composerInfo.binary.title'),
                    actions: renderRefreshButton({ disabled: this.busy || this.refreshing, onClick: () => this.handleRefresh() }),
                    body: html`
                        <dl class="row mb-0">
                            <dt class="col-sm-5">${labels.get('composerInfo.binary.status')}</dt>
                            <dd class="col-sm-7">
                                <span class="badge ${info.composerAvailable ? 'badge-success' : 'badge-danger'}">
                                    ${info.composerAvailable
                                        ? labels.get('composerInfo.binary.status.available')
                                        : labels.get('composerInfo.binary.status.notFound')}
                                </span>
                            </dd>
                            ${info.binaryInfo ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.version')}</dt>
                                <dd class="col-sm-7">
                                    ${this.renderCheck(({ version }) => version ? html`<code>${version}</code>` : '-')}
                                    ${binary.isDownloaded ? html`
                                        <button type="button" class="btn btn-default btn-sm ms-2" name="self-update" ?disabled=${this.busy}
                                            @click=${() => runOperation('self-update', [], { displayName: 'composer.phar' })}>${labels.get('composerInfo.binary.update.button')}</button>
                                    ` : nothing}
                                </dd>
                            ` : nothing}
                            ${this.checks?.releasedAt ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.released')}</dt>
                                <dd class="col-sm-7">${formatDate(this.checks.releasedAt)} (${formatAge(this.checks.releasedAt)})</dd>
                            ` : nothing}
                            ${binary.binaryPath ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.path')}</dt>
                                <dd class="col-sm-7"><code class="text-break pm-code-small">${binary.binaryPath}</code></dd>
                            ` : nothing}
                            ${binary.resolutionMethod ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.foundVia')}</dt>
                                <dd class="col-sm-7">${binary.resolutionMethod}</dd>
                            ` : nothing}
                            ${binary.composerHome ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.composerHome')}</dt>
                                <dd class="col-sm-7"><code class="text-break pm-code-small">${binary.composerHome}</code></dd>
                            ` : nothing}
                            <dt class="col-sm-5">${labels.get('composerInfo.binary.phpVersion')}</dt>
                            <dd class="col-sm-7"><code>${info.phpVersion}</code></dd>
                            ${this.renderPhpBinary(info.phpBinary || {})}
                            ${binary.projectPath ? html`
                                <dt class="col-sm-5">${labels.get('composerInfo.binary.projectPath')}</dt>
                                <dd class="col-sm-7"><code class="text-break pm-code-small">${binary.projectPath}</code></dd>
                            ` : nothing}
                        </dl>
                        ${info.composerAvailable ? nothing : html`
                            <p class="mt-3">${labels.get('composerInfo.binary.download.hint')}</p>
                            <button type="button" class="btn btn-primary" name="download-composer" ?disabled=${this.busy}
                                @click=${() => this.confirmDownload(info.downloadPath)}>${labels.get('composerInfo.binary.download.button')}</button>
                        `}
                    `,
                })}
            </div>
        `;
    }

    confirmDownload(path) {
        openFormModal({
            title: labels.get('composerInfo.binary.download.button'),
            submit: { text: labels.get('composerInfo.binary.download.button'), btnClass: 'btn-primary', name: 'download' },
            template: () => html`
                <p>${labels.get('composerInfo.binary.download.confirm')}</p>
                <p class="mb-0"><code class="text-break">${path}</code></p>
            `,
            send: downloadComposer,
            success: () => labels.get('composerInfo.binary.download.success'),
            failure: labels.get('composerInfo.binary.download.error'),
            // All tabs failed to load their data without Composer.
            onSuccess: () => document.dispatchEvent(new CustomEvent(EVENTS.OPERATION_COMPLETED, {
                detail: { success: true, kind: 'download-composer' },
            })),
        });
    }

    renderPhpBinary(phpBinary) {
        if (!phpBinary.path) {
            return html`
                <dt class="col-sm-5">${labels.get('composerInfo.binary.phpCliPath')}</dt>
                <dd class="col-sm-7">
                    <span class="badge badge-danger">${labels.get('composerInfo.binary.phpCli.notFound')}</span>
                </dd>
            `;
        }
        return html`
            <dt class="col-sm-5">${labels.get('composerInfo.binary.phpCliVersion')}</dt>
            <dd class="col-sm-7">
                <code>${phpBinary.version}</code>
                <span class="badge ${phpBinary.matchesWebVersion ? 'badge-success' : 'badge-warning'} ms-1">
                    ${phpBinary.isConfigured
                        ? labels.get('composerInfo.binary.phpCli.configured')
                        : labels.get('composerInfo.binary.phpCli.detected')}
                </span>
            </dd>
            <dt class="col-sm-5">${labels.get('composerInfo.binary.phpCliPath')}</dt>
            <dd class="col-sm-7"><code class="text-break pm-code-small">${phpBinary.path}</code></dd>
        `;
    }

    /**
     * @param files `composerJson` and `lockFile`: whether they exist
     */
    renderDiagnosticsCard(files) {
        return html`
            <div class="col-md-6">
                ${renderCard({
                    icon: 'actions-check',
                    title: labels.get('composerInfo.diagnostics.title'),
                    body: html`
                        ${this.checksError !== null ? renderError({
                            message: labels.get('composerInfo.checks.error'),
                            detail: this.checksError,
                            retry: () => this.refreshChecks(),
                        }) : nothing}
                        <dl class="row mb-3">
                            <dt class="col-sm-5">${labels.get('composerInfo.diagnostics.composerJson')}</dt>
                            <dd class="col-sm-7">
                                <span class="badge ${files.composerJson ? 'badge-success' : 'badge-danger'}">
                                    ${files.composerJson
                                        ? labels.get('composerInfo.diagnostics.status.present')
                                        : labels.get('composerInfo.diagnostics.status.missing')}
                                </span>
                            </dd>
                            <dt class="col-sm-5">${labels.get('composerInfo.diagnostics.composerLock')}</dt>
                            <dd class="col-sm-7">
                                <span class="badge ${files.lockFile ? 'badge-success' : 'badge-warning'}">
                                    ${files.lockFile
                                        ? labels.get('composerInfo.diagnostics.status.present')
                                        : labels.get('composerInfo.diagnostics.status.missing')}
                                </span>
                                ${files.lockFile ? this.renderCheck(({ lockFresh }) => html`
                                    <span class="badge ${lockFresh ? 'badge-success' : 'badge-warning'} ms-1">
                                        ${lockFresh
                                            ? labels.get('composerInfo.diagnostics.status.upToDate')
                                            : labels.get('composerInfo.diagnostics.status.outdated')}
                                    </span>
                                `) : nothing}
                            </dd>
                            <dt class="col-sm-5">${labels.get('requirements.title')}</dt>
                            <dd class="col-sm-7">${this.renderCheck(({ unmetRequirements }) => this.renderRequirements(unmetRequirements))}</dd>
                        </dl>
                        <h3 class="h4 fw-bold mb-2">${labels.get('composerInfo.diagnostics.platform')}</h3>
                        ${this.renderCheck(({ platform }) => html`
                            <div class="pm-scroll-200" tabindex="0" role="region"
                                aria-label="${labels.get('composerInfo.diagnostics.platform')}">
                                ${Object.entries(platform).map(([name, version]) => html`
                                    <div class="d-flex justify-content-between py-1">
                                        <code class="pm-code-small">${name}</code>
                                        <small>${version}</small>
                                    </div>
                                `)}
                            </div>
                        `)}
                    `,
                })}
            </div>
        `;
    }

    /**
     * @param unmet null if the check failed
     */
    renderRequirements(unmet) {
        if (!unmet) {
            return html`<span class="badge badge-warning">${labels.get('requirements.unknown')}</span>`;
        }
        if (unmet.length === 0) {
            return html`<span class="badge badge-success">${labels.get('requirements.met')}</span>`;
        }
        return html`<ul class="list-unstyled mb-0">${unmet.map(({ name, version, isMissing, source, constraint }) => html`
            <li class="text-danger">${isMissing
                ? labels.get('requirements.missing', [name, source, constraint])
                : labels.get('requirements.failed', [name, version, source, constraint])}</li>
        `)}</ul>`;
    }

    renderProtectedPackagesCard(protectedPackages) {
        return renderCard({
            icon: 'actions-lock',
            title: labels.get('composerInfo.protected.title'),
            subtitle: labels.get('composerInfo.protected.subtitle'),
            body: html`
                <div class="d-flex flex-wrap gap-2">
                    ${protectedPackages.map((pkg) => html`
                        <span class="badge badge-warning">
                            <typo3-backend-icon identifier="actions-lock" size="small"></typo3-backend-icon>
                            ${pkg}
                        </span>
                    `)}
                </div>
            `,
        });
    }
}

customElements.define('typo3-package-manager-composer-info', ComposerInfoPanel);
