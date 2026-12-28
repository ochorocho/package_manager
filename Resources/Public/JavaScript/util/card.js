import { html, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';

/**
 * Card of the TYPO3 backend with an icon and a title.
 *
 * @param subtitle text or template below the title
 * @param actions  buttons at the right of the header
 * @param sticky   keep the header visible while the page is scrolled
 * @param body     content with padding
 * @param content  content that uses the full width, such as a table
 */
export function renderCard({ icon, title, subtitle = '', actions = nothing, sticky = false, body = nothing, content = nothing }) {
    return html`
        <div class="card mb-4">
            <div class="card-header pm-card-header ${sticky ? 'pm-card-header-sticky' : ''}">
                <div class="card-icon">
                    <typo3-backend-icon identifier="${icon}" size="small"></typo3-backend-icon>
                </div>
                <div class="card-header-body">
                    <h2 class="card-title">${title}</h2>
                    ${subtitle ? html`<span class="card-subtitle">${subtitle}</span>` : nothing}
                </div>
                ${actions === nothing ? nothing : html`<div class="pm-card-actions">${actions}</div>`}
            </div>
            ${body === nothing ? nothing : html`<div class="card-body">${body}</div>`}
            ${content}
        </div>
    `;
}
