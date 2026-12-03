const WHATSAPP_WEB_URL_PATTERN = 'https://web.whatsapp.com/*';
const HEARTBEAT_ALARM = 'wa-web-heartbeat';
let isPollLoopRunning = false;

async function getConfig() {
    const data = await chrome.storage.local.get(['backendUrl', 'deviceToken']);
    const backendUrl = String(data.backendUrl || '').trim().replace(/\/+$/, '');
    const deviceToken = String(data.deviceToken || '').trim();
    return { backendUrl, deviceToken };
}

function isTransportSecure(backendUrl) {
    if (!backendUrl) return false;
    if (backendUrl.startsWith('https://')) return true;
    return /^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?(\/|$)/i.test(backendUrl);
}

async function detectLiveSessionState() {
    try {
        const tabs = await chrome.tabs.query({ url: WHATSAPP_WEB_URL_PATTERN });
        if (!tabs || tabs.length === 0) {
            return {
                status: 'NOT_OPEN',
                reason: 'WhatsApp Web tab is not open in Chrome.',
            };
        }

        // Prefer an active or non-discarded WhatsApp Web tab
        const targetTab = tabs.find((t) => !t.discarded && t.active) || tabs.find((t) => !t.discarded) || tabs[0];

        if (!targetTab || targetTab.discarded) {
            return {
                status: 'NOT_OPEN',
                reason: 'WhatsApp Web tab is discarded or unloaded.',
            };
        }

        if (targetTab.status === 'loading') {
            return {
                status: 'CONNECTING',
                reason: 'WhatsApp Web tab is currently loading.',
            };
        }

        const response = await new Promise((resolve) => {
            const timer = setTimeout(() => {
                resolve({
                    status: 'UNKNOWN',
                    reason: 'Timed out waiting for WhatsApp Web content script.',
                });
            }, 1500);

            chrome.tabs.sendMessage(targetTab.id, { type: 'CHECK_WHATSAPP_WEB_SESSION' }, (res) => {
                clearTimeout(timer);
                if (chrome.runtime.lastError || !res || !res.status) {
                    resolve({
                        status: 'UNKNOWN',
                        reason: chrome.runtime.lastError?.message || 'Unable to verify WhatsApp Web tab.',
                    });
                    return;
                }
                resolve(res);
            });
        });

        return response;
    } catch (err) {
        return {
            status: 'UNKNOWN',
            reason: 'Tab inspection failed: ' + (err?.message || 'unknown'),
        };
    }
}

async function pushStatus(state) {
    await chrome.storage.local.set({
        lastDetectedState: {
            status: state.status,
            reason: state.reason || '',
            updatedAt: Date.now(),
        },
    });

    const { backendUrl, deviceToken } = await getConfig();
    if (!backendUrl || !deviceToken || !isTransportSecure(backendUrl)) {
        return null;
    }

    try {
        const res = await fetch(`${backendUrl}/api/extension/whatsapp-web/status`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'Authorization': `Bearer ${deviceToken}`,
            },
            body: JSON.stringify({
                status: state.status,
                reason: state.reason || null,
            }),
        });
        return res.ok;
    } catch (_) {
        return false;
    }
}

async function submitChallengeResponse(nonce, state) {
    const { backendUrl, deviceToken } = await getConfig();
    if (!backendUrl || !deviceToken || !isTransportSecure(backendUrl)) {
        return;
    }

    await fetch(`${backendUrl}/api/extension/whatsapp-web/verify`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'Authorization': `Bearer ${deviceToken}`,
        },
        body: JSON.stringify({
            nonce,
            status: state.status,
            reason: state.reason || null,
        }),
    });
}

async function runPollLoop() {
    if (isPollLoopRunning) return;
    isPollLoopRunning = true;

    try {
        while (true) {
            const { backendUrl, deviceToken } = await getConfig();
            if (!backendUrl || !deviceToken || !isTransportSecure(backendUrl)) {
                await new Promise((r) => setTimeout(r, 3000));
                continue;
            }

            try {
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 7000);

                const res = await fetch(`${backendUrl}/api/extension/whatsapp-web/poll?wait=3`, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'Authorization': `Bearer ${deviceToken}`,
                    },
                    signal: controller.signal,
                });

                clearTimeout(timeout);

                if (res.status === 401 || res.status === 403) {
                    await chrome.storage.local.set({
                        lastAuthError: `Backend rejected token (HTTP ${res.status}). Re-pair extension.`,
                    });
                    await new Promise((r) => setTimeout(r, 5000));
                    continue;
                }

                if (res.ok) {
                    await chrome.storage.local.remove('lastAuthError');
                    const data = await res.json();
                    if (data && data.has_challenge && data.nonce) {
                        const liveState = await detectLiveSessionState();
                        await submitChallengeResponse(data.nonce, liveState);
                        await chrome.storage.local.set({
                            lastDetectedState: {
                                status: liveState.status,
                                reason: liveState.reason || '',
                                updatedAt: Date.now(),
                            },
                        });
                    }
                }
            } catch (_) {
                await new Promise((r) => setTimeout(r, 1500));
            }
        }
    } finally {
        isPollLoopRunning = false;
    }
}

async function syncNow() {
    const state = await detectLiveSessionState();
    await pushStatus(state);
    return state;
}

chrome.runtime.onInstalled.addListener(() => {
    chrome.alarms.create(HEARTBEAT_ALARM, { periodInMinutes: 0.25 });
    syncNow();
    runPollLoop();
});

chrome.runtime.onStartup.addListener(() => {
    chrome.alarms.create(HEARTBEAT_ALARM, { periodInMinutes: 0.25 });
    syncNow();
    runPollLoop();
});

chrome.alarms.onAlarm.addListener((alarm) => {
    if (alarm.name === HEARTBEAT_ALARM) {
        syncNow();
        runPollLoop();
    }
});

chrome.tabs.onRemoved.addListener(() => {
    setTimeout(syncNow, 250);
});

chrome.tabs.onUpdated.addListener((_tabId, changeInfo, tab) => {
    if (tab?.url?.startsWith('https://web.whatsapp.com/') && changeInfo.status === 'complete') {
        syncNow();
    }
});

chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
    if (!message || !message.type) return false;

    if (message.type === 'WHATSAPP_WEB_STATE_CHANGED') {
        pushStatus({ status: message.status, reason: message.reason });
        return false;
    }

    if (message.type === 'POPUP_SYNC_NOW') {
        syncNow().then((state) => sendResponse({ success: true, state }));
        return true;
    }

    if (message.type === 'CONFIG_UPDATED') {
        syncNow().then((state) => {
            runPollLoop();
            sendResponse({ success: true, state });
        });
        return true;
    }

    return false;
});

// Wake poll loop immediately on worker load
chrome.alarms.create(HEARTBEAT_ALARM, { periodInMinutes: 0.25 });
runPollLoop();
