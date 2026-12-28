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
import Notification from '@typo3/backend/notification.js';
// Moves the focus between tabs with the arrow keys and scrolls them on narrow screens.
import '@typo3/backend/tab.js';
import BrowserSession from '@typo3/backend/storage/browser-session.js';
import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import labels from '~labels/package_manager.module';
import { clearCaches } from '@ochorocho/package-manager/api/composer-api.js';
import { loadDialogStyles } from '@ochorocho/package-manager/util/dialog-styles.js';
import { EVENTS, TAB_IDS } from '@ochorocho/package-manager/util/constants.js';
import { isBusy, resumeOperation } from '@ochorocho/package-manager/util/operation-runner.js';
// Side-effect imports — register the per-tab child custom elements.
import '@ochorocho/package-manager/component/composer-info.js';
import '@ochorocho/package-manager/component/dependency-tree.js';
import '@ochorocho/package-manager/component/installed-list.js';
import '@ochorocho/package-manager/component/repositories-panel.js';
import '@ochorocho/package-manager/component/search-panel.js';

const SESSION_KEY = 'package-manager.tab';

const TABS = [
    { id: TAB_IDS.INSTALLED, icon: 'actions-folder' },
    { id: TAB_IDS.SEARCH, icon: 'actions-search' },
    { id: TAB_IDS.COMPOSER, icon: 'actions-package' },
    { id: TAB_IDS.DEPENDENCIES, icon: 'actions-pagetree-mount' },
    { id: TAB_IDS.REPOSITORIES, icon: 'actions-database' },
];

/**
 * `<typo3-package-manager>` — shell custom element for the Package
 * Manager backend module.
 *
 * Owns only the active tab id and the handler of the refresh button in the
 * document header. Each tab is a child custom element that loads + manages
 * its own data. It is created when the tab is opened first and then stays,
 * so filters and searches survive a tab change. Cross-
 * tab coordination happens via `typo3:package-manager:*` events on
 * `document` — defined in util/constants.js.
 */
export class PackageManager extends LitElement {
    static properties = {
        activeTab: { type: String, state: true },
        progressMessage: { type: String, state: true },
    };

    constructor() {
        super();
        const storedTab = BrowserSession.get(SESSION_KEY);
        this.activeTab = TABS.some((tab) => tab.id === storedTab) ? storedTab : TAB_IDS.INSTALLED;
        this.openedTabs = new Set([this.activeTab]);
        this.refreshButton = document.querySelector('[data-package-manager-refresh]');
        this._onRefresh = () => this.handleRefresh();
        this.progressMessage = '';
        this._onBusyChanged = (event) => {
            this.progressMessage = event.detail.message;
            if (this.refreshButton) {
                this.refreshButton.disabled = isBusy();
            }
        };
    }

    connectedCallback() {
        super.connectedCallback();
        loadDialogStyles();
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.refreshButton?.addEventListener('click', this._onRefresh);
        resumeOperation();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
        this.refreshButton?.removeEventListener('click', this._onRefresh);
    }

    createRenderRoot() {
        // Light DOM — inherits TYPO3 backend Bootstrap styles.
        return this;
    }

    async handleRefresh() {
        try {
            await clearCaches();
            // Tell every child component to re-fetch.
            document.dispatchEvent(new CustomEvent(EVENTS.OPERATION_COMPLETED, {
                detail: { success: true, kind: 'refresh' },
            }));
            Notification.success(labels.get('notification.success'), labels.get('shell.refresh.success'));
        } catch (error) {
            Notification.error(labels.get('notification.error'), labels.get('shell.refresh.error'));
        }
    }

    render() {
        return html`
            <div class="package-manager">
                ${this.renderHeader()}
                <div role="status">${this.progressMessage ? this.renderProgress() : nothing}</div>
                ${this.renderContent()}
            </div>
        `;
    }

    selectTab(id) {
        this.openedTabs.add(id);
        this.activeTab = id;
        BrowserSession.set(SESSION_KEY, id);
    }

    renderHeader() {
        return html`
            <div class="mb-3">
                <typo3-backend-tab-scroller>
                    <ul class="nav nav-tabs" role="tablist">
                        ${TABS.map((tab) => this.renderTab(tab))}
                    </ul>
                </typo3-backend-tab-scroller>
            </div>
        `;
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

    renderTab({ id, icon }) {
        const active = this.activeTab === id;
        return html`
            <li class="nav-item" role="presentation">
                <button class="nav-link ${active ? 'active' : ''}"
                    type="button" role="tab" id="pm-tab-${id}"
                    aria-selected="${active}" aria-controls="pm-panel-${id}"
                    tabindex="${active ? '0' : '-1'}"
                    @click=${() => this.selectTab(id)}>
                    <typo3-backend-icon identifier="${icon}" size="small"></typo3-backend-icon>
                    ${labels.get(`tab.${id}`)}
                </button>
            </li>
        `;
    }

    renderContent() {
        return TABS.map(({ id }) => html`
            <div role="tabpanel" id="pm-panel-${id}" aria-labelledby="pm-tab-${id}" ?hidden=${this.activeTab !== id}>
                ${this.openedTabs.has(id) ? this.renderPanel(id) : nothing}
            </div>
        `);
    }

    renderPanel(id) {
        switch (id) {
            case TAB_IDS.SEARCH:
                return html`<typo3-package-manager-search-panel></typo3-package-manager-search-panel>`;
            case TAB_IDS.COMPOSER:
                return html`<typo3-package-manager-composer-info></typo3-package-manager-composer-info>`;
            case TAB_IDS.DEPENDENCIES:
                return html`<typo3-package-manager-dependency-tree></typo3-package-manager-dependency-tree>`;
            case TAB_IDS.REPOSITORIES:
                return html`<typo3-package-manager-repositories></typo3-package-manager-repositories>`;
            default:
                return html`<typo3-package-manager-installed-list></typo3-package-manager-installed-list>`;
        }
    }
}

customElements.define('typo3-package-manager', PackageManager);
