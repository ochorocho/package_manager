import { html, LitElement } from 'lit';
import labels from '~labels/package_manager.module';
import { BusyState } from '@ochorocho/package-manager/util/busy-state.js';
import { renderCard } from '@ochorocho/package-manager/util/card.js';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';

const KINDS = ['install', 'dump-autoload', 'clear-cache', 'bump'];

/**
 * `<typo3-package-manager-composer-maintenance>`
 *
 * Actions that restore, repair or maintain the installation of the project.
 */
export class ComposerMaintenance extends BusyState(LitElement) {
    createRenderRoot() {
        return this;
    }

    render() {
        return renderCard({
            icon: 'actions-cog',
            title: labels.get('maintenance.title'),
            body: html`
                <dl class="row align-items-center mb-0">
                    ${KINDS.map((kind) => html`
                        <dt class="col-sm-4 col-lg-3 mb-2">
                            <button type="button" class="btn btn-default" name="${kind}" aria-describedby="pm-${kind}-description"
                                ?disabled=${this.busy} @click=${() => runOperation(kind, [])}>${labels.get(`maintenance.${kind}.button`)}</button>
                        </dt>
                        <dd class="col-sm-8 col-lg-9 mb-2" id="pm-${kind}-description">${labels.get(`maintenance.${kind}.description`)}</dd>
                    `)}
                </dl>
            `,
        });
    }
}

customElements.define('typo3-package-manager-composer-maintenance', ComposerMaintenance);
