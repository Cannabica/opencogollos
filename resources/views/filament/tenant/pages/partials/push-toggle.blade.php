{{--
    Tarjeta «Notificaciones en el celular» (Web Push, Fase 4).

    - Sólo se muestra si hay VAPID pública configurada (config services.webpush.public_key)
      y si el navegador soporta service worker + PushManager + Notification.
    - Al activar: Notification.requestPermission() → pushManager.subscribe() → POST
      /push/subscribe con el JSON de la suscripción (endpoint + claves p256dh/auth).
    - Al desactivar: DELETE /push/unsubscribe y unsubscribe() local.
    - El envío real de las notificaciones lo hace el servidor (ver ESTADO.md → «Envío de push»).
--}}
@php($vapid = config('services.webpush.public_key'))

@if (filled($vapid))
    <div class="carta carta--push" x-data="oiPush('{{ $vapid }}', '{{ csrf_token() }}')" x-init="init()" x-show="soportado" x-cloak>
        <div class="instalar-texto">
            <h3>{{ __('Notifications on your phone') }}</h3>
            <p x-show="!activado">{{ __('Get product reminder alerts and weather warnings on this device.') }}</p>
            <p x-show="activado">{{ __('Notifications are on for this device.') }}</p>
        </div>

        <div class="instalar-acciones">
            <button type="button" class="boton-principal" x-show="!activado" @click="activar()">
                {{ __('Turn on notifications') }}
            </button>
            <button type="button" class="instalar-cerrar" x-show="activado" @click="desactivar()">
                {{ __('Turn off') }}
            </button>
        </div>
    </div>

    <script data-navigate-once>
        document.addEventListener('alpine:init', () => {
            Alpine.data('oiPush', (vapid, csrf) => ({
                soportado: 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window,
                activado: false,

                async init() {
                    if (!this.soportado) {
                        return;
                    }
                    try {
                        const reg = await navigator.serviceWorker.ready;
                        const sub = await reg.pushManager.getSubscription();
                        this.activado = !!sub;
                    } catch (e) {
                        this.activado = false;
                    }
                },

                async activar() {
                    if (Notification.permission !== 'granted') {
                        const permiso = await Notification.requestPermission();
                        if (permiso !== 'granted') {
                            return;
                        }
                    }
                    const reg = await navigator.serviceWorker.ready;
                    const sub = await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: this.clave(vapid),
                    });
                    await fetch('/push/subscribe', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify(sub.toJSON()),
                    });
                    this.activado = true;
                },

                async desactivar() {
                    const reg = await navigator.serviceWorker.ready;
                    const sub = await reg.pushManager.getSubscription();
                    if (sub) {
                        await fetch('/push/unsubscribe', {
                            method: 'DELETE',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                            body: JSON.stringify({ endpoint: sub.endpoint }),
                        });
                        await sub.unsubscribe();
                    }
                    this.activado = false;
                },

                clave(base64) {
                    const relleno = '='.repeat((4 - (base64.length % 4)) % 4);
                    const limpio = (base64 + relleno).replace(/-/g, '+').replace(/_/g, '/');
                    const raw = atob(limpio);
                    const salida = new Uint8Array(raw.length);
                    for (let i = 0; i < raw.length; i++) {
                        salida[i] = raw.charCodeAt(i);
                    }
                    return salida;
                },
            }));
        });
    </script>
@endif
