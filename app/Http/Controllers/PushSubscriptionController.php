<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alta y baja de suscripciones Web Push (Fase 4).
 *
 * Sin la librería de envío instalada todavía: esto guarda lo que el navegador da al
 * suscribirse (`PushSubscription.toJSON()`). El envío se engancha después con
 * minishlink/web-push y las claves VAPID (ver ESTADO.md → «Envío de push»).
 */
class PushSubscriptionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'endpoint' => ['required', 'string', 'url', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();

        PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($datos['endpoint'])],
            [
                'user_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'endpoint' => $datos['endpoint'],
                'p256dh' => $datos['keys']['p256dh'],
                'auth' => $datos['keys']['auth'],
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'is_active' => true,
            ]
        );

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000'],
        ]);

        PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($datos['endpoint']))
            ->delete();

        return response()->json(['ok' => true]);
    }
}
