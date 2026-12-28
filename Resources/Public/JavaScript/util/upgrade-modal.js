import { html, nothing } from 'lit';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import labels from '~labels/package_manager.module';

/**
 * Commands that also work if the backend does not.
 */
export function renderCommands(title, commands) {
    return html`
        <h3 class="h4 mt-3">${title}</h3>
        <pre class="pm-upgrade-command">${commands.join('\n')}</pre>
    `;
}

/**
 * @param buttons  array of { text, btnClass, name, value }
 * @returns the value of the clicked button, null if the dialog is closed in another way
 */
function ask({ title, content, severity, buttons, onShown = () => {} }) {
    return new Promise((resolve) => {
        let answer = null;
        const modal = Modal.advanced({
            title,
            content,
            severity,
            size: Modal.sizes.medium,
            buttons: [
                { text: labels.get('modal.button.cancel'), btnClass: 'btn-default', name: 'cancel', trigger: (_e, current) => current.hideModal() },
                ...buttons.map(({ value, ...button }) => ({
                    ...button,
                    trigger: (_e, current) => {
                        answer = value;
                        current.hideModal();
                    },
                })),
            ],
        });
        modal.addEventListener('typo3-modal-shown', () => onShown(modal), { once: true });
        modal.addEventListener('typo3-modal-hidden', () => resolve(answer), { once: true });
    });
}

/**
 * The last question before an upgrade. The module may not be available after
 * it, so this is where the user learns how to go on or back.
 *
 * @param commands { continue, restore }
 * @returns the parameter for the server, null if the user cancels
 */
export function confirmUpgrade(major, commands) {
    return ask({
        title: labels.get('upgrade.confirm.title', [major]),
        severity: SeverityEnum.warning,
        content: html`
            <p>${labels.get('upgrade.confirm.risk')}</p>
            ${renderCommands(labels.get('upgrade.commands.continue'), commands.continue)}
            ${renderCommands(labels.get('upgrade.commands.restore'), commands.restore)}
            <p>${labels.get('upgrade.commands.restore.database')}</p>
            <div class="form-check">
                <input type="checkbox" class="form-check-input" id="pm-upgrade-backup">
                <label class="form-check-label" for="pm-upgrade-backup">${labels.get('upgrade.confirm.backup')}</label>
            </div>
        `,
        buttons: [{ text: labels.get('upgrade.start.button', [major]), btnClass: 'btn-warning', name: 'start-upgrade', value: { hasBackup: true } }],
        onShown: (modal) => {
            const start = modal.querySelector('button[name="start-upgrade"]');
            const checkbox = modal.querySelector('#pm-upgrade-backup');
            start.disabled = !checkbox.checked;
            checkbox.addEventListener('change', () => {
                start.disabled = !checkbox.checked;
            });
        },
    });
}

/**
 * Explains a wizard and asks its question, if it has one.
 *
 * @returns the parameters for the server, null if the user cancels
 */
export function confirmWizard({ title, description, question }) {
    const buttons = question && !question.isRequired
        ? [{ text: question.deny, btnClass: 'btn-default', name: 'deny', value: { denyWizard: true } }]
        : [];
    return ask({
        title,
        severity: SeverityEnum.info,
        content: html`
            <p class="pm-preserve-lines">${description}</p>
            ${question ? html`
                <h3 class="h4">${question.title}</h3>
                <p class="pm-preserve-lines mb-0">${question.message}</p>
            ` : nothing}
        `,
        buttons: [
            ...buttons,
            { text: question?.confirm || labels.get('upgrade.wizard.run'), btnClass: 'btn-primary', name: 'confirm', value: { denyWizard: false } },
        ],
    });
}
