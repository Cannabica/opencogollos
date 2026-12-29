{{--
    Card «Instalá la app» (PWA instalable, Fase 1).

    - Visible sólo si la app NO está instalada ya (display-mode: standalone) y el usuario no la
      descartó (localStorage `oi_install_card` = cerrado).
    - Si el navegador dispara beforeinstallprompt (Chrome Android), el botón «Instalar» abre el
      diálogo nativo; si no (iOS/Safari o Chrome sin el evento), muestra las instrucciones del menú.
    - El evento lo guarda el script del head (`filament.manifest-link`) porque se dispara antes de
      que la tarjeta exista en el DOM.
--}}
<div class="carta carta--instalar" x-data="oiInstallCard" x-show="visible" x-cloak>
    <img class="instalar-icono" src="/android-icon-96x96.png" alt="" width="44" height="44">

    <div class="instalar-texto">
        <h3>{{ __('Install this app on your phone') }}</h3>
        <p x-show="puede">{{ __('It opens like any other app, in full screen and with its own icon.') }}</p>
        <p x-show="!puede">{{ __('From the browser menu (⋮) choose "Install app" or "Add to home screen".') }}</p>
    </div>

    <div class="instalar-acciones">
        <button type="button" class="boton-principal" x-show="puede" @click="instalar()">
            {{ __('Install') }}
        </button>
        <a href="/tenant/tutorials/instalar-app" class="instalar-link">{{ __('Learn how') }}</a>
        <button type="button" class="instalar-cerrar" @click="cerrar()">{{ __('Not now') }}</button>
    </div>
</div>

<script data-navigate-once>
    document.addEventListener('alpine:init', () => {
        Alpine.data('oiInstallCard', () => ({
            visible: false,
            puede: false,

            init() {
                // Ya instalada (o abierta como app): no hay nada que ofrecer.
                const standalone = window.matchMedia('(display-mode: standalone)').matches
                    || window.navigator.standalone === true;
                if (standalone) {
                    return;
                }
                if (localStorage.getItem('oi_install_card') === 'cerrado') {
                    return;
                }

                this.visible = true;
                this.puede = !!(window.__oiInstall && window.__oiInstall.event);

                this._onDisponible = () => { this.puede = true; };
                this._onHecha = () => { this.cerrar(); };
                document.addEventListener('oi-install-disponible', this._onDisponible);
                document.addEventListener('oi-install-hecha', this._onHecha);
            },

            async instalar() {
                const evento = window.__oiInstall && window.__oiInstall.event;
                if (!evento) {
                    return;
                }

                evento.prompt();
                try {
                    await evento.userChoice;
                } catch (e) {
                    // El usuario cerró el diálogo: no es un error.
                }

                // El evento se consume una sola vez.
                window.__oiInstall.event = null;
                this.puede = false;
            },

            cerrar() {
                this.visible = false;
                localStorage.setItem('oi_install_card', 'cerrado');
            },
        }));
    });
</script>
