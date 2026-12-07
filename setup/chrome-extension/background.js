const PRIVATE_TAB = { url: null, title: null };
const REQUEST_TIMEOUT_MS = 5000;

// Developer tools windows are left out on purpose: time spent in them counts for the page they inspect.
const WINDOW_TYPES = ['normal', 'popup', 'app'];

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

    return { url: activeTab.url, title: activeTab.title || null };
}

async function publish(tab, force) {
    const body = JSON.stringify(tab);

    if (!force && body === lastPublished) {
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

            body: body,
            signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS)
        });

        if (response.ok) {
            lastPublished = body;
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

sync(true);
