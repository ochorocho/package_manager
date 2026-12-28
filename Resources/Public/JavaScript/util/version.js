const VERSION_PATTERN = /^v?(\d+)\.(\d+)/;

/**
 * Classify an update by the first part of the version that changes.
 *
 * @returns {'major'|'minor'|'patch'|null} null if a version is not numeric, e.g. "dev-main"
 */
export function updateType(current, latest) {
    const from = VERSION_PATTERN.exec(current);
    const to = VERSION_PATTERN.exec(latest);
    if (from === null || to === null) {
        return null;
    }
    if (from[1] !== to[1]) {
        return 'major';
    }
    return from[2] !== to[2] ? 'minor' : 'patch';
}

const RELEASE_PATTERN = /^v?(\d+(?:\.\d+)*)(?:[-._]?(alpha|a|beta|b|rc|patch|pl|p)[.-]?(\d*))?/i;
const STABILITIES = { alpha: 0, a: 0, beta: 1, b: 1, rc: 2, stable: 3, patch: 4, pl: 4, p: 4 };

/**
 * Whether it is a branch, such as "dev-main" or "1.0.x-dev"
 */
export function isDevVersion(version) {
    return !RELEASE_PATTERN.test(version) || /-dev\b/i.test(version);
}

/**
 * Compare two releases for `Array.sort()`: "1.10.0" is newer than "1.9.0" and "1.0.0-RC1" is older than "1.0.0".
 */
export function compareVersions(first, second) {
    const [a, b] = [first, second].map((version) => {
        const [, numbers = '', stability = 'stable', count = ''] = RELEASE_PATTERN.exec(version) ?? [];
        return { numbers: numbers.split('.').map(Number), suffix: [STABILITIES[stability.toLowerCase()], Number(count)] };
    });
    const length = Math.max(a.numbers.length, b.numbers.length);
    for (let i = 0; i < length; i++) {
        const difference = (a.numbers[i] ?? 0) - (b.numbers[i] ?? 0);
        if (difference !== 0) {
            return difference;
        }
    }
    return a.suffix[0] - b.suffix[0] || a.suffix[1] - b.suffix[1];
}
