/**
 * Small formatting helpers shared across components.
 */

const ACTION_BADGE_CLASSES = {
    installing: 'badge-success',
    updating: 'badge-info',
    downgrading: 'badge-warning',
    removing: 'badge-danger',
    bumping: 'badge-info',
};

/**
 * Map a composer operation action verb (`installing`, `updating`, …) to the
 * appropriate TYPO3 backend badge class. Falls back to `badge-default`.
 */
export function actionBadgeClass(action) {
    return ACTION_BADGE_CLASSES[action] ?? 'badge-default';
}
