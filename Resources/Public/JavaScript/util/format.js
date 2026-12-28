import labels from '~labels/package_manager.module';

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

/**
 * Text with a number. The label needs a variant for one: `identifier` + ".one".
 */
export function formatCount(identifier, count) {
    return labels.get(count === 1 ? `${identifier}.one` : identifier, [count]);
}

/**
 * Language of the backend user, provided by the module template.
 */
function backendLocale() {
    return document.querySelector('typo3-package-manager')?.getAttribute('locale') || undefined;
}

export function formatDate(isoDate) {
    if (!isoDate) {
        return '-';
    }
    try {
        return new Date(isoDate).toLocaleDateString(backendLocale(), {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
        });
    } catch {
        return isoDate.split('T')[0] || isoDate;
    }
}

/**
 * Age of a date, such as "3 months ago"
 */
export function formatAge(isoDate) {
    const days = Math.floor((Date.now() - new Date(isoDate).getTime()) / 86_400_000);
    const [value, unit] = days < 31 ? [days, 'day'] : days < 365 ? [Math.floor(days / 30.4), 'month'] : [Math.floor(days / 365), 'year'];
    return new Intl.RelativeTimeFormat(backendLocale(), { numeric: 'auto' }).format(-value, unit);
}
