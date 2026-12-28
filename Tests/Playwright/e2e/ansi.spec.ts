import { test, expect } from '@playwright/test';
// @ts-expect-error plain JavaScript without types
import { parseAnsi } from '../../../Resources/Public/JavaScript/util/ansi.js';

/**
 * No browser needed: the colors of a terminal become classes.
 */
const outputs: [string, string, { text: string; classes: string }[]][] = [
    ['text without colors', 'a\nb', [{ text: 'a\nb', classes: '' }]],
    ['foreground and its end', '- \x1b[32ma/b\x1b[39m (1.0)', [
        { text: '- ', classes: '' }, { text: 'a/b', classes: 'pm-ansi-green' }, { text: ' (1.0)', classes: '' },
    ]],
    ['foreground and background', '\x1b[37;41mError\x1b[39;49m', [{ text: 'Error', classes: 'pm-ansi-white pm-ansi-bg-red' }]],
    ['bright, bold and underlined', '\x1b[1;4;91ma\x1b[22mb\x1b[24mc\x1b[0md', [
        { text: 'a', classes: 'pm-ansi-red pm-ansi-bold pm-ansi-underline' },
        { text: 'b', classes: 'pm-ansi-red pm-ansi-underline' },
        { text: 'c', classes: 'pm-ansi-red' },
        { text: 'd', classes: '' },
    ]],
    ['reset without a number', '\x1b[31ma\x1b[mb', [{ text: 'a', classes: 'pm-ansi-red' }, { text: 'b', classes: '' }]],
    ['colors of larger palettes', '\x1b[38;5;31ma\x1b[48;2;1;4;31mb', [{ text: 'ab', classes: '' }]],
    ['unknown and incomplete sequences', 'a\x1b[99mb\x1b[2Kc\x1b[?25ld\x1b[3', [{ text: 'abcd', classes: '' }]],
    ['HTML is text', '\x1b[31m<img src=x>\x1b[39m', [{ text: '<img src=x>', classes: 'pm-ansi-red' }]],
    ['nothing', '', []],
];

for (const [name, output, parts] of outputs) {
    test(`Terminal colors: ${name}`, () => {
        expect(parseAnsi(output)).toEqual(parts);
    });
}
