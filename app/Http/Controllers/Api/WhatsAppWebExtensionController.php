<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppWebChallenge;
use App\Models\WhatsAppWebDevice;
use App\Services\WhatsAppWebSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WhatsAppWebExtensionController extends Controller
{
    public function __construct(
        protected WhatsAppWebSessionService $sessionService
    ) {
    }

    /**
     * Extension endpoint: Report current WhatsApp Web tab session status.
     */
    public function reportStatus(Request $request): JsonResponse
    {
        /** @var WhatsAppWebDevice $device */
        $device = $request->attributes->get('whatsapp_web_device');

        $validated = $request->validate([
            'status' => 'required|string|max:32',
            'reason' => 'nullable|string|max:255',
        ]);

        $updated = $this->sessionService->recordStatusUpdate(
            $device,
            $validated['status'],
            $request->ip(),
            $request->userAgent(),
            $validated['reason'] ?? null
        );

        return response()->json([
            'success' => true,
            'device_id' => $updated->id,
            'device_uid' => $updated->device_uid,
            'status' => $updated->last_status,
            'expires_at' => $updated->expires_at?->toIso8601String(),
        ]);
    }

    /**
     * Extension endpoint: Poll for any pending fresh-verification challenge from Laravel.
     * Supports short long-polling (up to 4s) so incoming chatbot webhooks get instant verification.
     */
    public function pollChallenge(Request $request): JsonResponse
    {
        /** @var WhatsAppWebDevice $device */
        $device = $request->attributes->get('whatsapp_web_device');

        $waitSeconds = min(4, max(0, (int) $request->query('wait', 3)));
        $deadline = microtime(true) + $waitSeconds;

        do {
            $challenge = WhatsAppWebChallenge::where('device_id', $device->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->first();

            if ($challenge) {
                return response()->json([
                    'success' => true,
                    'has_challenge' => true,
                    'nonce' => $challenge->nonce,
                    'expires_at' => $challenge->expires_at->toIso8601String(),
                ]);
            }

            if ($waitSeconds > 0 && microtime(true) < $deadline) {
                usleep(150000);
                // Keep device online timestamp fresh during active long-poll
                $device->forceFill(['last_seen_at' => now()])->save();
            }
        } while ($waitSeconds > 0 && microtime(true) < $deadline);

        return response()->json([
            'success' => true,
            'has_challenge' => false,
        ]);
    }

    /**
     * Extension endpoint: Submit a fresh challenge verification result.
     */
    public function submitChallenge(Request $request): JsonResponse
    {
        /** @var WhatsAppWebDevice $device */
        $device = $request->attributes->get('whatsapp_web_device');

        $validated = $request->validate([
            'nonce' => 'required|string|max:64',
            'status' => 'required|string|max:32',
            'reason' => 'nullable|string|max:255',
        ]);

        $challenge = $this->sessionService->submitChallengeResponse(
            $device,
            $validated['nonce'],
            $validated['status'],
            $validated['reason'] ?? null
        );

        if (!$challenge) {
            return response()->json([
                'success' => false,
                'message' => 'Pending verification challenge not found or already used.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'challenge_status' => $challenge->status,
            'reported_status' => $challenge->reported_status,
        ]);
    }

    /**
     * Admin UI endpoint: Register a new Chrome Extension device for the authenticated admin.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || (!$user->isSuperAdmin() && !$user->isAdmin())) {
            return response()->json([
                'success' => false,
                'message' => 'Only administrators can pair a WhatsApp Web extension device.',
            ], 403);
        }

        $validated = $request->validate([
            'device_name' => 'required|string|max:120',
            'is_primary' => 'nullable|boolean',
        ]);

        $result = $this->sessionService->registerDevice(
            $user,
            $validated['device_name'],
            null,
            (bool) ($validated['is_primary'] ?? true)
        );

        return response()->json([
            'success' => true,
            'device' => [
                'id' => $result['device']->id,
                'device_uid' => $result['device']->device_uid,
                'device_name' => $result['device']->device_name,
                'is_primary' => $result['device']->is_primary,
            ],
            'device_token' => $result['plain_token'],
            'backend_url' => url('/'),
        ], 201);
    }

    /**
     * Admin UI endpoint: Fetch live WhatsApp Web connection status summary.
     */
    public function adminStatus(): JsonResponse
    {
        $user = Auth::user();
        $userId = ($user && !$user->isSuperAdmin()) ? $user->id : null;
        $summary = $this->sessionService->getAdminStatusSummary($userId);

        return response()->json([
            'success' => true,
            'ui_state' => $summary['ui_state'],
            'ui_label' => $summary['ui_label'],
            'status' => $summary['status'],
            'instruction' => $summary['instruction'],
            'devices' => $summary['devices']->map(fn (WhatsAppWebDevice $d) => [
                'id' => $d->id,
                'device_uid' => $d->device_uid,
                'device_name' => $d->device_name,
                'owner' => $d->user?->name,
                'last_status' => $d->last_status,
                'is_online' => $d->isOnline(WhatsAppWebSessionService::HEARTBEAT_TTL_SECONDS),
                'is_primary' => $d->is_primary,
                'last_verified_at' => $d->last_verified_at?->diffForHumans(),
            ])->values(),
            'recent_logs' => $summary['recent_logs']->map(fn ($l) => [
                'event_type' => $l->event_type,
                'session_status' => $l->session_status,
                'recipient_phone' => $l->recipient_phone,
                'allowed' => $l->allowed,
                'reason' => $l->reason,
                'created_at' => $l->created_at?->format('M d, H:i:s'),
            ])->values(),
        ]);
    }

    /**
     * Admin UI endpoint: Trigger an on-demand live verification check right now.
     */
    public function verifyNow(): JsonResponse
    {
        $user = Auth::user();
        $userId = ($user && !$user->isSuperAdmin()) ? $user->id : null;

        $result = $this->sessionService->verifyFreshForSending($userId);

        return response()->json([
            'success' => $result['allowed'],
            'status' => $result['status'],
            'ui_label' => $result['ui_label'],
            'reason' => $result['reason'],
        ]);
    }

    /**
     * Admin UI endpoint: Revoke a registered extension device.
     */
    public function revokeDevice(int $id): JsonResponse
    {
        $user = Auth::user();
        $device = WhatsAppWebDevice::findOrFail($id);

        if (!$user || (!$user->isSuperAdmin() && (int) $device->user_id !== (int) $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to revoke this device.',
            ], 403);
        }

        $this->sessionService->revokeDevice($device, $user);

        return response()->json([
            'success' => true,
            'message' => 'Device revoked successfully.',
        ]);
    }
}
