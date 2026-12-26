/**
 * Small formatting helpers shared across components.
 */

const ACTION_BADGE_CLASSES = {
    installing: 'badge-success',
    upgrading: 'badge-info',
    downgrading: 'badge-warning',
    removing: 'badge-danger',
};

/**
 * Map a composer operation action verb (`installing`, `upgrading`, …) to the
 * appropriate TYPO3 backend badge class. Falls back to `badge-default`.
 */
export function actionBadgeClass(action) {
    return ACTION_BADGE_CLASSES[action] ?? 'badge-default';
}
