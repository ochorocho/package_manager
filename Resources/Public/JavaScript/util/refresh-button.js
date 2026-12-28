import { html } from 'lit';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';

/**
 * Button in the header of a card that loads the data of its page again
 */
export function renderRefreshButton({ disabled, onClick }) {
    return html`
        <button type="button" class="btn btn-default btn-sm" name="refresh" ?disabled=${disabled} @click=${onClick}>
            <typo3-backend-icon identifier="actions-refresh" size="small"></typo3-backend-icon>
            ${labels.get('page.refresh')}
        </button>
    `;
}
