// What the editor does when the wifi stalls: no call waits for ever, and a silent event stream is opened again.

/**
 * Seconds a short call may take. The server answers these within 5 s, with an error when the bridge does not. Takes,
 * tuning steps, uploads and DCX2496 reads run longer by nature and are not listed.
 */
const LIMITS = { write: 6, status: 6, state: 6, measuring: 6, history: 15, refresh: 15, ride: 15, unride: 15, disconnect: 15 };

/** The limit of an API path in seconds, null for none. */
export function limitOf(path) {
    return LIMITS[path] ?? null;
}

/**
 * Runs send() and calls late() once when it takes longer than `seconds`, and done(late) when it has answered, with
 * whether late() ran.
 */
export async function noticeLate(send, seconds, late, done = () => {}) {
    let called = false;
    const timer = setTimeout(() => { called = true; late(); }, seconds * 1000);
    try {
        const result = await send();
        done(called);
        return result;
    } finally {
        clearTimeout(timer);
    }
}

/** Tells whether a stream that sends all the time has gone silent since its last sign of life. */
export class Watchdog {
    constructor(seconds, clock = () => Date.now()) {
        this.seconds = seconds;
        this.clock = clock;
        this.last = null;
    }

    seen() {
        this.last = this.clock();
    }

    get silent() {
        return null !== this.last && this.clock() - this.last > this.seconds * 1000;
    }
}
