/**
 * Read the message of a failed AJAX request.
 *
 * AjaxRequest rejects with an AjaxResponse for error status codes. Without
 * a JSON body the answer came from the web server or a proxy.
 */
export async function getErrorMessage(error, fallback) {
    const body = await readJson(error);
    return body?.message || fallback;
}

/**
 * True if no answer of the module arrived, so its result is unknown
 */
export async function isConnectionLost(error) {
    return (await readJson(error)) === null;
}

async function readJson(error) {
    try {
        const body = await error?.resolve?.();
        return typeof body === 'object' && body !== null ? body : null;
    } catch {
        return null;
    }
}
