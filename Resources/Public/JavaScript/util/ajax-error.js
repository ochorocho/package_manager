/**
 * AjaxRequest rejects with the response for HTTP errors. Returns the message
 * the server sent with it, or an empty string.
 */
export async function resolveErrorMessage(error) {
    return (await resolveErrorData(error)).message ?? '';
}

/**
 * All data of the server for an error: "message", and "field" if an input is wrong
 */
export async function resolveErrorData(error) {
    try {
        return await error.resolve();
    } catch {
        return {};
    }
}
