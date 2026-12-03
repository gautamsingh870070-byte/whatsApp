const badgeEl = document.getElementById('statusBadge');
const titleEl = document.getElementById('statusTitle');
const reasonEl = document.getElementById('statusReason');
const authErrorEl = document.getElementById('authErrorBox');
const backendInput = document.getElementById('backendUrl');
const tokenInput = document.getElementById('deviceToken');
const saveMsgEl = document.getElementById('saveMsg');

function renderState(state) {
    const status = (state && state.status) ? state.status : 'UNKNOWN';
    badgeEl.textContent = status;
    badgeEl.className = 'badge';

    if (status === 'ACTIVE') {
        badgeEl.classList.add('badge-active');
        titleEl.textContent = 'WhatsApp Web Connected';
    } else if (status === 'CONNECTING') {
        badgeEl.classList.add('badge-checking');
        titleEl.textContent = 'Checking Connection';
    } else if (status === 'UNKNOWN') {
        badgeEl.classList.add('badge-error');
        titleEl.textContent = 'Connection Verification Failed';
    } else {
        badgeEl.classList.add('badge-error');
        titleEl.textContent = 'WhatsApp Web Not Connected';
    }

    reasonEl.textContent = (state && state.reason) ? state.reason : 'Open https://web.whatsapp.com/ and scan QR code.';
}

async function loadPopup() {
    const stored = await chrome.storage.local.get(['backendUrl', 'deviceToken', 'lastDetectedState', 'lastAuthError']);
    backendInput.value = stored.backendUrl || '';
    tokenInput.value = stored.deviceToken || '';

    if (stored.lastAuthError) {
        authErrorEl.textContent = stored.lastAuthError;
        authErrorEl.style.display = 'block';
    } else {
        authErrorEl.style.display = 'none';
    }

    if (stored.lastDetectedState) {
        renderState(stored.lastDetectedState);
    }

    chrome.runtime.sendMessage({ type: 'POPUP_SYNC_NOW' }, (res) => {
        if (res && res.state) {
            renderState(res.state);
        }
    });
}

document.getElementById('btnVerifyNow').addEventListener('click', () => {
    titleEl.textContent = 'Checking Connection';
    chrome.runtime.sendMessage({ type: 'POPUP_SYNC_NOW' }, (res) => {
        if (res && res.state) {
            renderState(res.state);
        }
    });
});

document.getElementById('btnSave').addEventListener('click', async () => {
    const backendUrl = backendInput.value.trim().replace(/\/+$/, '');
    const deviceToken = tokenInput.value.trim();

    if (!backendUrl || !deviceToken) {
        saveMsgEl.textContent = 'Both Backend URL and Device Token are required.';
        return;
    }

    const isHttps = backendUrl.startsWith('https://');
    const isLocal = /^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?(\/|$)/i.test(backendUrl);
    if (!isHttps && !isLocal) {
        saveMsgEl.textContent = 'HTTPS is required for non-localhost servers.';
        return;
    }

    await chrome.storage.local.set({ backendUrl, deviceToken });
    await chrome.storage.local.remove('lastAuthError');
    saveMsgEl.textContent = 'Saved. Verifying connection...';

    chrome.runtime.sendMessage({ type: 'CONFIG_UPDATED' }, (res) => {
        saveMsgEl.textContent = 'Connected and synced.';
        if (res && res.state) {
            renderState(res.state);
        }
        loadPopup();
    });
});

document.getElementById('btnDisconnect').addEventListener('click', async () => {
    await chrome.storage.local.remove(['backendUrl', 'deviceToken', 'lastAuthError']);
    backendInput.value = '';
    tokenInput.value = '';
    saveMsgEl.textContent = 'Device configuration cleared.';
});

loadPopup();
