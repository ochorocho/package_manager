import { compareVersions, isDevVersion } from './version.js';

const collator = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true });

/**
 * How values are compared. Those of a higher group are always below the
 * others, whatever the direction is, such as rows without a value.
 */
const TYPES = {
    text: {
        group: (value) => (value ? 0 : 1),
        compare: collator.compare,
    },
    number: {
        group: (value) => (Number.isFinite(value) ? 0 : 1),
        compare: (a, b) => a - b,
    },
    version: {
        group: (value) => (!value ? 2 : isDevVersion(value) ? 1 : 0),
        compare: (a, b) => (isDevVersion(a) ? collator.compare(a, b) : compareVersions(a, b)),
    },
};

/**
 * Sort the rows of a table. Rows with the same value are sorted by their name.
 *
 * @param rows
 * @param {{key: string, direction: 'ascending'|'descending'}|null} sort null keeps the order
 * @param {Object<string, {value: function, type?: 'text'|'number'|'version'}>} columns
 * @param {function} name
 * @returns {Array} a new array
 */
export function sortRows(rows, sort, columns, name = (row) => row.name) {
    if (sort === null) {
        return [...rows];
    }
    const { value, type = 'text' } = columns[sort.key];
    const { group, compare } = TYPES[type];
    const sign = sort.direction === 'descending' ? -1 : 1;

    return rows
        .map((row) => ({ row, value: value(row) }))
        .sort((a, b) => {
            const groupA = group(a.value);
            return groupA - group(b.value)
                || (groupA === group(undefined) ? 0 : sign * compare(a.value, b.value))
                || collator.compare(name(a.row), name(b.row));
        })
        .map(({ row }) => row);
}

/**
 * Value for a column that is sorted by importance instead of its text
 *
 * @param {string[]} order most important first
 */
export function rank(order, value) {
    const index = order.indexOf(value);
    return index === -1 ? order.length : index;
}
