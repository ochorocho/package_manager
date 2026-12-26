import { html } from 'lit';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';

/**
 * Loading and error state shared by all panels.
 */
export function renderLoading(message) {
    return html`
        <div class="text-center py-5" role="status">
            <typo3-backend-spinner size="medium"></typo3-backend-spinner>
            <p class="mt-2 mb-0">${message}</p>
        </div>
    `;
}

/**
 * @param message what failed
 * @param detail  reason given by the server, if any
 * @param retry   callback of the "Try again" button
 */
export function renderError({ message, detail = '', retry }) {
    return html`
        <div class="callout callout-danger" role="alert">
            <div class="callout-icon">
                <span class="icon-emphasized">
                    <typo3-backend-icon identifier="actions-exclamation-circle" size="small"></typo3-backend-icon>
                </span>
            </div>
            <div class="callout-content">
                <div class="callout-title">${message}</div>
                <div class="callout-body">
                    ${detail ? html`<p>${detail}</p>` : ''}
                    <button type="button" class="btn btn-default" @click=${retry}>${labels.get('state.retry')}</button>
                </div>
            </div>
        </div>
    `;
}
