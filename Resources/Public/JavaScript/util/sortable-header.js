import { html, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import coreLabels from '~labels/core.core';

const DIRECTIONS = [
    { direction: 'ascending', icon: 'actions-sort-amount-up', label: 'labels.sorting.asc' },
    { direction: 'descending', icon: 'actions-sort-amount-down', label: 'labels.sorting.desc' },
];

/**
 * Header of a table column with a menu to sort by it.
 *
 * Looks like `@typo3/backend/sortable-table.js` of the core, which moves the
 * rows on its own and would get in the way of Lit.
 *
 * @param table         unique name of the table, for the IDs of the menus
 * @param column        key of the column
 * @param label
 * @param sort          current order, null for the original one
 * @param onSort        called with the new order
 * @param originalLabel adds an entry to go back to the original order
 */
export function renderSortableHeader({ table, column, label, sort, onSort, originalLabel = null }) {
    const id = `pm-sort-${table}-${column}`;
    const current = sort?.key === column ? sort.direction : null;
    const select = (event, newSort) => {
        event.currentTarget.closest('[popover]').hidePopover();
        if (newSort?.key !== sort?.key || newSort?.direction !== sort?.direction) {
            onSort(newSort);
        }
    };
    const entry = (text, isCurrent, newSort) => html`
        <button type="button" class="dropdown-item" aria-current=${isCurrent ? 'true' : nothing} @click=${(event) => select(event, newSort)}>
            <span class="dropdown-item-columns">
                <span class="dropdown-item-column dropdown-item-column-icon text-primary">
                    <typo3-backend-icon identifier="${isCurrent ? 'actions-dot' : 'empty-empty'}" size="small"></typo3-backend-icon>
                </span>
                <span class="dropdown-item-column dropdown-item-column-title">${text}</span>
            </span>
        </button>
    `;

    return html`
        <th aria-sort=${current ?? nothing}>
            <div class="dropdown">
                <button type="button" class="dropdown-toggle dropdown-toggle-link" popovertarget="${id}">
                    ${label}
                    <span class="pm-sort-direction text-primary">
                        <typo3-backend-icon size="small"
                            identifier="${DIRECTIONS.find(({ direction }) => direction === current)?.icon ?? 'empty-empty'}"></typo3-backend-icon>
                    </span>
                </button>
                <div class="dropdown-menu" id="${id}" popover>
                    ${DIRECTIONS.map(({ direction, label: text }) => entry(coreLabels.get(text), direction === current, { key: column, direction }))}
                    ${originalLabel !== null ? entry(originalLabel, sort === null, null) : nothing}
                </div>
            </div>
        </th>
    `;
}
