import { html } from 'lit';
import labels from '~labels/package_manager.module';
import { parseAnsi } from '@ochorocho/package-manager/util/ansi.js';

/**
 * Output of a command with its colors, like in a terminal. The output is not
 * trusted, so it is only ever used as text.
 */
export function renderTerminal(output) {
    // On one line, as white space is part of the output.
    return html`
        <div class="pm-terminal" tabindex="0" role="region" aria-label="${labels.get('operation.error.modal.output')}">${
            parseAnsi(output || labels.get('operation.dryRun.noOutput')).map(({ text, classes }) => classes ? html`<span class="${classes}">${text}</span>` : text)
        }</div>
    `;
}
