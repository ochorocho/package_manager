/**
 * TYPO3 renders dialogs in the outer document of the backend, but the
 * stylesheet of a module is only part of the module itself. So add it there too.
 */
export function loadDialogStyles() {
    const url = new URL('../../Css/package-manager.css', import.meta.url);
    // Reuse the cache busting of the JavaScript modules.
    url.search = new URL(import.meta.url).search;

    const { document } = window.top;
    if (document.querySelector(`link[href="${url.href}"]`)) {
        return;
    }
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = url.href;
    document.head.append(link);
}
