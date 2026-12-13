const PRIVATE_TAB = { url: null, title: null };
const REQUEST_TIMEOUT_MS = 5000;

// Developer tools windows are left out on purpose: time spent in them counts for the page they inspect.
const WINDOW_TYPES = ['normal', 'popup', 'app'];

// The focused tab is also sent every half minute when nothing has changed. That lets the work log
// tell a missing extension from a quiet one, and notify when Chrome is no longer being tracked.
const HEARTBEAT_ALARM = 'heartbeat';
const HEARTBEAT_PERIOD_MINUTES = 0.5;

let endpointUrl = null;
let lastPublished = null;
let syncing = false;
let syncRequested = false;
let forceRequested = false;

async function getEndpointUrl() {
    if (!endpointUrl) {
        const url = chrome.runtime.getURL('config.json');
        const { server } = await fetch(url).then((response) => response.json());
        endpointUrl = `http://127.0.0.1:${server.port}${server.endpoint}`;
    }

    return endpointUrl;
}

// The url and the title are read from one tab object and sent in one request,
// so the two can never describe different windows.
async function readFocusedTab() {
    let focusedWindow = null;

    try {
        focusedWindow = await chrome.windows.getLastFocused({ populate: true, windowTypes: WINDOW_TYPES });
    } catch (e) {
        // No window is open
    }

    if (!focusedWindow || focusedWindow.incognito) {
        return PRIVATE_TAB;
    }

    const activeTab = (focusedWindow.tabs || []).find((tab) => tab.active);

    if (!activeTab || !activeTab.url) {
        return PRIVATE_TAB;
    }

    // A page that shortens its own title can cut an emoji in half. JSON.stringify writes the half that is left as a
    // lone \ud83d, which PHP refuses as a whole: the work log would then hear nothing while that tab is in front.
    // toWellFormed() puts U+FFFD (�) in its place.
    return { url: activeTab.url.toWellFormed(), title: activeTab.title ? activeTab.title.toWellFormed() : null };
}

async function publish(tab, force) {
    // Compared without the time it is sent, which differs every time
    const state = JSON.stringify(tab);

    if (!force && state === lastPublished) {
        return;
    }

    // Only a delivered tab counts as published, so a failed request is repeated on the next event
    lastPublished = null;

    try {
        const response = await fetch(await getEndpointUrl(), {
            method: 'POST',

            headers: {
                'Content-Type': 'application/json'
            },

            // In seconds since the epoch, as PHP's microtime(true): the work log sees how old the report is
            body: JSON.stringify({ ...tab, sentAt: Date.now() / 1000 }),
            signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS)
        });

        if (response.ok) {
            lastPublished = state;
        }
    } catch (e) {
        // PHP daemon not running
    }
}

// Events come in bursts. They are handled one at a time and every request carries a fresh
// snapshot, so the daemon always ends up with the latest tab, never with an older one.
async function sync(force = false) {
    syncRequested = true;
    forceRequested = forceRequested || force;

    if (syncing) {
        return;
    }

    syncing = true;

    try {
        while (syncRequested) {
            const forceNow = forceRequested;
            syncRequested = false;
            forceRequested = false;

            await publish(await readFocusedTab(), forceNow);
        }
    } finally {
        syncing = false;
    }
}

chrome.tabs.onActivated.addListener(() => sync());

chrome.tabs.onUpdated.addListener((tabId, changeInfo) => {
    if (changeInfo.status === 'complete' || 'url' in changeInfo || 'title' in changeInfo) {
        sync();
    }
});

// A window that gets the focus is always sent again, even if nothing changed since the last time.
chrome.windows.onFocusChanged.addListener(
    (windowId) => sync(windowId !== chrome.windows.WINDOW_ID_NONE),
    { windowTypes: WINDOW_TYPES }
);

chrome.webNavigation.onHistoryStateUpdated.addListener(() => sync());

chrome.alarms.onAlarm.addListener((alarm) => {
    if (alarm.name === HEARTBEAT_ALARM) {
        sync(true);
    }
});

// An alarm outlives the service worker, so it is only created when it is missing: creating it on
// every wake-up would restart its period each time. Chrome may drop it when it restarts.
chrome.alarms.get(HEARTBEAT_ALARM).then((alarm) => {
    if (!alarm) {
        chrome.alarms.create(HEARTBEAT_ALARM, { periodInMinutes: HEARTBEAT_PERIOD_MINUTES });
    }
});

sync(true);
