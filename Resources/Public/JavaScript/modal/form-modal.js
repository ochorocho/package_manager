import { html, render, nothing } from 'lit';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import Notification from '@typo3/backend/notification.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { resolveErrorData } from '@ochorocho/package-manager/util/ajax-error.js';

/**
 * Text input with label, hint and validation message, all connected to it.
 */
export function renderField({ id, label, type = 'text', value, hint = '', error = '', placeholder = '', onInput, key = nothing }) {
    const describedBy = [hint ? `${id}-hint` : '', error ? `${id}-error` : ''].filter(Boolean).join(' ');
    return html`
        <div class="mb-3">
            <label class="form-label" for="${id}">${label}</label>
            <input type="${type}" class="form-control ${error ? 'is-invalid' : ''} ${key === nothing ? '' : 'auth-field'}"
                id="${id}" data-key=${key} placeholder="${placeholder}"
                autocomplete="${type === 'password' ? 'new-password' : 'off'}"
                aria-required="true" aria-invalid="${error ? 'true' : 'false'}"
                aria-describedby=${describedBy || nothing}
                .value=${value} @input=${(e) => onInput(e.target.value)}>
            ${hint ? html`<div class="form-text" id="${id}-hint">${hint}</div>` : nothing}
            ${error ? html`<div class="invalid-feedback d-block" id="${id}-error">${error}</div>` : nothing}
        </div>
    `;
}

/**
 * Open a modal with a form. It stays open until the request succeeds, so a
 * failure never loses the input.
 *
 * The body is rendered with lit's `render()` instead of a custom element:
 * TYPO3 mounts modals in the parent document, where the elements of this
 * module aren't registered. `creationScope` creates icons and spinners there
 * as well, those of this document stay empty.
 *
 * @param options.title       modal title
 * @param options.submit      { text, btnClass, name } of the submit button
 * @param options.template    (errors, update) => template of the form fields
 * @param options.validate    () => object of field id => error message
 * @param options.send        ({ force }) => promise of the server's response
 * @param options.progress    shown while the request is running
 * @param options.forceLabel  button to send it again with "force", if the server allows that
 * @param options.success     message after the request succeeded
 * @param options.fieldIds    field name of the server => id, to show its error at the field
 * @param options.failure     message if the server gives no reason
 * @param options.onSuccess   called after the request succeeded
 */
export function openFormModal({
    title,
    submit,
    template,
    validate = () => ({}),
    send,
    success,
    failure,
    fieldIds = {},
    progress = '',
    forceLabel = '',
    onSuccess,
    severity = SeverityEnum.info,
    size = Modal.sizes.medium,
}) {
    let mountPoint = null;
    let errors = {};
    let failureMessage = '';
    let sending = false;
    let canForce = false;

    const update = () => {
        if (!mountPoint) {
            return;
        }
        render(html`
            <form @submit=${handleSubmit} @input=${resetForce} @change=${resetForce} novalidate>
                ${failureMessage ? html`
                    <div class="callout callout-danger" role="alert">
                        <div class="callout-content"><div class="callout-body">${failureMessage}</div></div>
                    </div>
                ` : nothing}
                ${template(errors, update)}
                ${canForce ? html`
                    <button type="button" class="btn btn-warning" name="force" @click=${() => handleSubmit(null, true)}>${forceLabel}</button>
                ` : nothing}
                <div role="status">${sending && progress ? html`<typo3-backend-spinner size="small"></typo3-backend-spinner> ${progress}` : nothing}</div>
                <button type="submit" hidden></button>
            </form>
        `, mountPoint, { creationScope: mountPoint.ownerDocument });
        const button = modal.querySelector(`button[name="${submit.name}"]`);
        if (button) {
            button.disabled = sending;
        }
    };

    const focusFirstInvalid = () => {
        const [id] = Object.keys(errors);
        if (id) {
            mountPoint.querySelector(`#${id}`)?.focus();
        }
    };

    // The answer belongs to the values that were sent.
    const resetForce = () => {
        if (canForce) {
            canForce = false;
            update();
        }
    };

    const handleSubmit = async (event, force = false) => {
        event?.preventDefault();
        if (sending) {
            return;
        }
        failureMessage = '';
        canForce = false;
        errors = validate();
        if (Object.keys(errors).length > 0) {
            update();
            focusFirstInvalid();
            return;
        }

        sending = true;
        update();
        try {
            const data = await send({ force });
            if (data.status === 'ok') {
                modal.hideModal();
                Notification.success(labels.get('notification.success'), success());
                if (data.notice) {
                    Notification.info(title, data.notice);
                }
                onSuccess?.();
                return;
            }
            failureMessage = data.errorOutput || data.message || failure;
        } catch (error) {
            console.error(error);
            const { message, field, canForce: isForceAllowed = false } = await resolveErrorData(error);
            if (message && fieldIds[field]) {
                errors = { [fieldIds[field]]: message };
            } else {
                failureMessage = message || failure;
            }
            canForce = isForceAllowed;
        }
        sending = false;
        update();
        focusFirstInvalid();
    };

    const modal = Modal.advanced({
        title,
        content: html`<div class="package-manager-form-mount"></div>`,
        size,
        severity,
        buttons: [
            {
                text: labels.get('modal.button.cancel'),
                btnClass: 'btn-default',
                name: 'cancel',
                trigger: (_e, modalElement) => modalElement.hideModal(),
            },
            { ...submit, trigger: () => handleSubmit() },
        ],
    });

    const mount = () => {
        mountPoint ??= modal.querySelector('.package-manager-form-mount');
        update();
    };
    modal.addEventListener('typo3-modal-shown', mount, { once: true });
    queueMicrotask(mount);
}
