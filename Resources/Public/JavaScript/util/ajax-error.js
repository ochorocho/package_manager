/**
 * AjaxRequest rejects with the response for HTTP errors. Returns the message
 * the server sent with it, or an empty string.
 */
export async function resolveErrorMessage(error) {
    try {
        return (await error.resolve()).message ?? '';
    } catch {
        return '';
    }
}
