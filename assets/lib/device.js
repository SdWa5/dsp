// The editor's connection to the bridge: state store, write queue, event stream and API calls.
// Every controller imports the same instances from here.
import { referenceDefaults } from './defaults.js';
import { commandKey, SendQueue } from './queue.js';
import { Store } from './store.js';
import { t } from './i18n.js';
import { limitOf, noticeLate, Watchdog } from './net.js';
import { HistoryService } from './historyservice.js';
import { historyMessage } from './history.js';

export const HEADER = 'X-Sdwa5-Dsp';

export const store = new Store();
export const status = { connected: false, bridge: false, error: '', target: '', demo: false, riders: [] };
const listeners = { status: new Set(), meters: new Set(), limiting: new Set(), riders: new Set(), error: new Set() };

/**
 * Listens to status, meters (levels), limiting (bitmask of the outputs whose limiter works, bit 0 = Out1), riders
 * (what the gain riders do right now) or error.
 */
export function on(event, listener) {
    listeners[event].add(listener);
    return () => listeners[event].delete(listener);
}

function emit(event, data) {
    for (const listener of listeners[event]) {
        listener(data);
    }
}

/** Shows a message in the editor's error line. */
export function reportError(message) {
    emit('error', message);
}

/** Takes a bridge status from an API answer, e.g. after starting a gain rider. */
export function updateStatus(data) {
    Object.assign(status, data);
    emit('status', status);
}

export class ApiError extends Error {}

/** Leaves the editor for the login form once the server answers 401. */
function toLogin() {
    if (typeof location !== 'undefined') {
        location.assign('/login');
    }
}

/**
 * Calls the API. body: an object (sent as JSON), a string or a Blob/File (sent as it is).
 */
export async function api(path, body = undefined, method = 'POST') {
    const options = { method, headers: { [HEADER]: '1', Accept: 'application/json' } };
    if (undefined !== body) {
        const raw = 'string' === typeof body || body instanceof Blob;
        options.body = raw ? body : JSON.stringify(body);
        options.headers['Content-Type'] = raw && body instanceof Blob ? 'application/octet-stream' : 'application/json';
    }
    const limit = limitOf(path);
    if (null !== limit) {
        options.signal = AbortSignal.timeout(1000 * limit);
    }
    const failed = (error) => {
        throw 'TimeoutError' === error.name ? new ApiError(t("The board did not answer within %n% s. Check the wifi.", { n: limit })) : error;
    };
    const response = await fetch(`/api/${path}`, options).catch(failed);
    if (401 === response.status) {
        toLogin();
    }
    // An answer that is no JSON is fine, one that breaks off is not
    const data = await response.json().catch((error) => (error instanceof SyntaxError ? {} : failed(error)));
    if (!response.ok) {
        throw new ApiError(data.error ?? `HTTP ${response.status}`);
    }
    return data;
}

/** Seconds until a write that is still on its way shows as such. */
const LATE = 2;

let sentAt = 0;

export const queue = new SendQueue(
    (commands) => {
        sentAt = Date.now();
        return noticeLate(
            () => api('write', { commands }),
            LATE,
            () => emit('error', t("The board has not confirmed the last change yet.")),
            (late) => { if (late) emit('error', ''); },
        );
    },
    (error) => {
        emit('error', error.message);
        // The controls fall back to what the bridge last reported, so a mute that never arrived does not show as set
        store.fallBack(sentAt);
    },
);

let units = null;

/**
 * The editable-field registry (App\Bridge\HistoryPatch::units()), rendered into the page: every device command with
 * the state paths its arguments read. Guarded replay and the resets build their commands from it.
 */
export function getUnits() {
    units ??= typeof document === 'undefined' ? [] : JSON.parse(document.getElementById('sdwa5-dsp-history')?.textContent ?? '[]');
    return units;
}

/** Session-only history. The server supplies the editable-field registry used by guarded replay. */
export const history = new HistoryService({ store, queue, api, status, updateStatus,
    units: getUnits(),
    report: message => reportError(historyMessage(message)) });

/**
 * Sends commands in order. Commands with a key replace a queued one with the same key.
 * @param {object[]} commands
 * @param {boolean} merge false for commands that must all arrive (copy, link, presets)
 */
export function send(commands, merge = true) {
    let last;
    for (const command of commands) {
        last = queue.push(command, merge ? commandKey(command) : null);
    }
    return last ?? Promise.resolve();
}

let source = null;

/**
 * The meters come about three times a second while a device is connected, so their silence means a dead stream. A
 * second look 2 s later spares a notebook that just woke up and has its events still waiting.
 */
const watchdog = new Watchdog(10);
let silentBefore = false;

/**
 * Opens the event stream. EventSource reconnects by itself after the stream ends, and the watchdog opens a new one
 * when the wifi dropped without ending it.
 */
export function listen() {
    if (null !== source) {
        return;
    }
    open();
    setInterval(() => {
        const silent = status.connected && watchdog.silent;
        if (!silent || !silentBefore) {
            silentBefore = silent;
        } else {
            silentBefore = false;
            source.close();
            Object.assign(status, { bridge: false, error: t("No data from the board for %n% s. Check the wifi.", { n: watchdog.seconds }) });
            emit('status', status);
            open();
        }
    }, 2000);
}

function open() {
    // Also a new stream has to bring something
    watchdog.seen();
    source = new EventSource('/api/events');
    // A stream refused with 401 closes for good instead of reconnecting: the login ran out
    source.addEventListener('error', () => {
        if (EventSource.CLOSED === source.readyState) {
            toLogin();
        }
    });
    source.addEventListener('status', (e) => {
        const data = JSON.parse(e.data);
        watchdog.seen();
        if (!data.connected || (status.target && data.target !== status.target)) history.reset('History cleared after disconnecting.');
        Object.assign(status, { bridge: true }, data);
        if (!status.connected) {
            store.replace(null);
        }
        emit('status', status);
    });
    source.addEventListener('state', (e) => store.replace(JSON.parse(e.data)));
    source.addEventListener('meters', (e) => {
        const data = JSON.parse(e.data);
        watchdog.seen();
        emit('meters', data.levels);
        emit('limiting', data.limiting ?? 0);
        emit('riders', data.riders ?? []);
    });
    source.addEventListener('error', () => {
        status.bridge = false;
        emit('status', status);
    });
}

let labels = null;
let defaults = null;

/** Value lists from App\Protocol\Labels, rendered into the page. */
export function getLabels() {
    if (null === labels) {
        const node = document.getElementById('sdwa5-dsp-labels');
        labels = node ? JSON.parse(node.textContent) : {};
    }
    return labels;
}

/**
 * Factory defaults in the shape of the state (App\Model\FactoryDefaults), rendered into the page, with the input
 * gain at 0 dB (referenceDefaults()). Marks, counts and resets all compare against this.
 */
export function getDefaults() {
    if (null === defaults) {
        const node = document.getElementById('sdwa5-dsp-defaults');
        defaults = referenceDefaults(node ? JSON.parse(node.textContent) : {});
    }
    return defaults;
}
