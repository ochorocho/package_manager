import { html, nothing } from 'lit';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import Notification from '@typo3/backend/notification.js';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { mountAvailableVersions } from '@ochorocho/package-manager/modal/available-versions.js';
import { mountPackageTools } from '@ochorocho/package-manager/modal/package-tools.js';
import { fetchPackageInfo } from '@ochorocho/package-manager/api/package-api.js';

/**
 * Fetch the package metadata for `packageName` and open a modal with the
 * details (description, license, available versions, dependencies, …).
 */
export async function showPackageDetails(packageName) {
    let data;
    try {
        data = await fetchPackageInfo(packageName);
    } catch (error) {
        console.error('Failed to load package details:', error);
        Notification.error(labels.get('notification.error'), labels.get('packageDetails.load.error'));
        return;
    }
    if (data.status !== 'ok' || !data.info) {
        Notification.error(labels.get('notification.error'), data.message || labels.get('packageDetails.load.error'));
        return;
    }

    const info = data.info;
    const versions = info.availableVersions || [];

    const modalContent = html`
        <div class="package-details">
            <dl class="row">
                <dt class="col-sm-4">${labels.get('packageDetails.name')}</dt>
                <dd class="col-sm-8"><code>${info.name || packageName}</code></dd>
                ${info.description ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.description')}</dt>
                    <dd class="col-sm-8">${info.description}</dd>
                ` : nothing}
                ${info.versions ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.installedVersion')}</dt>
                    <dd class="col-sm-8"><code>${info.versions[0] || '-'}</code></dd>
                ` : nothing}
                ${info.type ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.type')}</dt>
                    <dd class="col-sm-8"><code>${info.type}</code></dd>
                ` : nothing}
                ${info.licenses && info.licenses.length > 0 ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.license')}</dt>
                    <dd class="col-sm-8">${info.licenses
                        .map((l) => (typeof l === 'string' ? l : l.name || l.type || String(l)))
                        .join(', ')}</dd>
                ` : nothing}
                ${info.homepage ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.homepage')}</dt>
                    <dd class="col-sm-8"><a href="${info.homepage}" target="_blank" rel="noopener noreferrer">${info.homepage}</a></dd>
                ` : nothing}
                ${info.support?.source ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.source')}</dt>
                    <dd class="col-sm-8"><a href="${info.support.source}" target="_blank" rel="noopener noreferrer">${info.support.source}</a></dd>
                ` : nothing}
                ${info.path ? html`
                    <dt class="col-sm-4">${labels.get('packageDetails.path')}</dt>
                    <dd class="col-sm-8"><code class="pm-code-small">${info.path}</code></dd>
                ` : nothing}
            </dl>

            <div class="pm-package-tools"></div>

            <div class="pm-available-versions"></div>

            ${info.requires && Object.keys(info.requires).length > 0 ? html`
                <h2 class="h4 fw-bold mt-4 mb-2">${labels.get('packageDetails.dependencies')}</h2>
                <div class="pm-bordered pm-scroll-150" tabindex="0" role="region" aria-label="${labels.get('packageDetails.dependencies')}">
                    <ul class="list-unstyled mb-0 p-2">
                        ${Object.entries(info.requires).map(([pkg, version]) => html`<li><code>${pkg}: ${version}</code></li>`)}
                    </ul>
                </div>
            ` : nothing}
        </div>
    `;

    const modal = Modal.advanced({
        title: labels.get('packageDetails.title', [packageName]),
        content: modalContent,
        size: Modal.sizes.large,
        severity: SeverityEnum.info,
        buttons: [
            {
                text: labels.get('packageDetails.button.close'),
                btnClass: 'btn-default',
                name: 'close',
                trigger: (_e, modal) => modal.hideModal(),
            },
        ],
    });
    modal.addEventListener('typo3-modal-shown', () => {
        mountAvailableVersions({
            mountPoint: modal.querySelector('.pm-available-versions'),
            versions,
            installedVersion: info.versions?.[0],
        });
        mountPackageTools({
            modal,
            mountPoint: modal.querySelector('.pm-package-tools'),
            packageName,
            versions: versions.filter(({ isCompatible }) => isCompatible !== false).map(({ version }) => version),
        });
    }, { once: true });
}
