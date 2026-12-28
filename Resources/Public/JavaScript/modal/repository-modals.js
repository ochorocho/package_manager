import { html } from 'lit';
import { repeat } from 'lit/directives/repeat.js';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import {
    addRepository,
    removeRepository,
    setAuth,
    removeAuth,
} from '@ochorocho/package-manager/api/repository-api.js';
import { openFormModal, renderField } from '@ochorocho/package-manager/modal/form-modal.js';

const REPOSITORY_NAME_PATTERN = /^[a-zA-Z0-9_-]+$/;
const HEADER_FIELDS = [
    { key: 'name', type: 'text', placeholder: 'API-TOKEN' },
    { key: 'value', type: 'password' },
];
const REPOSITORY_TYPES = ['vcs', 'composer', 'path', 'artifact'];

/**
 * Open the Add Repository modal. On success, calls `onSuccess()` so the
 * caller can refresh its list.
 */
export function openAddRepositoryModal(onSuccess) {
    const state = { name: '', type: REPOSITORY_TYPES[0], url: '' };

    openFormModal({
        title: labels.get('modal.addRepo.title'),
        submit: { text: labels.get('modal.button.addRepo'), btnClass: 'btn-primary', name: 'add' },
        template: (errors) => html`
            ${renderField({
                id: 'repo-name',
                label: labels.get('modal.addRepo.name'),
                value: state.name,
                hint: labels.get('modal.addRepo.name.hint'),
                error: errors['repo-name'],
                placeholder: labels.get('modal.addRepo.name.placeholder'),
                onInput: (value) => { state.name = value; },
            })}
            <div class="mb-3">
                <label class="form-label" for="repo-type">${labels.get('modal.addRepo.type')}</label>
                <select class="form-select" id="repo-type" @change=${(e) => { state.type = e.target.value; }}>
                    ${REPOSITORY_TYPES.map((type) => html`
                        <option value="${type}" ?selected=${type === state.type}>${labels.get(`modal.addRepo.type.${type}`)}</option>
                    `)}
                </select>
            </div>
            ${renderField({
                id: 'repo-url',
                label: labels.get('modal.addRepo.url'),
                value: state.url,
                hint: labels.get('modal.addRepo.url.hint'),
                error: errors['repo-url'],
                placeholder: labels.get('modal.addRepo.url.placeholder'),
                onInput: (value) => { state.url = value; },
            })}
        `,
        validate: () => {
            const errors = {};
            if (!state.name.trim()) {
                errors['repo-name'] = labels.get('form.required');
            } else if (!REPOSITORY_NAME_PATTERN.test(state.name.trim())) {
                errors['repo-name'] = labels.get('modal.addRepo.validation.namePattern');
            }
            if (!state.url.trim()) {
                errors['repo-url'] = labels.get('form.required');
            }
            return errors;
        },
        send: ({ force }) => addRepository({ name: state.name.trim(), type: state.type, url: state.url.trim(), force }),
        progress: labels.get('modal.addRepo.checking'),
        forceLabel: labels.get('modal.addRepo.force'),
        success: () => labels.get('modal.addRepo.success', [state.name.trim()]),
        failure: labels.get('modal.addRepo.error'),
        fieldIds: { name: 'repo-name', url: 'repo-url' },
        onSuccess,
    });
}

export function openRemoveRepositoryModal({ name, label }, onSuccess) {
    openRemovalModal({
        title: labels.get('modal.removeRepo.title'),
        question: labels.get('modal.removeRepo.confirm', [label]),
        send: () => removeRepository(name),
        success: () => labels.get('modal.removeRepo.success', [label]),
        failure: labels.get('modal.removeRepo.error'),
        onSuccess,
    });
}

export function openRemoveAuthModal(type, host, onSuccess) {
    openRemovalModal({
        title: labels.get('modal.auth.remove.title'),
        question: labels.get('modal.auth.remove.confirm', [labels.get(`auth.type.${type}`), host]),
        send: () => removeAuth({ type, host }),
        success: () => labels.get('modal.auth.remove.success', [host]),
        failure: labels.get('modal.auth.remove.error'),
        onSuccess,
    });
}

function openRemovalModal({ question, ...options }) {
    openFormModal({
        submit: { text: labels.get('modal.button.remove'), btnClass: 'btn-danger', name: 'remove' },
        template: () => html`<p>${question}</p>`,
        severity: SeverityEnum.warning,
        size: Modal.sizes.small,
        ...options,
    });
}

/**
 * Open the credentials modal. Its fields depend on the selected type.
 *
 * @param authTypes definitions from the server, see AuthType::toArray()
 * @param onSuccess called with type and host of the saved credentials
 */
