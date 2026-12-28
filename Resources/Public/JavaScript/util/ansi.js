/**
 * Colors of a terminal. Without dependencies, so it is tested without a browser.
 */
const COLORS = ['black', 'red', 'green', 'yellow', 'blue', 'magenta', 'cyan', 'white'];

/**
 * All escape sequences, also incomplete ones. Only colors ("m") are used.
 */
const SEQUENCE = /\x1b(?:\[([0-?]*)[ -/]*([@-~]?)|[^[]?)/g;

function applyCodes(style, codes) {
    for (let i = 0; i < codes.length; i++) {
        const code = codes[i];
        if (code === 0) {
            style = {};
        } else if (code === 1) {
            style = { ...style, bold: true };
        } else if (code === 4) {
            style = { ...style, underline: true };
        } else if (code === 22) {
            style = { ...style, bold: false };
        } else if (code === 24) {
            style = { ...style, underline: false };
        } else if (code === 38 || code === 48) {
            // Colors of the larger palettes are not shown: "38;5;n" and "38;2;r;g;b"
            i += codes[i + 1] === 2 ? 4 : 2;
        } else if (code === 39) {
            style = { ...style, color: null };
        } else if (code === 49) {
            style = { ...style, background: null };
        } else if (code >= 30 && code <= 37 || code >= 90 && code <= 97) {
            style = { ...style, color: COLORS[code % 10] };
        } else if (code >= 40 && code <= 47 || code >= 100 && code <= 107) {
            style = { ...style, background: COLORS[code % 10] };
        }
    }
    return style;
}

function toClasses({ color, background, bold, underline }) {
    return [
        color && `pm-ansi-${color}`,
        background && `pm-ansi-bg-${background}`,
        bold && 'pm-ansi-bold',
        underline && 'pm-ansi-underline',
    ].filter(Boolean).join(' ');
}

/**
 * Split the output of a command into parts with the same style.
 *
 * @param {string} output
 * @returns {{text: string, classes: string}[]}
 */
export function parseAnsi(output) {
    const parts = [];
    let style = {};
    let position = 0;
    const add = (text) => {
        if (text === '') {
            return;
        }
        const classes = toClasses(style);
        const last = parts.at(-1);
        if (last?.classes === classes) {
            last.text += text;
        } else {
            parts.push({ text, classes });
        }
    };

    for (const match of output.matchAll(SEQUENCE)) {
        add(output.slice(position, match.index));
        position = match.index + match[0].length;
        if (match[2] === 'm') {
            style = applyCodes(style, match[1].split(';').map(Number));
        }
    }
    add(output.slice(position));

    return parts;
}
