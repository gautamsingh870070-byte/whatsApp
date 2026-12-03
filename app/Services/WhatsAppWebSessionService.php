<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsAppWebChallenge;
use App\Models\WhatsAppWebDevice;
use App\Models\WhatsAppWebSessionLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsAppWebSessionService
{
    public const HEARTBEAT_TTL_SECONDS = 25;
    public const CHALLENGE_TTL_SECONDS = 6;
    public const DEFAULT_CHALLENGE_WAIT_MS = 3500;
    public const DEFAULT_POLL_INTERVAL_MS = 150;

    /**
     * Register a new Chrome Extension device for an admin user and return the one-time plain token.
     *
     * @return array{device: WhatsAppWebDevice, plain_token: string}
     */
    public function registerDevice(
        User $user,
        string $deviceName,
        ?string $deviceUid = null,
        bool $isPrimary = false
    ): array {
        $plainToken = 'waext_' . bin2hex(random_bytes(24));
        $uid = $deviceUid ? Str::limit(trim($deviceUid), 64, '') : ('dev_' . Str::lower(Str::random(24)));

        if ($isPrimary) {
            WhatsAppWebDevice::where('user_id', $user->id)
                ->where('is_active', true)
                ->update(['is_primary' => false]);
        }

        $device = WhatsAppWebDevice::create([
            'user_id' => $user->id,
            'device_uid' => $uid,
            'device_name' => Str::limit(trim($deviceName) ?: 'Chrome Browser', 120, ''),
            'token_hash' => hash('sha256', $plainToken),
            'last_status' => WhatsAppWebDevice::STATUS_UNKNOWN,
            'is_primary' => $isPrimary,
            'is_active' => true,
        ]);

        $this->logEvent(
            eventType: 'device_paired',
            userId: $user->id,
            deviceId: $device->id,
            status: $device->last_status,
            allowed: false,
            reason: 'Chrome extension device registered.'
        );

        return [
            'device' => $device,
            'plain_token' => $plainToken,
        ];
    }

    /**
     * Revoke a paired Chrome Extension device immediately.
     */
    public function revokeDevice(WhatsAppWebDevice $device, ?User $actor = null): void
    {
        $device->forceFill([
            'is_active' => false,
            'is_primary' => false,
            'revoked_at' => now(),
            'last_status' => WhatsAppWebDevice::STATUS_DISCONNECTED,
            'expires_at' => now(),
        ])->save();

        WhatsAppWebChallenge::where('device_id', $device->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'expired',
                'reason' => 'Device revoked.',
            ]);

        $this->logEvent(
            eventType: 'device_revoked',
            userId: $actor?->id ?? $device->user_id,
            deviceId: $device->id,
            status: WhatsAppWebDevice::STATUS_DISCONNECTED,
            allowed: false,
            reason: 'Chrome extension device revoked.'
        );
    }

    /**
     * Normalize any incoming session status string into one of the 6 strict constants.
     */
    public function normalizeStatus(?string $status): string
    {
        $upper = strtoupper(trim((string) $status));

        return in_array($upper, WhatsAppWebDevice::VALID_STATUSES, true)
            ? $upper
            : WhatsAppWebDevice::STATUS_UNKNOWN;
    }

    /**
     * Record a heartbeat / state transition reported by the Chrome Extension.
     */
    public function recordStatusUpdate(
        WhatsAppWebDevice $device,
        string $rawStatus,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $reason = null
    ): WhatsAppWebDevice {
        $status = $this->normalizeStatus($rawStatus);
        $previousStatus = $device->last_status;
        $now = now();

        $device->forceFill([
            'last_status' => $status,
            'last_seen_at' => $now,
            'last_verified_at' => $now,
            'expires_at' => $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS),
            'last_ip' => $ip ?? $device->last_ip,
            'user_agent' => $userAgent ? Str::limit($userAgent, 255, '') : $device->user_agent,
        ])->save();

        if ($previousStatus !== $status) {
            $this->logEvent(
                eventType: 'status_transition',
                userId: $device->user_id,
                deviceId: $device->id,
                status: $status,
                allowed: $status === WhatsAppWebDevice::STATUS_ACTIVE,
                reason: $reason ?: "Status changed from {$previousStatus} to {$status}."
            );
        }

        return $device;
    }

    /**
     * Complete a pending verification challenge with the live WhatsApp Web status from Chrome.
     */
    public function submitChallengeResponse(
        WhatsAppWebDevice $device,
        string $nonce,
        string $rawStatus,
        ?string $reason = null
    ): ?WhatsAppWebChallenge {
        $challenge = WhatsAppWebChallenge::where('device_id', $device->id)
            ->where('nonce', $nonce)
            ->where('status', 'pending')
            ->first();

        if (!$challenge) {
            return null;
        }

        $status = $this->normalizeStatus($rawStatus);

        if ($challenge->isExpired()) {
            $challenge->forceFill([
                'status' => 'expired',
                'reported_status' => $status,
                'reason' => 'Challenge expired before response arrived.',
                'responded_at' => now(),
            ])->save();

            return $challenge;
        }

        $challenge->forceFill([
            'status' => 'completed',
            'reported_status' => $status,
            'reason' => $reason ? Str::limit($reason, 255, '') : null,
            'responded_at' => now(),
        ])->save();

        $this->recordStatusUpdate($device, $status, reason: $reason);

        return $challenge;
    }

    /**
     * Request a fresh live session check from the registered Chrome Extension before sending.
     * Always fails closed on any non-ACTIVE status, offline extension, or timeout.
     *
     * @return array{allowed: bool, status: string, reason: string, device_id: ?int, ui_label: string}
     */
    public function verifyFreshForSending(
        ?int $adminUserId = null,
        ?string $recipientPhone = null,
        ?int $waitMs = null
    ): array {
        $device = $this->resolveTargetDevice($adminUserId);

        if (!$device) {
            return $this->blockSending(
                userId: $adminUserId,
                deviceId: null,
                status: WhatsAppWebDevice::STATUS_NOT_OPEN,
                recipientPhone: $recipientPhone,
                reason: 'No active registered Chrome Extension device found.'
            );
        }

        if (!$device->isOnline(self::HEARTBEAT_TTL_SECONDS)) {
            return $this->blockSending(
                userId: $device->user_id,
                deviceId: $device->id,
                status: WhatsAppWebDevice::STATUS_UNKNOWN,
                recipientPhone: $recipientPhone,
                reason: 'Registered Chrome Extension is offline or status heartbeat is stale.'
            );
        }

        // Issue a fresh cryptographic nonce challenge and await live verification from Chrome
        $challenge = $this->createChallenge($device);
        $timeoutMs = $waitMs ?? (int) config('whatsapp.web_challenge_wait_ms', self::DEFAULT_CHALLENGE_WAIT_MS);
        $pollIntervalMs = max(10, (int) config('whatsapp.web_challenge_poll_interval_ms', self::DEFAULT_POLL_INTERVAL_MS));

        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (microtime(true) < $deadline) {
            $challenge->refresh();
            if ($challenge->status !== 'pending') {
                break;
            }
            usleep($pollIntervalMs * 1000);
        }

        $challenge->refresh();

        if ($challenge->status === 'pending') {
            $challenge->forceFill([
                'status' => 'expired',
                'reason' => 'Verification timed out waiting for Chrome Extension response.',
            ])->save();

            return $this->blockSending(
                userId: $device->user_id,
                deviceId: $device->id,
                status: WhatsAppWebDevice::STATUS_UNKNOWN,
                recipientPhone: $recipientPhone,
                reason: 'Fresh WhatsApp Web verification timed out (fail-closed).'
            );
        }

        if ($challenge->status !== 'completed') {
            return $this->blockSending(
                userId: $device->user_id,
                deviceId: $device->id,
                status: $challenge->reported_status ?: WhatsAppWebDevice::STATUS_UNKNOWN,
                recipientPhone: $recipientPhone,
                reason: $challenge->reason ?: 'WhatsApp Web verification challenge did not complete.'
            );
        }

        $reportedStatus = $this->normalizeStatus($challenge->reported_status);

        if ($reportedStatus !== WhatsAppWebDevice::STATUS_ACTIVE) {
            return $this->blockSending(
                userId: $device->user_id,
                deviceId: $device->id,
                status: $reportedStatus,
                recipientPhone: $recipientPhone,
                reason: "Blocked because WhatsApp Web session status is {$reportedStatus}."
            );
        }

        $this->logEvent(
            eventType: 'challenge_passed',
            userId: $device->user_id,
            deviceId: $device->id,
            status: WhatsAppWebDevice::STATUS_ACTIVE,
            recipientPhone: $recipientPhone,
            allowed: true,
            reason: 'Fresh WhatsApp Web ACTIVE session confirmed.'
        );

        return [
            'allowed' => true,
            'status' => WhatsAppWebDevice::STATUS_ACTIVE,
            'reason' => 'WhatsApp Web session is ACTIVE and freshly verified.',
            'device_id' => $device->id,
            'ui_label' => 'WhatsApp Web Connected',
        ];
    }

    /**
     * Create a single-use short-lived challenge for a device.
     */
    public function createChallenge(WhatsAppWebDevice $device): WhatsAppWebChallenge
    {
        WhatsAppWebChallenge::where('device_id', $device->id)
            ->where('status', 'pending')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);

        $now = now();

        return WhatsAppWebChallenge::create([
            'device_id' => $device->id,
            'nonce' => bin2hex(random_bytes(24)),
            'status' => 'pending',
            'requested_at' => $now,
            'expires_at' => $now->copy()->addSeconds(self::CHALLENGE_TTL_SECONDS),
        ]);
    }

    /**
     * Return all devices and the summarized connection indicator for the Admin UI.
     *
     * @return array{ui_state: string, ui_label: string, status: string, instruction: string, devices: Collection<int, WhatsAppWebDevice>, recent_logs: Collection<int, WhatsAppWebSessionLog>}
     */
    public function getAdminStatusSummary(?int $userId = null): array
    {
        $devicesQuery = WhatsAppWebDevice::with('user')
            ->where('is_active', true)
            ->orderByDesc('is_primary')
            ->orderByDesc('last_seen_at');

        if ($userId !== null) {
            $devicesQuery->where('user_id', $userId);
        }

        $devices = $devicesQuery->get();

        $logsQuery = WhatsAppWebSessionLog::with('device')
            ->latest()
            ->limit(15);

        if ($userId !== null) {
            $logsQuery->where('user_id', $userId);
        }

        $recentLogs = $logsQuery->get();

        $primary = $devices->first(fn (WhatsAppWebDevice $d) => $d->isOnline(self::HEARTBEAT_TTL_SECONDS))
            ?? $devices->first();

        if (!$primary) {
            return [
                'ui_state' => 'not_connected',
                'ui_label' => 'WhatsApp Web Not Connected',
                'status' => WhatsAppWebDevice::STATUS_NOT_OPEN,
                'instruction' => 'Pair the Chrome Extension, open https://web.whatsapp.com/ in Chrome, and scan the QR code.',
                'devices' => $devices,
                'recent_logs' => $recentLogs,
            ];
        }

        if (!$primary->isOnline(self::HEARTBEAT_TTL_SECONDS)) {
            return [
                'ui_state' => 'failed',
                'ui_label' => 'Connection Verification Failed',
                'status' => WhatsAppWebDevice::STATUS_UNKNOWN,
                'instruction' => 'Extension heartbeat timed out. Ensure Chrome is open with the extension enabled and https://web.whatsapp.com/ logged in.',
                'devices' => $devices,
                'recent_logs' => $recentLogs,
            ];
        }

        $status = $primary->last_status;
        if ($status === WhatsAppWebDevice::STATUS_ACTIVE && $primary->isFreshlyActive()) {
            return [
                'ui_state' => 'connected',
                'ui_label' => 'WhatsApp Web Connected',
                'status' => $status,
                'instruction' => 'Active WhatsApp Web session verified. Chatbot replies are permitted.',
                'devices' => $devices,
                'recent_logs' => $recentLogs,
            ];
        }

        if ($status === WhatsAppWebDevice::STATUS_CONNECTING) {
            return [
                'ui_state' => 'checking',
                'ui_label' => 'Checking Connection',
                'status' => $status,
                'instruction' => 'WhatsApp Web is currently connecting. Chatbot replies remain paused until ACTIVE.',
                'devices' => $devices,
                'recent_logs' => $recentLogs,
            ];
        }

        if ($status === WhatsAppWebDevice::STATUS_UNKNOWN) {
            return [
                'ui_state' => 'failed',
                'ui_label' => 'Connection Verification Failed',
                'status' => $status,
                'instruction' => 'Could not verify WhatsApp Web session. Open https://web.whatsapp.com/ in Chrome and scan the QR code if logged out.',
                'devices' => $devices,
                'recent_logs' => $recentLogs,
            ];
        }

        return [
            'ui_state' => 'not_connected',
            'ui_label' => 'WhatsApp Web Not Connected',
            'status' => $status,
            'instruction' => 'Open https://web.whatsapp.com/ in Chrome and scan the QR code to activate chatbot sending.',
            'devices' => $devices,
            'recent_logs' => $recentLogs,
        ];
    }

    /**
     * Resolve the target admin device (strictly separated per admin if $adminUserId is provided).
     */
    public function resolveTargetDevice(?int $adminUserId = null): ?WhatsAppWebDevice
    {
        $query = WhatsAppWebDevice::query()
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->orderByDesc('is_primary')
            ->orderByDesc('last_seen_at');

        if ($adminUserId !== null) {
            $query->where('user_id', $adminUserId);
        } else {
            $query->whereHas('user', function ($q) {
                $q->whereIn('role', ['superadmin', 'admin']);
            });
        }

        $candidates = $query->get();

        // Prefer an online device (primary first, then any active online device of the admin)
        $online = $candidates->first(fn (WhatsAppWebDevice $d) => $d->isOnline(self::HEARTBEAT_TTL_SECONDS));

        return $online ?? $candidates->first();
    }

    /**
     * @return array{allowed: false, status: string, reason: string, device_id: ?int, ui_label: string}
     */
    protected function blockSending(
        ?int $userId,
        ?int $deviceId,
        string $status,
        ?string $recipientPhone,
        string $reason
    ): array {
        $this->logEvent(
            eventType: 'send_blocked',
            userId: $userId,
            deviceId: $deviceId,
            status: $status,
            recipientPhone: $recipientPhone,
            allowed: false,
            reason: $reason
        );

        Log::warning('Chatbot message blocked due to WhatsApp Web session check', [
            'user_id' => $userId,
            'device_id' => $deviceId,
            'status' => $status,
            'recipient_phone' => $recipientPhone,
            'reason' => $reason,
        ]);

        $uiLabel = match ($status) {
            WhatsAppWebDevice::STATUS_CONNECTING => 'Checking Connection',
            WhatsAppWebDevice::STATUS_UNKNOWN => 'Connection Verification Failed',
            default => 'WhatsApp Web Not Connected',
        };

        return [
            'allowed' => false,
            'status' => $status,
            'reason' => $reason,
            'device_id' => $deviceId,
            'ui_label' => $uiLabel,
        ];
    }

    protected function logEvent(
        string $eventType,
        ?int $userId = null,
        ?int $deviceId = null,
        ?string $status = null,
        ?string $recipientPhone = null,
        bool $allowed = false,
        ?string $reason = null,
        array $context = []
    ): void {
        try {
            WhatsAppWebSessionLog::create([
                'user_id' => $userId,
                'device_id' => $deviceId,
                'event_type' => $eventType,
                'session_status' => $status,
                'recipient_phone' => $recipientPhone,
                'allowed' => $allowed,
                'reason' => $reason ? Str::limit($reason, 255, '') : null,
                'context' => !empty($context) ? $context : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to persist WhatsAppWebSessionLog: ' . $e->getMessage());
        }
    }
}