export function openSetAuthModal(authTypes, onSuccess) {
    const findAuthType = (value) => authTypes.find((type) => type.value === value);
    const defaultHosts = authTypes.map(({ defaultHost }) => defaultHost);
    let nextRowId = 0;
    const newRow = () => ({ id: ++nextRowId, name: '', value: '' });

    const state = {
        type: authTypes[0].value,
        host: authTypes[0].defaultHost,
        fields: {},
        rows: [newRow()],
    };

    const setType = (type) => {
        // Keep a host the user entered, but not the default of another type.
        if (!state.host || defaultHosts.includes(state.host)) {
            state.host = findAuthType(type).defaultHost;
        }
        state.type = type;
        state.fields = {};
    };

    const headers = () => state.rows
        .map(({ name, value }) => ({ name: name.trim(), value }))
        .filter(({ name }) => name !== '');

    openFormModal({
        title: labels.get('modal.auth.title'),
        submit: { text: labels.get('modal.button.saveCredentials'), btnClass: 'btn-primary', name: 'save' },
        template: (errors, update) => {
            const definition = findAuthType(state.type);
            return html`
                <div class="mb-3">
                    <label class="form-label" for="auth-type">${labels.get('modal.auth.type')}</label>
                    <select class="form-select" id="auth-type" aria-describedby="auth-type-hint"
                        @change=${(e) => { setType(e.target.value); update(); }}>
                        ${authTypes.map(({ value }) => html`
                            <option value="${value}" ?selected=${value === state.type}>${labels.get(`auth.type.${value}`)}</option>
                        `)}
                    </select>
                    <div class="form-text" id="auth-type-hint">${labels.get(`auth.type.${state.type}.hint`)}</div>
                </div>
                ${renderField({
                    id: 'auth-host',
                    label: labels.get('modal.auth.host'),
                    value: state.host,
                    error: errors['auth-host'],
                    placeholder: definition.defaultHost || 'repo.example.org',
                    onInput: (value) => { state.host = value; },
                })}
                ${definition.hasHeaders
                    ? renderHeaderRows(state, errors, update, newRow)
                    : definition.fields.map((field) => renderField({
                        id: `auth-${field.key}`,
                        key: field.key,
                        label: labels.get(`auth.field.${field.key}`),
                        type: field.isSecret ? 'password' : 'text',
                        value: state.fields[field.key] ?? '',
                        error: errors[`auth-${field.key}`],
                        onInput: (value) => { state.fields[field.key] = value; },
                    }))}
            `;
        },
        validate: () => {
            const definition = findAuthType(state.type);
            const errors = {};
            if (!state.host.trim()) {
                errors['auth-host'] = labels.get('form.required');
            }
            if (definition.hasHeaders && headers().length === 0) {
                errors[`auth-header-name-${state.rows[0].id}`] = labels.get('modal.auth.validation.headerRequired');
            }
            for (const { key } of definition.fields) {
                if (!state.fields[key]) {
                    errors[`auth-${key}`] = labels.get('form.required');
                }
            }
            return errors;
        },
        send: () => setAuth({
            type: state.type,
            host: state.host.trim(),
            credentials: findAuthType(state.type).hasHeaders ? { headers: headers() } : { ...state.fields },
        }),
        success: () => labels.get('modal.auth.save.success', [state.host.trim()]),
        failure: labels.get('modal.auth.save.error'),
        onSuccess: () => onSuccess({ type: state.type, host: state.host.trim() }),
    });
}

function renderHeaderRows(state, errors, update, newRow) {
    return html`
        <div id="auth-header-rows">
            ${repeat(state.rows, (row) => row.id, (row) => html`
                <div class="header-row d-flex flex-wrap gap-2 align-items-end">
                    ${HEADER_FIELDS.map((field) => html`
                        <div class="flex-fill">
                            ${renderField({
                                id: `auth-header-${field.key}-${row.id}`,
                                label: labels.get(`auth.field.header.${field.key}`),
                                type: field.type,
                                value: row[field.key],
                                hint: row === state.rows[0] ? labels.get(`auth.field.header.${field.key}.hint`) : '',
                                error: errors[`auth-header-${field.key}-${row.id}`],
                                placeholder: field.placeholder,
                                onInput: (value) => { row[field.key] = value; },
                            })}
                        </div>
                    `)}
                    ${state.rows.length > 1 ? html`
                        <button type="button" class="btn btn-default mb-3 remove-header-row"
                            title="${labels.get('modal.auth.header.remove.title')}"
                            aria-label="${labels.get('modal.auth.header.remove.title')}"
                            @click=${() => { state.rows = state.rows.filter((other) => other !== row); update(); }}>
                            <typo3-backend-icon identifier="actions-delete" size="small"></typo3-backend-icon>
                        </button>
                    ` : ''}
                </div>
            `)}
        </div>
        <button type="button" class="btn btn-default" id="auth-add-header-row"
            @click=${() => { state.rows = [...state.rows, newRow()]; update(); }}>${labels.get('modal.auth.header.add')}</button>
        <div class="form-text mt-1">${labels.get('modal.auth.header.hint')}</div>
    `;
}
