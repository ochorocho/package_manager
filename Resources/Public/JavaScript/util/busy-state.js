import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { isBusy } from '@ochorocho/package-manager/util/operation-runner.js';

/**
 * Adds the property `busy` to a Lit element: true while a package operation runs.
 */
export const BusyState = (superClass) => class extends superClass {
    static properties = {
        busy: { type: Boolean, state: true },
    };

    constructor() {
        super();
        this.busy = isBusy();
        this._onBusyChanged = () => {
            this.busy = isBusy();
        };
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.BUSY_CHANGED, this._onBusyChanged);
    }
};
