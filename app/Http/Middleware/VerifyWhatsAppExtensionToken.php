<?php

namespace App\Http\Middleware;

use App\Models\WhatsAppWebDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class VerifyWhatsAppExtensionToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->isAllowedTransport($request)) {
            return response()->json([
                'success' => false,
                'message' => 'HTTPS is required for Chrome Extension communication.',
            ], 403);
        }

        $plainToken = $request->bearerToken();
        if (empty($plainToken)) {
            return response()->json([
                'success' => false,
                'message' => 'Extension authentication token is required.',
            ], 401);
        }

        $tokenHash = hash('sha256', $plainToken);
        $device = WhatsAppWebDevice::with('user')
            ->where('token_hash', $tokenHash)
            ->first();

        if (!$device || $device->isRevoked() || !$device->user) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or revoked Chrome Extension device token.',
            ], 401);
        }

        $device->forceFill([
            'last_seen_at' => now(),
            'last_ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
        ])->save();

        $request->attributes->set('whatsapp_web_device', $device);

        return $next($request);
    }

    protected function isAllowedTransport(Request $request): bool
    {
        if ($request->secure()) {
            return true;
        }

        if (app()->environment('local', 'testing')) {
            return true;
        }

        $host = strtolower((string) $request->getHost());
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}
