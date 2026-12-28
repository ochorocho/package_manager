/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

import { html, LitElement, nothing } from 'lit';
import BrowserSession from '@typo3/backend/storage/browser-session.js';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { loadDialogStyles } from '@ochorocho/package-manager/util/dialog-styles.js';
import { EVENTS, PAGE_IDS } from '@ochorocho/package-manager/util/constants.js';
import { isBusy, resumeOperation } from '@ochorocho/package-manager/util/operation-runner.js';
// Side-effect imports — register the custom element of each page.
import '@ochorocho/package-manager/component/composer-info.js';
import '@ochorocho/package-manager/component/dependency-tree.js';
import '@ochorocho/package-manager/component/installed-list.js';
import '@ochorocho/package-manager/component/repositories-panel.js';
import '@ochorocho/package-manager/component/search-panel.js';

const SESSION_KEY = 'package-manager.tab';

const PAGES = Object.values(PAGE_IDS);

/**
 * The same as DropDownRadio of the core, which only renders it on the server
 */
function createStatusIcon(isActive) {
    const status = document.createElement('span');
    status.className = isActive ? 'text-primary' : '';
    const icon = document.createElement('typo3-backend-icon');
    icon.setAttribute('identifier', isActive ? 'actions-dot' : 'empty-empty');
    icon.setAttribute('size', 'small');
    status.append(icon);
    return status;
}

function createHiddenText(text) {
    const element = document.createElement('span');
    element.className = 'visually-hidden';
    element.textContent = text;
    return element;
}

/**
 * `<typo3-package-manager>` — shell custom element for the Package
 * Manager backend module.
 *
 * Owns only the active page. The menu to change it is in the document
 * header, which is rendered by the server. Each page is a child custom element
 * that loads + manages its own data. It is created when the page is opened
 * first and then stays, so filters and searches survive a change of the page.
 * Coordination between pages happens via `typo3:package-manager:*` events on
 * `document` — defined in util/constants.js.
 */
export class PackageManager extends LitElement {
    static properties = {
        activePage: { type: String, state: true },
        progressMessage: { type: String, state: true },
    };

    constructor() {
        super();
        const storedPage = BrowserSession.get(SESSION_KEY);
        this.activePage = PAGES.includes(storedPage) ? storedPage : PAGE_IDS.INSTALLED;
        this.openedPages = new Set([this.activePage]);
        this.pageItems = [...document.querySelectorAll('[data-package-manager-page]')];
        this.pageToggle = this.pageItems[0].closest('.btn-group').querySelector('.dropdown-toggle');
        // The texts of the server, the labels in the browser cache can be older.
        this.pageMenuLabel = this.pageToggle.textContent.trim();
        this._onPageClick = (event) => {
            this.selectPage(event.currentTarget.dataset.packageManagerPage);
            // The menu closes, and the focus would be lost with it.
            this.pageToggle.focus();
        };
        this.progressMessage = '';
        this._onBusyChanged = (event) => {
            this.progressMessage = event.detail.message;
        };
    }

    connectedCallback() {
        super.connectedCallback();
        loadDialogStyles();
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.pageItems.forEach((item) => item.addEventListener('click', this._onPageClick));
        resumeOperation();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.pageItems.forEach((item) => item.removeEventListener('click', this._onPageClick));
    }

    createRenderRoot() {
        // Light DOM — inherits TYPO3 backend Bootstrap styles.
        return this;
    }

    updated(changedProperties) {
        if (!changedProperties.has('activePage')) {
            return;
        }
        for (const item of this.pageItems) {
            const isActive = item.dataset.packageManagerPage === this.activePage;
            const [status, icon] = item.children;
            status.replaceWith(createStatusIcon(isActive));
            if (isActive) {
                item.setAttribute('aria-current', 'page');
                this.pageToggle.replaceChildren(icon.cloneNode(true), ' ', createHiddenText(`${this.pageMenuLabel}:`), ` ${item.textContent.trim()}`);
            } else {
                item.removeAttribute('aria-current');
            }
        }
        this.pageToggle.disabled = false;
    }

    render() {
        return html`
            <div class="package-manager">
                <div role="status">${this.progressMessage ? this.renderProgress() : nothing}</div>
                ${this.renderContent()}
            </div>
        `;
    }

    selectPage(id) {
        this.openedPages.add(id);
        this.activePage = id;
        BrowserSession.set(SESSION_KEY, id);
    }

    renderProgress() {
        return html`
            <div class="callout callout-info mb-3">
                <div class="callout-icon">
                    <typo3-backend-spinner size="small"></typo3-backend-spinner>
                </div>
                <div class="callout-content">
                    <div class="callout-title">${labels.get('operation.progress.title')}</div>
                    <div class="callout-body">${this.progressMessage}</div>
                </div>
            </div>
        `;
    }

    renderContent() {
        return PAGES.map((id) => html`
            <section id="pm-page-${id}" aria-label="${labels.get(`page.${id}`)}" ?hidden=${this.activePage !== id}>
                ${this.openedPages.has(id) ? this.renderPage(id) : nothing}
            </section>
        `);
    }

    renderPage(id) {
        switch (id) {
            case PAGE_IDS.SEARCH:
                return html`<typo3-package-manager-search-panel></typo3-package-manager-search-panel>`;
            case PAGE_IDS.COMPOSER:
                return html`<typo3-package-manager-composer-info></typo3-package-manager-composer-info>`;
            case PAGE_IDS.DEPENDENCIES:
                return html`<typo3-package-manager-dependency-tree></typo3-package-manager-dependency-tree>`;
            case PAGE_IDS.REPOSITORIES:
                return html`<typo3-package-manager-repositories></typo3-package-manager-repositories>`;
            default:
                return html`<typo3-package-manager-installed-list></typo3-package-manager-installed-list>`;
        }
    }
}

customElements.define('typo3-package-manager', PackageManager);
