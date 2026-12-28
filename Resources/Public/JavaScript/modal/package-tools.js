import { html, render, nothing } from 'lit';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { fetchBlockers, fetchDependents } from '@ochorocho/package-manager/api/package-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { renderDependents } from '@ochorocho/package-manager/util/dependents.js';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { renderError } from '@ochorocho/package-manager/util/view-states.js';

function renderProgress(message) {
    return html`<p class="mb-0" role="status"><typo3-backend-spinner size="small"></typo3-backend-spinner> ${message}</p>`;
}

/**
 * Render "Why is it installed?", "Install another version" and "Repair" into the
 * details modal. Uses lit's `render()`, see form-modal.js for the reason.
 *
 * @param modal       the modal element
 * @param mountPoint  element inside of the modal
 * @param packageName package shown in the modal
 * @param versions    known versions, offered while typing
 */
export function mountPackageTools({ modal, mountPoint, packageName, versions }) {
    const state = { dependents: null, dependentsError: null, version: '', invalid: '', check: null, checkError: null, checking: false };

    const update = () => render(html`
        <h2 class="h4 fw-bold mt-4 mb-2">${labels.get('dependents.title')}</h2>
        ${renderWhy()}
        <h2 class="h4 fw-bold mt-4 mb-2">${labels.get('version.title')}</h2>
        ${renderVersionForm()}
        <h2 class="h4 fw-bold mt-4 mb-2">${labels.get('repair.title')}</h2>
        <button type="button" class="btn btn-default" name="reinstall" aria-describedby="pm-repair-hint"
            @click=${() => runAfterClose('reinstall', packageName)}>${labels.get('repair.button')}</button>
        <div class="form-text" id="pm-repair-hint">${labels.get('repair.hint')}</div>
    `, mountPoint, { creationScope: mountPoint.ownerDocument });

    const runAfterClose = (kind, name) => {
        modal.addEventListener('typo3-modal-hidden', () => runOperation(kind, [name]), { once: true });
        modal.hideModal();
    };

    const loadDependents = async () => {
        state.dependents = null;
        state.dependentsError = null;
        update();
        try {
            state.dependents = (await fetchDependents(packageName)).dependents;
        } catch (error) {
            console.error(error);
            state.dependentsError = await resolveErrorMessage(error);
        }
        update();
    };

    const renderWhy = () => {
        if (state.dependentsError !== null) {
            return renderError({ message: labels.get('dependents.error'), detail: state.dependentsError, retry: loadDependents });
        }
        if (state.dependents === null) {
            return renderProgress(labels.get('dependents.loading'));
        }
        return state.dependents.length > 0
            ? renderDependents(state.dependents)
            : html`<p class="mb-0">${labels.get('dependents.empty')}</p>`;
    };

    const readVersion = () => {
        const version = state.version.trim();
        state.invalid = version ? '' : labels.get('form.required');
        if (!version) {
            update();
            mountPoint.querySelector('#pm-version').focus();
        }
        return version;
    };

    const checkVersion = async () => {
        const version = readVersion();
        if (!version || state.checking) {
            return;
        }
        state.checking = true;
        state.check = null;
        state.checkError = null;
        update();
        try {
            state.check = await fetchBlockers(packageName, version);
        } catch (error) {
            console.error(error);
            state.checkError = await resolveErrorMessage(error);
        }
        state.checking = false;
        update();
    };

    const installVersion = (event) => {
        event.preventDefault();
        const version = readVersion();
        if (version) {
            runAfterClose('require', `${packageName}:${version}`);
        }
    };

    const setVersion = (value) => {
        state.version = value;
        // The result belongs to the version that was checked.
        state.invalid = '';
        state.check = null;
        state.checkError = null;
        update();
    };

    const renderVersionForm = () => html`
        <form @submit=${installVersion} novalidate>
            <label class="form-label" for="pm-version">${labels.get('version.label')}</label>
            <div class="input-group">
                <input type="text" class="form-control ${state.invalid ? 'is-invalid' : ''}" id="pm-version" list="pm-versions"
                    autocomplete="off" aria-required="true" aria-invalid="${state.invalid ? 'true' : 'false'}"
                    aria-describedby="pm-version-hint${state.invalid ? ' pm-version-error' : ''}"
                    ?disabled=${state.checking}
                    .value=${state.version} @input=${(e) => setVersion(e.target.value)}>
                <button type="button" class="btn btn-default" name="check-version" ?disabled=${state.checking}
                    @click=${checkVersion}>${labels.get('version.check')}</button>
                <button type="submit" class="btn btn-primary" name="install-version" ?disabled=${state.checking}>${labels.get('version.install')}</button>
            </div>
            <datalist id="pm-versions">${versions.map((version) => html`<option value="${version}"></option>`)}</datalist>
            ${state.invalid ? html`<div class="invalid-feedback d-block" id="pm-version-error">${state.invalid}</div>` : nothing}
            <div class="form-text" id="pm-version-hint">${labels.get('version.hint')}</div>
        </form>
        <div class="mt-2" role="status">${renderCheck()}</div>
    `;

    const renderCheck = () => {
        if (state.checkError !== null) {
            return renderError({ message: labels.get('version.error'), detail: state.checkError, retry: checkVersion });
        }
        if (state.checking) {
            return renderProgress(labels.get('version.checking'));
        }
        if (state.check === null) {
            return nothing;
        }
        const { blockers, versionFound } = state.check;
        return html`
            ${versionFound ? nothing : html`<p>${labels.get('version.notFound')}</p>`}
            ${blockers.length > 0
                ? html`<p class="mb-1">${labels.get('version.blocked')}</p>${renderDependents(blockers)}`
                : versionFound ? html`<p class="mb-0">${labels.get('version.possible')}</p>` : nothing}
        `;
    };

    loadDependents();
}
