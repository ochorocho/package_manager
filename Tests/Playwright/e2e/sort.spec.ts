import { test, expect } from '@playwright/test';
// @ts-expect-error plain JavaScript without types
import { rank, sortRows } from '../../../Resources/Public/JavaScript/util/sort.js';

/**
 * No browser needed: the order of values in a sorted table.
 */
type Row = { name: string; value?: string | number };
const ascending = { key: 'value', direction: 'ascending' };
const descending = { key: 'value', direction: 'descending' };

function sorted(type: string, values: (string | number | undefined)[], sort: object | null): unknown[] {
    const rows: Row[] = values.map((value, index) => ({ name: `row-${index}`, value }));

    return sortRows(rows, sort, { value: { value: (row: Row) => row.value, type } }).map((row: Row) => row.value);
}

test('Order: versions are compared as versions, branches come after the releases', () => {
    const versions = ['1.10.0', 'dev-main', '1.9.0', '', '2.0.0', '2.0.0-RC1', 'v2.0.0-beta2', '2.0.0-alpha1', '1.x-dev', '1.9'];

    expect(sorted('version', versions, ascending)).toEqual(
        ['1.9.0', '1.9', '1.10.0', '2.0.0-alpha1', 'v2.0.0-beta2', '2.0.0-RC1', '2.0.0', '1.x-dev', 'dev-main', ''],
    );
    expect(sorted('version', versions, descending)).toEqual(
        ['2.0.0', '2.0.0-RC1', 'v2.0.0-beta2', '2.0.0-alpha1', '1.10.0', '1.9.0', '1.9', 'dev-main', '1.x-dev', ''],
    );
});

test('Order: text ignores the case, empty values are always last', () => {
    expect(sorted('text', ['b', '', 'C', 'a'], ascending)).toEqual(['a', 'b', 'C', '']);
    expect(sorted('text', ['b', '', 'C', 'a'], descending)).toEqual(['C', 'b', 'a', '']);
});

test('Order: dates are compared by their time', () => {
    const dates = ['2026-01-02T00:00:00+02:00', '', '2026-01-01T23:00:00+00:00'].map((date) => Date.parse(date));

    expect(sorted('number', dates, ascending)).toEqual([dates[0], dates[2], NaN]);
    expect(sorted('number', dates, descending)).toEqual([dates[2], dates[0], NaN]);
});

test('Order: rows with the same value are sorted by name in both directions', () => {
    const rows = [{ name: 'b', value: 'x' }, { name: 'A', value: 'x' }, { name: 'c', value: 'x' }];

    for (const sort of [ascending, descending]) {
        expect(sortRows(rows, sort, { value: { value: (row: Row) => row.value } }).map(({ name }: Row) => name)).toEqual(['A', 'b', 'c']);
    }
});

test('Order: without a column the original one is kept', () => {
    expect(sorted('text', ['b', 'a'], null)).toEqual(['b', 'a']);
});

test('Order: values that are not in the list have the lowest rank', () => {
    expect(['ready', 'blocked', 'new'].map((status) => rank(['blocked', 'ready'], status))).toEqual([1, 0, 2]);
});
