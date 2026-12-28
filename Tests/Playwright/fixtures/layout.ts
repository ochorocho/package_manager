import { expect, Locator } from '@playwright/test';

/**
 * The element shows all of its content, so only the page or the dialog scrolls.
 */
export async function expectNoScrollbar(locator: Locator): Promise<void> {
    const hidden = await locator.evaluate((element) => ({
        x: element.scrollWidth - element.clientWidth,
        y: element.scrollHeight - element.clientHeight,
    }));
    // Rounding
    expect(hidden.x).toBeLessThanOrEqual(1);
    expect(hidden.y).toBeLessThanOrEqual(1);
}
