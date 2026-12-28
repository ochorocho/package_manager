import { html, nothing } from 'lit';
import labels from '~labels/package_manager.module';
import { runOperation } from '@ochorocho/package-manager/util/operation-runner.js';
import { confirmWizard } from '@ochorocho/package-manager/util/upgrade-modal.js';

async function runWizard(wizard) {
    const options = await confirmWizard(wizard);
    if (options !== null) {
        await runOperation('upgrade-wizard', [wizard.identifier], { displayName: wizard.title, options, isConfirmed: true });
    }
}

/**
 * Upgrade wizards that have to run, one by one.
 */
export function renderWizards(wizards, isBusy) {
    return wizards.length === 0 ? nothing : html`
        <ul class="list-unstyled mt-2">
            ${wizards.map((wizard) => html`
                <li class="mb-2">
                    <button type="button" class="btn btn-default btn-sm" ?disabled=${isBusy}
                        aria-label="${labels.get('upgrade.wizard.run.of', [wizard.title])}"
                        @click=${() => runWizard(wizard)}>${labels.get('upgrade.wizard.run')}</button>
                    ${wizard.title}
                </li>
            `)}
        </ul>
    `;
}
