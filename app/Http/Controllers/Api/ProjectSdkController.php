<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\WhatsAppLog;
use App\Models\WhatsAppProject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Whatsapp\WhatsappSdk\Exceptions\WhatsAppException;
use Whatsapp\WhatsappSdk\WhatsAppClient;

class ProjectSdkController extends Controller
{
    /**
     * Serve a clean, domain-locked WhatsApp widget & SDK script.
     * - Circular WhatsApp icon + Project Name badge.
     * - Simple message box (no Name/Number fields) that sends directly via WhatsApp.
     * - Keeps current-week sent messages in localStorage (auto-clears after 7 days).
     */
    public function widgetScript(Request $request, WhatsAppClient $client): Response
    {
        $projectKey = (string) $request->query('key', '');
        $project = WhatsAppProject::where('project_key', $projectKey)->first();

        if (!$project || !$project->is_active) {
            return $this->jsResponse('console.warn("WhatsApp SDK: Invalid or inactive project.");', 403);
        }

        $originOrReferer = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        if ($originOrReferer && !$project->isDomainAllowed($originOrReferer)) {
            return $this->jsResponse(
                'console.warn("WhatsApp SDK blocked: allowed only on ' . addslashes($project->allowed_domain) . '");',
                403
            );
        }

        // Click-to-Chat widget must work independently of Meta Graph API send connectivity.
        $businessNumber = '';
        $phoneError = '';
        $messagesService = $client->messages();

        if (!empty($project->whatsapp_number)) {
            if ($messagesService->isValidWhatsAppPhone((string) $project->whatsapp_number)) {
                $businessNumber = $messagesService->normalizePhoneNumber((string) $project->whatsapp_number);
            } else {
                $phoneError = 'Configured project WhatsApp phone number is invalid.';
            }
        }

        if ($businessNumber === '' && $phoneError === '') {
            try {
                $fallbackNumber = $messagesService->getBusinessPhoneNumber();
                if ($messagesService->isValidWhatsAppPhone($fallbackNumber)) {
                    $businessNumber = $messagesService->normalizePhoneNumber($fallbackNumber);
                }
            } catch (\Throwable $e) {
                $businessNumber = '';
            }
        }

        if ($businessNumber === '' && $phoneError === '') {
            $phoneError = 'WhatsApp business phone number is not configured.';
        }

        $welcomeMessage = trim((string) ($project->welcome_message ?: 'Hello! How can we help you today?'));
        $clickToChatUrl = '';
        if ($businessNumber !== '') {
            try {
                $clickToChatUrl = $client->clickToChatUrl($businessNumber, $welcomeMessage);
            } catch (\Throwable $e) {
                $businessNumber = '';
                $phoneError = 'WhatsApp business phone number is invalid.';
            }
        }

        $allowedTemplates = array_values($project->allowed_templates ?? []);
        try {
            $templateLanguages = $this->resolveTemplateLanguages($client, $allowedTemplates);
        } catch (\Throwable $e) {
            $templateLanguages = [];
        }

        $config = [
            'projectKey' => $project->project_key,
            'projectName' => $project->name,
            'allowedDomain' => $project->allowed_domain,
            'whatsappNumber' => $businessNumber,
            'phoneValid' => $businessNumber !== '',
            'phoneError' => $phoneError,
            'clickToChatUrl' => $clickToChatUrl,
            'iconColor' => $project->icon_color ?: '#25D366',
            'position' => $project->button_position === 'left' ? 'left' : 'right',
            'buttonText' => $project->button_text ?: 'Chat with us',
            'welcomeMessage' => $welcomeMessage,
            'allowedTemplates' => $allowedTemplates,
            'templateLanguages' => $templateLanguages,
            'sendEndpoint' => url('/api/sdk/send'),
            'otpSendEndpoint' => url('/api/sdk/otp/send'),
            'otpVerifyEndpoint' => url('/api/sdk/otp/verify'),
            'otpResendEndpoint' => url('/api/sdk/otp/resend'),
            'chatSendEndpoint' => url('/api/sdk/chat/send'),
            'chatMessagesEndpoint' => url('/api/sdk/chat/messages'),
            'otpTemplateConfigured' => trim((string) config('whatsapp.otp.template_name', '')) !== '',
        ];

        $configJson = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $js = <<<JS
(function () {
    if (window.__waSdkLoaded && window.__waSdkLoaded['{$project->project_key}']) return;
    window.__waSdkLoaded = window.__waSdkLoaded || {};
    window.__waSdkLoaded['{$project->project_key}'] = true;

    var cfg = {$configJson};

    function cleanHost(host) {
        return String(host || '').toLowerCase().replace(/^www\./, '').trim();
    }

    function isDomainAllowed(host, allowed) {
        var h = cleanHost(host);
        var a = cleanHost(allowed);
        return h !== '' && a !== '' && (h === a || h.endsWith('.' + a));
    }

    if (!isDomainAllowed(window.location.hostname, cfg.allowedDomain)) {
        console.warn('WhatsApp SDK blocked on ' + window.location.hostname + '. Allowed: ' + cfg.allowedDomain);
        return;
    }

    function normalizePhoneDigits(phone) {
        return String(phone || '').replace(/[^0-9]/g, '');
    }

    function isValidPhoneDigits(digits) {
        return /^[1-9]\d{6,14}$/.test(digits);
    }

    function buildClickToChatUrl(phone, message) {
        var digits = normalizePhoneDigits(phone);
        if (!isValidPhoneDigits(digits)) {
            return '';
        }
        var url = 'https://wa.me/' + digits;
        var text = String(message || '').trim();
        if (text !== '') {
            url += '?text=' + encodeURIComponent(text);
        }
        return url;
    }

    function buildWebFallbackUrl(phone, message) {
        var digits = normalizePhoneDigits(phone);
        if (!isValidPhoneDigits(digits)) {
            return '';
        }
        var url = 'https://web.whatsapp.com/send?phone=' + digits;
        var text = String(message || '').trim();
        if (text !== '') {
            url += '&text=' + encodeURIComponent(text);
        }
        return url;
    }

    window.WhatsAppProjectSDK = {
        allowedDomain: cfg.allowedDomain,
        allowedTemplates: cfg.allowedTemplates,
        buildClickToChatUrl: function (phone, message) {
            return buildClickToChatUrl(phone || cfg.whatsappNumber, message !== undefined ? message : cfg.welcomeMessage);
        },
        openChat: function (message) {
            var url = buildClickToChatUrl(cfg.whatsappNumber, message !== undefined ? message : cfg.welcomeMessage);
            if (!url) {
                return { success: false, message: cfg.phoneError || 'Invalid WhatsApp phone number.' };
            }
            var win = window.open(url, '_blank', 'noopener,noreferrer');
            if (!win && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
                window.location.href = url;
            }
            return { success: true, url: url };
        },
        sendTemplate: function (to, templateName, language, variables) {
            return fetch(cfg.sendEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    project_key: cfg.projectKey,
                    to: to,
                    type: 'template',
                    template_name: templateName,
                    language: language || (cfg.templateLanguages && cfg.templateLanguages[templateName]) || 'en_US',
                    variables: Array.isArray(variables) ? variables : []
                })
            }).then(function (r) { return r.json(); });
        },
        sendText: function (to, message) {
            return fetch(cfg.sendEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    project_key: cfg.projectKey,
                    to: to,
                    type: 'text',
                    message: message
                })
            }).then(function (r) { return r.json(); });
        },
        sendOtp: function (phone, templateName, language) {
            return fetch(cfg.otpSendEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    project_key: cfg.projectKey,
                    phone: phone,
                    template_name: templateName || undefined,
                    language: language || undefined
                })
            }).then(function (r) { return r.json(); });
        },
        verifyOtp: function (phone, otp) {
            return fetch(cfg.otpVerifyEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    project_key: cfg.projectKey,
                    phone: phone,
                    otp: otp
                })
            }).then(function (r) { return r.json(); });
        },
        resendOtp: function (phone, templateName, language) {
            return fetch(cfg.otpResendEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    project_key: cfg.projectKey,
                    phone: phone,
                    template_name: templateName || undefined,
                    language: language || undefined
                })
            }).then(function (r) { return r.json(); });
        }
    };

    function createWidget() {
        if (document.getElementById('wa-sdk-widget-root')) return;

        var ONE_WEEK_MS = 7 * 24 * 60 * 60 * 1000;
        var keyHistory = 'wa_sdk_msgs_' + cfg.projectKey;
        var keyExpires = 'wa_sdk_expires_' + cfg.projectKey;

        // Clean up any old identity keys
        localStorage.removeItem('wa_sdk_logged_in_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_phone_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_name_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_session_start_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_session_phone_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_session_name_' + cfg.projectKey);
        localStorage.removeItem('wa_sdk_session_since_' + cfg.projectKey);

        var expiresAt = Number(localStorage.getItem(keyExpires) || 0);
        if (expiresAt && Date.now() > expiresAt) {
            localStorage.removeItem(keyHistory);
            localStorage.removeItem(keyExpires);
        }

        function getSavedMessages() {
            try {
                var exp = Number(localStorage.getItem(keyExpires) || 0);
                if (exp && Date.now() > exp) {
                    localStorage.removeItem(keyHistory);
                    localStorage.removeItem(keyExpires);
                    return [];
                }
                var parsed = JSON.parse(localStorage.getItem(keyHistory) || '[]');
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                return [];
            }
        }

        function saveMessage(text) {
            var list = getSavedMessages();
            var now = new Date();
            var timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            list.push({ text: text, time: timeStr });
            localStorage.setItem(keyHistory, JSON.stringify(list.slice(-30)));
            localStorage.setItem(keyExpires, String(Date.now() + ONE_WEEK_MS));
            return list;
        }

        var root = document.createElement('div');
        root.id = 'wa-sdk-widget-root';
        var side = cfg.position === 'left' ? 'left:22px;' : 'right:22px;';
        var boxSide = cfg.position === 'left' ? 'left:0;' : 'right:0;';
        root.setAttribute('style', 'position:fixed;bottom:22px;' + side + 'z-index:999999;font-family:Arial,sans-serif;');

        var box = document.createElement('div');
        box.setAttribute('style', 'display:none;position:absolute;bottom:92px;' + boxSide + 'width:320px;max-width:calc(100vw - 36px);background:#fff;border-radius:14px;box-shadow:0 12px 32px rgba(0,0,0,0.22);overflow:hidden;border:1px solid #e5e7eb;');

        var header = document.createElement('div');
        header.setAttribute('style', 'background:' + cfg.iconColor + ';color:#fff;padding:12px 14px;font-weight:700;font-size:14px;display:flex;justify-content:space-between;align-items:center;gap:8px;');
        header.innerHTML = '<span class="wa-title" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1;"></span><button type="button" class="wa-otp-toggle" style="background:rgba(255,255,255,0.2);border:1px solid rgba(255,255,255,0.35);color:#fff;font-size:11px;font-weight:700;padding:4px 8px;border-radius:12px;cursor:pointer;white-space:nowrap;">OTP Verify</button><button type="button" class="wa-hdr-close" aria-label="Close" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;line-height:1;padding:0;">&times;</button>';
        header.querySelector('.wa-title').textContent = cfg.projectName ? (cfg.projectName + ' - ' + cfg.buttonText) : cfg.buttonText;

        var chatFeed = document.createElement('div');
        chatFeed.setAttribute('style', 'height:210px;overflow-y:auto;padding:12px;background:#efeae2;display:flex;flex-direction:column;gap:8px;font-size:13px;color:#111827;');

        var otpPanel = document.createElement('div');
        otpPanel.setAttribute('style', 'display:none;padding:14px;background:#f8fafc;color:#111827;font-size:12.5px;');
        otpPanel.innerHTML =
            '<div style="font-weight:700;margin-bottom:6px;color:#0f172a;">Verify WhatsApp to Start Chat</div>' +
            '<div style="font-size:11.5px;color:#475569;margin-bottom:10px;">Enter your mobile number to receive a 6-digit OTP on WhatsApp before chatting with Admin.</div>' +
            '<input type="text" class="wa-otp-name" placeholder="Your Name (optional)" maxlength="80" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;margin-bottom:7px;background:#fff;">' +
            '<input type="tel" class="wa-otp-phone" placeholder="10-digit mobile (e.g. 9876543210)" maxlength="16" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;margin-bottom:8px;background:#fff;">' +
            '<div style="display:flex;gap:6px;margin-bottom:8px;">' +
            '  <button type="button" class="wa-otp-send" style="flex:1;background:' + cfg.iconColor + ';color:#fff;border:none;border-radius:8px;padding:8px;font-size:12px;font-weight:700;cursor:pointer;">Send OTP</button>' +
            '  <button type="button" class="wa-otp-resend" style="background:#e2e8f0;color:#334155;border:none;border-radius:8px;padding:8px 10px;font-size:12px;font-weight:600;cursor:pointer;">Resend</button>' +
            '</div>' +
            '<div class="wa-otp-code-row" style="display:none;gap:6px;margin-bottom:8px;">' +
            '  <input type="text" class="wa-otp-code" inputmode="numeric" maxlength="6" placeholder="6-digit OTP" style="flex:1;min-width:0;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;letter-spacing:2px;text-align:center;background:#fff;">' +
            '  <button type="button" class="wa-otp-verify" style="background:#0f172a;color:#fff;border:none;border-radius:8px;padding:8px 12px;font-size:12px;font-weight:700;cursor:pointer;">Verify</button>' +
            '</div>' +
            '<div class="wa-otp-msg" style="display:none;padding:7px 9px;border-radius:6px;font-size:11.5px;line-height:1.4;margin-bottom:8px;"></div>' +
            (cfg.clickToChatUrl ? '<div style="text-align:center;font-size:11px;color:#64748b;">Or <a href="' + cfg.clickToChatUrl + '" target="_blank" rel="noopener noreferrer" style="color:#047857;font-weight:700;text-decoration:underline;">open WhatsApp directly</a></div>' : '');

        var keyVToken = 'wa_sdk_vtoken_' + cfg.projectKey;
        var keyVPhone = 'wa_sdk_vphone_' + cfg.projectKey;
        var keyVName = 'wa_sdk_vname_' + cfg.projectKey;
        var verifiedToken = localStorage.getItem(keyVToken) || '';
        var verifiedPhone = localStorage.getItem(keyVPhone) || '';
        var verifiedName = localStorage.getItem(keyVName) || '';
        var livePollTimer = null;
        var serverMessages = [];

        var otpMode = !verifiedToken;
        var otpToggleBtn = header.querySelector('.wa-otp-toggle');
        var otpNameInput = otpPanel.querySelector('.wa-otp-name');
        var otpPhoneInput = otpPanel.querySelector('.wa-otp-phone');
        var otpCodeRow = otpPanel.querySelector('.wa-otp-code-row');
        var otpCodeInput = otpPanel.querySelector('.wa-otp-code');
        var otpMsgBox = otpPanel.querySelector('.wa-otp-msg');

        function setOtpMsg(text, isError) {
            otpMsgBox.textContent = text;
            otpMsgBox.style.display = 'block';
            otpMsgBox.style.background = isError ? '#fef2f2' : '#ecfdf5';
            otpMsgBox.style.color = isError ? '#991b1b' : '#065f46';
        }

        function syncPanelVisibility() {
            var isVerified = !!verifiedToken;
            otpToggleBtn.textContent = otpMode ? (isVerified ? 'Back to Chat' : 'Direct WA') : (isVerified ? ('+' + verifiedPhone) : 'OTP Verify');
            chatFeed.style.display = otpMode ? 'none' : 'flex';
            footer.style.display = otpMode ? 'none' : 'flex';
            otpPanel.style.display = otpMode ? 'block' : 'none';
            if (!otpMode && isVerified) {
                sendBtn.textContent = 'Send';
                sendBtn.removeAttribute('href');
                sendBtn.removeAttribute('target');
                fetchLiveMessages();
                if (!livePollTimer) {
                    livePollTimer = setInterval(function () {
                        if (box.style.display !== 'none' && !otpMode && verifiedToken) {
                            fetchLiveMessages();
                        }
                    }, 3500);
                }
            } else {
                sendBtn.textContent = 'Start Chat';
                updateDirectLinkHref();
            }
        }

        function fetchLiveMessages() {
            if (!verifiedToken) return;
            var url = cfg.chatMessagesEndpoint + '?project_key=' + encodeURIComponent(cfg.projectKey) + '&verification_token=' + encodeURIComponent(verifiedToken);
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
                .then(function (res) {
                    if (res.status === 401) {
                        localStorage.removeItem(keyVToken);
                        localStorage.removeItem(keyVPhone);
                        verifiedToken = '';
                        verifiedPhone = '';
                        otpMode = true;
                        syncPanelVisibility();
                        setOtpMsg('Session expired. Please verify OTP again.', true);
                        return;
                    }
                    if (res.data && res.data.success && Array.isArray(res.data.messages)) {
                        serverMessages = res.data.messages;
                        renderFeed();
                    }
                })
                .catch(function () {});
        }

        otpToggleBtn.onclick = function () {
            otpMode = !otpMode;
            statusBanner.style.display = 'none';
            syncPanelVisibility();
        };

        otpPanel.querySelector('.wa-otp-send').onclick = function () {
            var phone = (otpPhoneInput.value || '').trim();
            if (!phone) { setOtpMsg('Please enter a valid mobile number.', true); return; }
            setOtpMsg('Sending WhatsApp OTP...', false);
            window.WhatsAppProjectSDK.sendOtp(phone).then(function (res) {
                if (res && res.success) {
                    otpCodeRow.style.display = 'flex';
                    if (res.local_test_otp) {
                        otpCodeInput.value = res.local_test_otp;
                    }
                    setOtpMsg(res.message || 'OTP sent to WhatsApp!', false);
                } else {
                    setOtpMsg((res && res.message) || 'Failed to send OTP.', true);
                }
            }).catch(function () { setOtpMsg('Network error sending OTP.', true); });
        };

        otpPanel.querySelector('.wa-otp-resend').onclick = function () {
            var phone = (otpPhoneInput.value || '').trim();
            if (!phone) { setOtpMsg('Please enter a valid mobile number.', true); return; }
            window.WhatsAppProjectSDK.resendOtp(phone).then(function (res) {
                if (res && res.success) {
                    otpCodeRow.style.display = 'flex';
                    if (res.local_test_otp) {
                        otpCodeInput.value = res.local_test_otp;
                    }
                    setOtpMsg(res.message || 'New OTP sent to WhatsApp!', false);
                } else {
                    setOtpMsg((res && res.message) || 'Unable to resend OTP.', true);
                }
            }).catch(function () { setOtpMsg('Network error resending OTP.', true); });
        };

        otpPanel.querySelector('.wa-otp-verify').onclick = function () {
            var phone = (otpPhoneInput.value || '').trim();
            var code = (otpCodeInput.value || '').trim();
            var cname = (otpNameInput.value || '').trim();
            if (!phone || !code) { setOtpMsg('Enter both phone number and 6-digit OTP.', true); return; }
            window.WhatsAppProjectSDK.verifyOtp(phone, code).then(function (res) {
                if (res && res.verified && res.verification_token) {
                    verifiedToken = res.verification_token;
                    verifiedPhone = res.phone || phone;
                    verifiedName = cname;
                    localStorage.setItem(keyVToken, verifiedToken);
                    localStorage.setItem(keyVPhone, verifiedPhone);
                    if (cname) localStorage.setItem(keyVName, cname);
                    setOtpMsg('Verified! Opening live chat...', false);
                    otpMode = false;
                    msgInput.value = '';
                    syncPanelVisibility();
                    showStatusBanner('Verified +' + verifiedPhone + '. Your messages go directly to Admin Live Chat.', false);
                } else {
                    setOtpMsg((res && res.message) || 'Invalid OTP.', true);
                }
            }).catch(function () { setOtpMsg('Network error verifying OTP.', true); });
        };

        var statusBanner = document.createElement('div');
        statusBanner.setAttribute('style', 'display:none;padding:8px 12px;font-size:12px;line-height:1.4;border-top:1px solid #e5e7eb;background:#f8fafc;color:#334155;');

        var footer = document.createElement('div');
        footer.setAttribute('style', 'padding:10px 12px;background:#fff;border-top:1px solid #e5e7eb;display:flex;gap:6px;align-items:center;');

        var msgInput = document.createElement('input');
        msgInput.type = 'text';
        msgInput.placeholder = 'Type your message...';
        msgInput.value = cfg.welcomeMessage || '';
        msgInput.setAttribute('style', 'flex:1;min-width:0;padding:9px 12px;border:1px solid #d1d5db;border-radius:20px;font-size:13px;outline:none;background:#fff;color:#111827;');

        var sendBtn = document.createElement('a');
        sendBtn.href = cfg.clickToChatUrl || '#';
        sendBtn.target = '_blank';
        sendBtn.rel = 'noopener noreferrer';
        sendBtn.textContent = 'Start Chat';
        sendBtn.setAttribute('style', 'background:' + cfg.iconColor + ';color:#fff;border:none;padding:9px 14px;border-radius:20px;font-weight:700;font-size:12.5px;cursor:pointer;flex-shrink:0;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;');

        footer.appendChild(msgInput);
        footer.appendChild(sendBtn);

        function showStatusBanner(htmlContent, isError) {
            statusBanner.innerHTML = htmlContent;
            statusBanner.style.background = isError ? '#fef2f2' : '#f0fdf4';
            statusBanner.style.color = isError ? '#991b1b' : '#166534';
            statusBanner.style.display = 'block';
        }

        function updateDirectLinkHref() {
            var currentText = (msgInput.value || '').trim() || cfg.welcomeMessage || '';
            var url = buildClickToChatUrl(cfg.whatsappNumber, currentText);
            sendBtn.href = url || '#';
            return { url: url, text: currentText };
        }

        function renderFeed() {
            chatFeed.innerHTML = '';

            var welcome = document.createElement('div');
            welcome.setAttribute('style', 'align-self:flex-start;max-width:85%;background:#fff;color:#111827;padding:8px 11px;border-radius:10px 10px 10px 2px;box-shadow:0 1px 2px rgba(0,0,0,0.08);line-height:1.4;');
            welcome.textContent = cfg.welcomeMessage;
            chatFeed.appendChild(welcome);

            var list = verifiedToken ? serverMessages : getSavedMessages();
            list.forEach(function (m) {
                var isAdminMsg = m.sender === 'outgoing';
                var bubble = document.createElement('div');
                bubble.setAttribute('style', isAdminMsg
                    ? 'align-self:flex-start;max-width:85%;padding:7px 10px;font-size:12.5px;line-height:1.35;color:#111827;background:#ffffff;border-radius:10px 10px 10px 2px;box-shadow:0 1px 2px rgba(0,0,0,0.08);word-wrap:break-word;'
                    : 'align-self:flex-end;max-width:85%;padding:7px 10px;font-size:12.5px;line-height:1.35;color:#111827;background:#d9fdd3;border-radius:10px 10px 2px 10px;box-shadow:0 1px 2px rgba(0,0,0,0.08);word-wrap:break-word;');
                var txt = document.createElement('div');
                txt.textContent = m.text || '';
                var tm = document.createElement('div');
                tm.setAttribute('style', 'font-size:10px;color:#64748b;text-align:right;margin-top:2px;');
                tm.textContent = (isAdminMsg ? 'Admin · ' : '') + (m.time || '');
                bubble.appendChild(txt);
                bubble.appendChild(tm);
                chatFeed.appendChild(bubble);
            });

            chatFeed.scrollTop = chatFeed.scrollHeight;
        }

        function openWhatsAppConversation(e) {
            // Verified OTP Live Chat mode -> send to both user's widget chat & Admin Live Chat
            if (verifiedToken) {
                if (e) e.preventDefault();
                var chatText = (msgInput.value || '').trim();
                if (!chatText) {
                    msgInput.focus();
                    return false;
                }
                msgInput.value = '';
                serverMessages.push({
                    sender: 'incoming',
                    text: chatText,
                    time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
                });
                renderFeed();

                fetch(cfg.chatSendEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        project_key: cfg.projectKey,
                        verification_token: verifiedToken,
                        sender_name: verifiedName || ('+' + verifiedPhone),
                        message: chatText
                    })
                })
                .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
                .then(function (res) {
                    if (res.status === 401) {
                        localStorage.removeItem(keyVToken);
                        verifiedToken = '';
                        otpMode = true;
                        syncPanelVisibility();
                        setOtpMsg('Session expired. Please verify OTP again.', true);
                        return;
                    }
                    fetchLiveMessages();
                })
                .catch(function () {});
                return false;
            }

            var resolved = updateDirectLinkHref();
            var text = resolved.text;
            var waUrl = resolved.url;
            var webUrl = buildWebFallbackUrl(cfg.whatsappNumber, text);

            if (!cfg.phoneValid || !waUrl) {
                if (e) e.preventDefault();
                showStatusBanner(
                    '<strong>Unable to open WhatsApp:</strong> ' + (cfg.phoneError || 'Configured business phone number is missing or invalid.'),
                    true
                );
                return false;
            }

            saveMessage(text);
            renderFeed();

            var isMobile = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
            var fallbackHtml = 'Opening WhatsApp... If it did not launch automatically: ' +
                '<a href="' + waUrl + '" target="_blank" rel="noopener noreferrer" style="color:#047857;font-weight:700;text-decoration:underline;">Open WhatsApp App</a>';

            if (!isMobile && webUrl) {
                fallbackHtml += ' &middot; <a href="' + webUrl + '" target="_blank" rel="noopener noreferrer" style="color:#0369a1;font-weight:700;text-decoration:underline;">Use WhatsApp Web</a>';
            }

            showStatusBanner(fallbackHtml, false);

            // If triggered programmatically (e.g. Enter key) or not via native <a> click, handle window.open + mobile fallback
            if (!e || e.currentTarget !== sendBtn) {
                if (e) e.preventDefault();
                var win = window.open(waUrl, '_blank', 'noopener,noreferrer');
                if (!win) {
                    if (isMobile) {
                        window.location.href = waUrl;
                    } else {
                        showStatusBanner(
                            '<strong>Popup blocked by browser.</strong> Click to continue: ' +
                            '<a href="' + waUrl + '" target="_blank" rel="noopener noreferrer" style="color:#047857;font-weight:700;text-decoration:underline;">Open WhatsApp</a>' +
                            (webUrl ? ' &middot; <a href="' + webUrl + '" target="_blank" rel="noopener noreferrer" style="color:#0369a1;font-weight:700;text-decoration:underline;">Open WhatsApp Web</a>' : ''),
                            true
                        );
                    }
                }
            }

            return true;
        }

        msgInput.addEventListener('input', updateDirectLinkHref);
        sendBtn.addEventListener('click', openWhatsAppConversation);
        msgInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                openWhatsAppConversation(e);
            }
        });

        box.appendChild(header);
        box.appendChild(chatFeed);
        box.appendChild(otpPanel);
        box.appendChild(statusBanner);
        box.appendChild(footer);

        var fabWrap = document.createElement('div');
        fabWrap.setAttribute('style', 'display:flex;flex-direction:column;align-items:' + (cfg.position === 'left' ? 'flex-start' : 'flex-end') + ';gap:6px;');

        if (cfg.projectName) {
            var fabLabel = document.createElement('div');
            fabLabel.className = 'wa-fab-name';
            fabLabel.textContent = cfg.projectName;
            fabLabel.setAttribute('style', 'background:#fff;color:#0f172a;font-size:11.5px;font-weight:700;padding:3px 10px;border-radius:999px;box-shadow:0 2px 8px rgba(0,0,0,0.16);border:1px solid #e2e8f0;white-space:nowrap;');
            fabWrap.appendChild(fabLabel);
        }

        var fab = document.createElement('button');
        fab.type = 'button';
        fab.setAttribute('aria-label', cfg.projectName || cfg.buttonText);
        fab.setAttribute('title', cfg.projectName || cfg.buttonText);
        fab.setAttribute('style', 'width:58px;height:58px;padding:0;border-radius:50%;border:none;background:' + cfg.iconColor + ';color:#fff;box-shadow:0 8px 22px rgba(0,0,0,0.22);cursor:pointer;display:flex;align-items:center;justify-content:center;');
        fab.innerHTML = '<svg width="30" height="30" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2zm5.77 14.11c-.24.68-1.41 1.3-1.95 1.38-.5.08-1.13.11-1.82-.11-.42-.13-.96-.31-1.65-.61-2.9-1.25-4.79-4.18-4.94-4.38-.14-.2-1.18-1.57-1.18-3s.75-2.13 1.01-2.42c.26-.29.58-.36.77-.36h.56c.18 0 .42-.07.66.5.24.58.82 2 .89 2.14.07.14.12.31.02.5-.1.2-.14.31-.29.48-.14.17-.31.38-.44.51-.14.14-.3.3-.13.59.17.29.76 1.25 1.63 2.02 1.12 1 2.06 1.31 2.35 1.45.29.14.46.12.63-.07.17-.2.73-.85.92-1.14.2-.29.39-.24.66-.14.27.1 1.71.81 2 .95.29.15.48.22.55.34.08.13.08.73-.16 1.41z"/></svg>';
        fabWrap.appendChild(fab);

        fab.onclick = function () {
            if (box.style.display === 'none') {
                box.style.display = 'block';
                if (!verifiedToken && !msgInput.value.trim() && cfg.welcomeMessage) {
                    msgInput.value = cfg.welcomeMessage;
                }
                syncPanelVisibility();
                if (!otpMode && !cfg.phoneValid && !verifiedToken) {
                    showStatusBanner(
                        '<strong>Unable to open WhatsApp:</strong> ' + (cfg.phoneError || 'Configured business phone number is missing or invalid.'),
                        true
                    );
                } else {
                    statusBanner.style.display = 'none';
                }
                renderFeed();
            } else {
                box.style.display = 'none';
            }
        };
        header.querySelector('.wa-hdr-close').onclick = function () {
            box.style.display = 'none';
        };

        root.appendChild(box);
        root.appendChild(fabWrap);
        document.body.appendChild(root);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', createWidget);
    } else {
        createWidget();
    }
})();
JS;

        return $this->jsResponse($js, 200);
    }

    /**
     * Handle CORS preflight requests for /api/sdk/send.
     */
    public function preflight(Request $request): Response
    {
        $origin = $request->headers->get('Origin', '');
        $headers = [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Accept, X-Project-Key, X-Project-Secret, X-Project-Domain, X-Verification-Token',
        ];

        if ($origin !== '') {
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Vary'] = 'Origin';
        }

        return response('', 204, $headers);
    }

    /**
     * Send a WhatsApp message via SDK with domain lock, system check, and template permissions.
     */
    public function send(Request $request, WhatsAppClient $client): JsonResponse
    {
        $projectKey = (string) ($request->input('project_key') ?: $request->header('X-Project-Key', ''));
        $project = WhatsAppProject::where('project_key', $projectKey)->first();

        if (!$project) {
            return response()->json(['success' => false, 'message' => 'Invalid project key.'], 404);
        }

        $origin = $request->headers->get('Origin');
        $referer = $request->headers->get('Referer');
        $secretHeader = (string) $request->header('X-Project-Secret', '');
        $explicitDomain = (string) ($request->header('X-Project-Domain') ?: $request->input('domain', ''));

        $requestDomain = $origin ?: $referer;
        if (!$requestDomain && $secretHeader !== '' && hash_equals($project->api_secret, $secretHeader)) {
            $requestDomain = $explicitDomain !== '' ? $explicitDomain : $project->allowed_domain;
        }

        if (!$client->messages()->isSystemConnected()) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => 'System WhatsApp is disconnected. Please connect WhatsApp first.',
            ], 403);
        }

        $to = (string) $request->input('to', '');
        $type = (string) $request->input('type', 'template');

        if ($to === '') {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => 'Recipient phone number (to) is required.',
            ], 422);
        }

        $payload = $request->all();
        if ($type === 'template' && empty($payload['language']) && !empty($payload['template_name'])) {
            $langs = $this->resolveTemplateLanguages($client, [(string) $payload['template_name']]);
            $payload['language'] = $langs[$payload['template_name']] ?? 'en_US';
        }

        $projectData = $project->toArray();
        if (
            $type === 'template'
            && $secretHeader !== ''
            && hash_equals($project->api_secret, $secretHeader)
            && !empty($payload['template_name'])
        ) {
            $configuredSystemTemplates = array_filter([
                (string) config('whatsapp.inquiry_confirm_template', ''),
                (string) config('whatsapp.admin_alert_template', ''),
            ]);
            if (in_array((string) $payload['template_name'], $configuredSystemTemplates, true)) {
                $projectData['allowed_templates'] = array_values(array_unique(array_merge(
                    $projectData['allowed_templates'] ?? [],
                    [$payload['template_name']]
                )));
            }
        }

        try {
            $result = $client->projects()->sendForProject(
                $projectData,
                $to,
                $type,
                $payload,
                $requestDomain
            );

            $normalizedPhone = $client->messages()->normalizePhoneNumber($to);
            $apiResponse = $result['data'] ?? $result['error'] ?? [];
            if (!is_array($apiResponse)) {
                $apiResponse = ['raw' => $apiResponse];
            }
            $apiResponse['source_domain'] = $project->allowed_domain;
            $apiResponse['project_name'] = $project->name;
            $apiResponse['sent_text'] = $type === 'template'
                ? ('Template: ' . (string) $request->input('template_name'))
                : (string) $request->input('message', '');

            WhatsAppLog::create([
                'user_id' => $project->user_id,
                'project_id' => $project->id,
                'source_domain' => $project->allowed_domain,
                'phone_number' => $normalizedPhone,
                'template_name' => $type === 'template'
                    ? (string) $request->input('template_name')
                    : ('project:' . $project->name),
                'message_type' => $type,
                'status' => !empty($result['success']) ? 'success' : 'failed',
                'api_response' => $apiResponse,
            ]);

            return $this->corsJson($origin, $project, $result, (int) ($result['status'] ?? 200));
        } catch (WhatsAppException $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode() ?: 403);
        } catch (\Throwable $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send a 6-digit WhatsApp OTP via an approved Meta Authentication Template for a registered project.
     */
    public function sendOtp(Request $request, WhatsAppClient $client): JsonResponse
    {
        return $this->handleProjectOtpAction($request, $client, 'send');
    }

    /**
     * Resend a 6-digit WhatsApp OTP (enforces 60s cooldown and invalidates prior OTP).
     */
    public function resendOtp(Request $request, WhatsAppClient $client): JsonResponse
    {
        return $this->handleProjectOtpAction($request, $client, 'resend');
    }

    /**
     * Verify a 6-digit WhatsApp OTP for a registered project.
     */
    public function verifyOtp(Request $request, WhatsAppClient $client): JsonResponse
    {
        $auth = $this->authorizeServerProjectRequest($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $project = $auth;
        $origin = $request->headers->get('Origin');

        $phone = (string) $request->input('phone', $request->input('to', ''));
        $otp = (string) $request->input('otp', '');
        $scope = 'project:' . $project->id;

        try {
            $result = $client->verifyOtp($phone, $otp, $scope);
            return $this->corsJson($origin, $project, $result, (int) ($result['status'] ?? 200));
        } catch (\InvalidArgumentException $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'verified' => false,
                'error_code' => 'INVALID_PHONE_NUMBER',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'verified' => false,
                'error_code' => 'OTP_VERIFICATION_ERROR',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    protected function handleProjectOtpAction(Request $request, WhatsAppClient $client, string $action): JsonResponse
    {
        $auth = $this->authorizeServerProjectRequest($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $project = $auth;
        $origin = $request->headers->get('Origin');

        $phone = (string) $request->input('phone', $request->input('to', ''));
        $template = $request->input('template_name') ? (string) $request->input('template_name') : null;
        $language = $request->input('language') ? (string) $request->input('language') : null;
        $scope = 'project:' . $project->id;

        try {
            $result = $action === 'resend'
                ? $client->resendOtp($phone, $template, $language, $scope)
                : $client->sendOtp($phone, $template, $language, $scope);

            // Audit internally via log file (never pollute Admin Live Chat with [REDACTED] OTP rows)
            Log::info('Project SDK OTP Action', [
                'project_id' => $project->id,
                'action' => $action,
                'success' => !empty($result['success']),
                'delivery_mode' => $result['delivery_mode'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ]);

            return $this->corsJson($origin, $project, $result, (int) ($result['status'] ?? 200));
        } catch (\InvalidArgumentException $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'error_code' => 'INVALID_PHONE_NUMBER',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'error_code' => 'OTP_DISPATCH_ERROR',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save a verified customer chat message so it appears in both widget chat and Admin Live Chat.
     */
    public function chatSend(Request $request, WhatsAppClient $client): JsonResponse
    {
        $auth = $this->authorizeServerProjectRequest($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $project = $auth;
        $origin = $request->headers->get('Origin');

        $token = (string) ($request->header('X-Verification-Token') ?: $request->input('verification_token', ''));
        $session = $client->otp()->resolveVerifiedSession($token, 'project:' . $project->id);

        if (!$session) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => 'OTP verification is required before sending chat messages.',
            ], 401);
        }

        $text = trim((string) $request->input('message', ''));
        if ($text === '') {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => 'Message text is required.',
            ], 422);
        }

        $verifiedPhone = $session['phone'];
        $senderName = trim((string) $request->input('sender_name', '')) ?: ('+' . $verifiedPhone);

        $log = WhatsAppLog::create([
            'user_id' => $project->user_id,
            'project_id' => $project->id,
            'source_domain' => $project->allowed_domain,
            'phone_number' => $verifiedPhone,
            'template_name' => 'customer_incoming',
            'message_type' => 'text',
            'status' => 'received',
            'api_response' => [
                'text' => $text,
                'sender' => 'incoming',
                'sender_name' => $senderName,
                'customer_phone' => $verifiedPhone,
                'source_domain' => $project->allowed_domain,
                'project_name' => $project->name,
                'verified' => true,
                'timestamp' => time(),
            ],
        ]);

        try {
            $contact = Contact::firstOrNew([
                'user_id' => $project->user_id,
                'phone' => $verifiedPhone,
            ]);
            if (!$contact->exists || !$contact->is_manually_saved) {
                $contact->name = $senderName;
                $contact->status = 'active';
                $contact->save();
            }
        } catch (\Throwable $e) {
            Log::warning('Widget chat contact sync skipped: ' . $e->getMessage());
        }

        return $this->corsJson($origin, $project, [
            'success' => true,
            'message' => [
                'id' => $log->id,
                'sender' => 'incoming',
                'text' => $text,
                'time' => $log->created_at ? $log->created_at->format('h:i A') : 'Just now',
            ],
        ], 201);
    }

    /**
     * Fetch live chat conversation messages (customer + Admin replies) for an OTP-verified session.
     */
    public function chatMessages(Request $request, WhatsAppClient $client): JsonResponse
    {
        $auth = $this->authorizeServerProjectRequest($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $project = $auth;
        $origin = $request->headers->get('Origin');

        $token = (string) ($request->header('X-Verification-Token') ?: $request->query('verification_token', ''));
        $session = $client->otp()->resolveVerifiedSession($token, 'project:' . $project->id);

        if (!$session) {
            return $this->corsJson($origin, $project, [
                'success' => false,
                'message' => 'OTP verification is required.',
            ], 401);
        }

        $verifiedPhone = $session['phone'];
        $logs = WhatsAppLog::where('phone_number', $verifiedPhone)
            ->where(function ($q) {
                $q->whereNull('message_type')
                  ->orWhere('message_type', '!=', 'authentication_otp');
            })
            ->orderBy('id', 'asc')
            ->limit(100)
            ->get();

        $messages = $logs->map(function (WhatsAppLog $log) {
            $api = is_array($log->api_response) ? $log->api_response : [];
            $apiSender = $api['sender'] ?? null;
            $isOutgoing = (
                $apiSender === 'outgoing'
                || $log->template_name === 'live_chat_reply'
                || $log->template_name === 'auto_reply'
                || $log->status === 'success'
            );

            $text = $api['sent_text'] ?? $api['text'] ?? ($log->template_name ?: 'Message');

            return [
                'id' => $log->id,
                'sender' => $isOutgoing ? 'outgoing' : 'incoming',
                'text' => $text,
                'status' => $log->status,
                'time' => $log->created_at ? $log->created_at->format('h:i A') : '',
            ];
        })->values();

        return $this->corsJson($origin, $project, [
            'success' => true,
            'phone' => $verifiedPhone,
            'messages' => $messages,
        ], 200);
    }

    protected function authorizeServerProjectRequest(Request $request): WhatsAppProject|JsonResponse
    {
        $projectKey = (string) ($request->header('X-Project-Key') ?: $request->input('project_key', ''));
        $secretHeader = (string) $request->header('X-Project-Secret', '');
        $originOrReferer = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        $explicitDomain = (string) ($request->header('X-Project-Domain') ?: $request->input('domain', ''));

        $project = WhatsAppProject::where('project_key', $projectKey)->first();
        if (!$project) {
            return response()->json(['success' => false, 'message' => 'Invalid project key.'], 404);
        }

        if (!$project->is_active) {
            return response()->json(['success' => false, 'message' => 'This WhatsApp project is inactive.'], 403);
        }

        $hasValidSecret = $secretHeader !== '' && hash_equals($project->api_secret, $secretHeader);
        $hasAllowedOrigin = $originOrReferer && $project->isDomainAllowed($originOrReferer);

        if (!$hasValidSecret && !$hasAllowedOrigin) {
            return response()->json(['success' => false, 'message' => 'Invalid project API secret or unauthorized origin.'], 401);
        }

        if ($explicitDomain !== '' && !$project->isDomainAllowed($explicitDomain)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized project domain.'], 403);
        }

        return $project;
    }

    /**
     * @param  array<int, string>  $templateNames
     * @return array<string, string>
     */
    protected function resolveTemplateLanguages(WhatsAppClient $client, array $templateNames): array
    {
        if (empty($templateNames)) {
            return [];
        }

        $allTemplates = Cache::remember('whatsapp_sdk_template_languages', 300, function () use ($client) {
            $map = [];
            foreach ($client->templates()->listTemplates() as $tpl) {
                if (!empty($tpl['name'])) {
                    $map[$tpl['name']] = $tpl['language'] ?? 'en_US';
                }
            }
            return $map;
        });

        $resolved = [];
        foreach ($templateNames as $name) {
            $resolved[$name] = $allTemplates[$name] ?? 'en_US';
        }
        return $resolved;
    }

    protected function jsResponse(string $content, int $status = 200): Response
    {
        return response($content, $status, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'private, max-age=60',
            'Vary' => 'Origin, Referer',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function corsJson(?string $origin, WhatsAppProject $project, array $data, int $status): JsonResponse
    {
        $response = response()->json($data, $status);

        if ($origin && $project->isDomainAllowed($origin)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin');
        }

        return $response;
    }
}
