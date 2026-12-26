import { html, LitElement } from 'lit';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { isBusy, runOperation } from '@ochorocho/package-manager/util/operation-runner.js';

const KINDS = ['install', 'dump-autoload', 'clear-cache', 'bump'];

/**
 * `<typo3-package-manager-composer-maintenance>`
 *
 * Actions that restore, repair or maintain the installation of the project.
 */
export class ComposerMaintenance extends LitElement {
    static properties = {
        busy: { type: Boolean, state: true },
    };

    constructor() {
        super();
        this.busy = isBusy();
        this._onBusyChanged = () => {
            this.busy = isBusy();
        };
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
    }

    render() {
        return html`
            <div class="card mb-4">
                <div class="card-header">
                    <div class="card-icon">
                        <typo3-backend-icon identifier="actions-cog" size="small"></typo3-backend-icon>
                    </div>
                    <div class="card-header-body">
                        <h2 class="card-title">${labels.get('maintenance.title')}</h2>
                    </div>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        ${KINDS.map((kind) => html`
                            <dt class="col-sm-4 col-lg-3 mb-2">
                                <button type="button" class="btn btn-default" name="${kind}" aria-describedby="pm-${kind}-description"
                                    ?disabled=${this.busy} @click=${() => runOperation(kind, [])}>${labels.get(`maintenance.${kind}.button`)}</button>
                            </dt>
                            <dd class="col-sm-8 col-lg-9" id="pm-${kind}-description">${labels.get(`maintenance.${kind}.description`)}</dd>
                        `)}
                    </dl>
                </div>
            </div>
        `;
    }
}

customElements.define('typo3-package-manager-composer-maintenance', ComposerMaintenance);
