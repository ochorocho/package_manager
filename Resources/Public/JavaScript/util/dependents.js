import { html } from 'lit';
import labels from '~labels/package_manager.module';

/**
 * Rows of `composer why` and `composer why-not` as a list.
 */
export function renderDependents(dependents) {
    return html`
        <ul class="mb-0 ps-3">
            ${dependents.map(({ package: name, version, relation, target, constraint, isProject }) => html`
                <li>
                    <strong>${isProject ? labels.get('dependents.project') : `${name} ${version}`}</strong>
                    ${relation} ${target} ${constraint}
                </li>
            `)}
        </ul>
    `;
}
