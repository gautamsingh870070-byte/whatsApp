(() => {
    const STATES = {
        NOT_LOGGED_IN: 'NOT_LOGGED_IN',
        CONNECTING: 'CONNECTING',
        ACTIVE: 'ACTIVE',
        DISCONNECTED: 'DISCONNECTED',
        UNKNOWN: 'UNKNOWN',
    };

    function isVisible(el) {
        if (!el) return false;
        const style = window.getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') {
            return false;
        }
        const rect = el.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }

    function hasAnyVisible(selectors) {
        for (const selector of selectors) {
            const nodes = document.querySelectorAll(selector);
            for (const node of nodes) {
                if (isVisible(node)) {
                    return true;
                }
            }
        }
        return false;
    }

    function bodyTextIncludes(phrases) {
        const text = (document.body?.innerText || '').toLowerCase();
        return phrases.some((p) => text.includes(p.toLowerCase()));
    }

    let wasEverActive = false;

    function detectWhatsAppWebState() {
        try {
            if (typeof navigator !== 'undefined' && navigator.onLine === false) {
                return {
                    status: STATES.DISCONNECTED,
                    reason: 'Browser reports offline network connection.',
                };
            }

            // 1. Detect QR code / Login screen
            const qrVisible = hasAnyVisible([
                '[data-testid="qrcode"]',
                'canvas[aria-label*="Scan"]',
                'canvas[aria-label*="QR"]',
                'div[data-ref] canvas',
            ]);
            const loginPromptVisible = bodyTextIncludes([
                'steps to log in',
                'log into whatsapp web',
                'log in to whatsapp',
                'scan the qr code',
                'link with phone number',
            ]);

            const chatWorkspaceVisible = hasAnyVisible([
                '#pane-side',
                '[data-testid="chat-list"]',
                '[aria-label="Chat list"]',
            ]);

            if (qrVisible || (loginPromptVisible && !chatWorkspaceVisible)) {
                wasEverActive = false;
                return {
                    status: STATES.NOT_LOGGED_IN,
                    reason: 'WhatsApp Web QR code or login screen is visible.',
                };
            }

            // 2. Detect explicit Disconnected / Conflict / Phone unreachable banners
            const disconnectedBannerVisible = hasAnyVisible([
                '[data-testid="alert-phone-disconnected"]',
                '[data-testid="alert-computer-disconnected"]',
                '[data-testid="popup-controls-ok"]',
            ]) || bodyTextIncludes([
                'computer not connected',
                'phone not connected',
                'whatsapp is open in another window',
                'trying to reach phone',
                'make sure your computer has an active internet connection',
            ]);

            if (disconnectedBannerVisible) {
                return {
                    status: STATES.DISCONNECTED,
                    reason: 'WhatsApp Web reports a disconnected session or another active window.',
                };
            }

            // 3. Detect Connecting / Initial Sync / Startup Loading state
            const loadingVisible = hasAnyVisible([
                '[data-testid="startup"]',
                '[data-testid="wa-web-loading"]',
                'progress',
            ]) || bodyTextIncludes([
                'loading your chats',
                'organizing your messages',
                'connecting...',
                'starting whatsapp',
            ]);

            if (loadingVisible && !chatWorkspaceVisible) {
                return {
                    status: STATES.CONNECTING,
                    reason: 'WhatsApp Web is currently loading or connecting.',
                };
            }

            // 4. Confirm Authenticated Active Workspace
            if (chatWorkspaceVisible) {
                wasEverActive = true;
                return {
                    status: STATES.ACTIVE,
                    reason: 'Authenticated WhatsApp Web chat workspace is active.',
                };
            }

            if (wasEverActive) {
                return {
                    status: STATES.DISCONNECTED,
                    reason: 'Previously active WhatsApp Web workspace is no longer visible.',
                };
            }

            return {
                status: STATES.UNKNOWN,
                reason: 'WhatsApp Web DOM state could not be verified.',
            };
        } catch (err) {
            return {
                status: STATES.UNKNOWN,
                reason: 'Error inspecting WhatsApp Web DOM: ' + (err?.message || 'unknown'),
            };
        }
    }

    let lastBroadcastStatus = null;
    let debounceTimer = null;

    function broadcastIfChanged(force = false) {
        const current = detectWhatsAppWebState();
        if (force || current.status !== lastBroadcastStatus) {
            lastBroadcastStatus = current.status;
            try {
                chrome.runtime.sendMessage({
                    type: 'WHATSAPP_WEB_STATE_CHANGED',
                    status: current.status,
                    reason: current.reason,
                    observedAt: Date.now(),
                });
            } catch (_) {
                // Service worker may be waking up
            }
        }
    }

    chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
        if (message && message.type === 'CHECK_WHATSAPP_WEB_SESSION') {
            const current = detectWhatsAppWebState();
            lastBroadcastStatus = current.status;
            sendResponse({
                status: current.status,
                reason: current.reason,
                observedAt: Date.now(),
            });
            return true;
        }
        return false;
    });

    const observer = new MutationObserver(() => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => broadcastIfChanged(false), 450);
    });

    if (document.body) {
        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
        });
    }

    window.addEventListener('online', () => broadcastIfChanged(true));
    window.addEventListener('offline', () => broadcastIfChanged(true));

    // Initial check after load
    setTimeout(() => broadcastIfChanged(true), 800);
})();
