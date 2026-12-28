import { html, render, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { formatDate } from '@ochorocho/package-manager/util/format.js';
import { sortRows } from '@ochorocho/package-manager/util/sort.js';
import { renderSortableHeader } from '@ochorocho/package-manager/util/sortable-header.js';

const COLLAPSED_COUNT = 5;
const COLUMNS = {
    version: { value: ({ version }) => version, type: 'version' },
    released: { value: ({ time }) => Date.parse(time), type: 'number' },
};

/**
 * Render the versions of a package into the details modal: the first ones, and
 * a button to expand the list. Uses lit's `render()`, see form-modal.js for the reason.
 *
 * @param mountPoint       element inside of the modal
 * @param versions         see PackageDetailsService::getCompatibleVersions()
 * @param installedVersion version with the badge "installed"
 */
export function mountAvailableVersions({ mountPoint, versions, installedVersion }) {
    let isExpanded = false;
    let sort = { key: 'version', direction: 'descending' };

    const header = (column) => renderSortableHeader({
        table: 'versions',
        column,
        label: labels.get(`packageDetails.column.${column}`),
        sort,
        onSort: (newSort) => { sort = newSort; update(); },
    });

    const toggle = () => {
        isExpanded = !isExpanded;
        update();
        // Collapsed, the button moves up and could be out of view.
        mountPoint.querySelector('button[name="toggle-versions"]').scrollIntoView({ block: 'nearest' });
    };

    const update = () => render(html`
        <h2 class="h4 fw-bold mt-4 mb-2">${labels.get('packageDetails.availableVersions')}</h2>
        <p>${labels.get(`packageDetails.availableVersions.${getState(versions)}`)}</p>
        <div class="pm-bordered pm-sticky-table">
            <table class="table table-sm table-striped mb-0" id="pm-available-versions">
                <thead>
                    <tr>
                        ${header('version')}
                        ${header('released')}
                    </tr>
                </thead>
                <tbody>
                    ${sortRows(versions, sort, COLUMNS, ({ version }) => version).slice(0, isExpanded ? versions.length : COLLAPSED_COUNT).map((version) => html`
                        <tr>
                            <td>
                                <code>${version.version}</code>
                                ${version.version === installedVersion ? html`
                                    <span class="badge badge-success ms-1">${labels.get('packageDetails.badge.installed')}</span>
                                ` : nothing}
                                ${renderCompatibility(version)}
                            </td>
                            <td><small>${formatDate(version.time)}</small></td>
                        </tr>
                    `)}
                </tbody>
            </table>
        </div>
        ${versions.length > COLLAPSED_COUNT ? html`
            <button type="button" class="btn btn-default btn-sm mt-2" name="toggle-versions"
                aria-expanded="${isExpanded ? 'true' : 'false'}" aria-controls="pm-available-versions" @click=${toggle}>
                <typo3-backend-icon identifier="${isExpanded ? 'actions-chevron-up' : 'actions-chevron-down'}" size="small"></typo3-backend-icon>
                ${labels.get(isExpanded ? 'packageDetails.availableVersions.less' : 'packageDetails.availableVersions.more')}
            </button>
        ` : nothing}
    `, mountPoint, { creationScope: mountPoint.ownerDocument });

    if (versions.length > 0) {
        update();
    }
}

function renderCompatibility({ isCompatible }) {
    if (isCompatible === true) {
        return nothing;
    }
    return isCompatible === false
        ? html`<span class="badge badge-warning ms-1">${labels.get('packageDetails.badge.notCompatible')}</span>`
        : html`<span class="badge badge-default ms-1">${labels.get('packageDetails.badge.notChecked')}</span>`;
}

/**
 * Suffix of the label that explains the list
 */
function getState(versions) {
    if (versions.some(({ isCompatible }) => isCompatible === null)) {
        return 'unknown';
    }
    return versions.some(({ isCompatible }) => isCompatible) ? 'hint' : 'none';
}
