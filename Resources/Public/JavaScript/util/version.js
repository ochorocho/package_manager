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
