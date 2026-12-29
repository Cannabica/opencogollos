{{--
    Borrador offline de una acción (Fase 3, punto 15).

    En el galpón la señal se corta justo cuando estás cargando una acción: si el form se
    recarga o se cierra la pestaña, se pierde todo. Acá el estado del form (la propiedad
    `data` del componente Livewire de Filament, o sea `$wire.data`, que es el valor vivo
    del cliente aunque todavía no se haya sincronizado con el servidor) se copia a
    localStorage cuando cambia, y al volver a /tenant/actions/create se restaura solo con
    un aviso y un botón «Descartar borrador». Al guardar bien (evento
    `oi-borrador-guardado` que dispara CreateActions::afterCreate) se borra.

    Se guarda con un sondeo corto (cada 900 ms) porque `wire:model` de Filament va
    diferido: escuchar sólo el evento input no ve lo que cambió Alpine, y con la red
    caída no hay commit contra el cual engancharse.

    Las fotos no se guardan: son archivos temporales del FileUpload y no se pueden
    reconstruir desde JSON.

    El render hook se registra en AppServiceProvider sólo para la ruta create de acciones
    (y para los updates de Livewire de esa página): acá no hay @if de ruta porque el
    partial también se re-renderiza en cada commit de Livewire y la ruta del POST es
    livewire.update.
--}}
<div id="oi-borrador-accion" hidden></div>

<div id="oi-borrador-aviso" role="status" aria-live="polite"
    style="display:none;gap:.75rem;align-items:center;justify-content:space-between;flex-wrap:wrap;
           margin:0 0 1rem;padding:.625rem .875rem;border-radius:.75rem;
           background:#e8f1fb;border:1px solid #2369B5;color:#123a63;font-size:.875rem;line-height:1.35;">
    <span>{{ __('Draft recovered — you can keep editing where you left off') }}</span>
    <button type="button" id="oi-borrador-descartar"
        style="min-height:36px;padding:.375rem .75rem;border-radius:.5rem;border:1px solid #2369B5;
               background:#fff;color:#123a63;font-weight:600;font-size:.8125rem;cursor:pointer;">
        {{ __('Discard draft') }}
    </button>
</div>

<div id="oi-borrador-sincola" role="status" aria-live="polite"
    style="display:none;gap:.75rem;align-items:center;justify-content:space-between;flex-wrap:wrap;
           margin:0 0 1rem;padding:.625rem .875rem;border-radius:.75rem;
           background:#fff7e6;border:1px solid #b7791f;color:#744210;font-size:.875rem;line-height:1.35;">
    <span id="oi-borrador-sincola-texto">{{ __('Offline — save it to send when the connection comes back') }}</span>
    <a href="/tenant/actions/create"
        style="min-height:36px;display:inline-flex;align-items:center;padding:.375rem .75rem;border-radius:.5rem;
               border:1px solid #b7791f;background:#fff;color:#744210;font-weight:600;font-size:.8125rem;text-decoration:none;">
        {{ __('Offline form') }}
    </a>
</div>

<script>
(function () {
    if (window.__oiBorradorAccion) {
        return;
    }
    window.__oiBorradorAccion = true;

    var TENANT = '{{ auth()->user()->tenant_id }}';
    var KEY = 'oi_accion_borrador_' + TENANT;
    var DIAS = 7;
    var aviso = document.getElementById('oi-borrador-aviso');
    var boton = document.getElementById('oi-borrador-descartar');
    // Estado base: lo que trae el formulario al abrir. El borrador sólo se guarda cuando
    // el estado se aparta de la base (si no, abrir la pantalla ya creaba un «borrador»
    // y el aviso aparecía siempre).
    var inicial = null;
    var ultimo = null;
    var restaurando = false;

    // «Repetir último riego» (y cualquier otro prellenado) llega por query string: en ese
    // caso el formulario ya viene armado a propósito y no se pisa con un borrador viejo.
    var conPrellenado = false;
    try {
        conPrellenado = new URLSearchParams(window.location.search).has('selected_plants');
    } catch (e) {}

    function esFormularioDeAccion() {
        return !!document.getElementById('data.action_date');
    }

    function componente() {
        if (!window.Livewire || typeof Livewire.all !== 'function') {
            return null;
        }
        var lista = Livewire.all();
        for (var i = 0; i < lista.length; i++) {
            var c = lista[i];
            if (c && c.el && c.el.querySelector && c.el.querySelector('#oi-borrador-accion')) {
                return c;
            }
        }
        return null;
    }

    function estado() {
        var c = componente();
        if (!c) {
            return null;
        }
        try {
            var fila = Livewire.find(c.id);
            var datos = fila && fila.data ? JSON.parse(JSON.stringify(fila.data)) : null;
            if (!datos) {
                return null;
            }
            if (datos.observation && typeof datos.observation === 'object') {
                delete datos.observation.image;
                delete datos.observation.original_filenames;
            }
            return datos;
        } catch (e) {
            return null;
        }
    }

    function serialActual() {
        var datos = estado();
        return datos ? JSON.stringify(datos) : null;
    }

    function guardar(serial) {
        try {
            localStorage.setItem(KEY, JSON.stringify({ datos: JSON.parse(serial), guardado: Date.now() }));
            ultimo = serial;
        } catch (e) {
            // sin espacio o localStorage bloqueado: el panel sigue funcionando igual.
        }
    }

    function vigilar() {
        if (restaurando || !esFormularioDeAccion()) {
            return;
        }
        var serial = serialActual();
        if (!serial) {
            return;
        }
        if (inicial === null) {
            inicial = serial;
            return;
        }
        if (serial === inicial || serial === ultimo) {
            return;
        }
        guardar(serial);
    }

    function leer() {
        try {
            var raw = localStorage.getItem(KEY);
            if (!raw) {
                return null;
            }
            var o = JSON.parse(raw);
            if (!o || !o.datos) {
                return null;
            }
            if (o.guardado && Date.now() - o.guardado > DIAS * 24 * 3600 * 1000) {
                localStorage.removeItem(KEY);
                return null;
            }
            return o.datos;
        } catch (e) {
            return null;
        }
    }

    function mostrarAviso() {
        if (aviso) {
            aviso.style.display = 'flex';
        }
    }

    function ocultarAviso() {
        if (aviso) {
            aviso.style.display = 'none';
        }
    }

    function restaurar() {
        if (!esFormularioDeAccion() || conPrellenado) {
            return;
        }
        var datos = leer();
        if (!datos || !Object.keys(datos).length) {
            return;
        }
        var intentos = 0;
        var iv = setInterval(function () {
            var c = componente();
            intentos++;
            if (c) {
                clearInterval(iv);
                restaurando = true;
                var serial = JSON.stringify(datos);
                // El commit de Livewire re-renderiza la página y el morph repone el
                // estilo del servidor (display:none): el aviso se muestra recién acá.
                var listo = function () {
                    mostrarAviso();
                    inicial = serial;
                    ultimo = serial;
                };
                try {
                    // set(..., false): setea el estado en el cliente sin pegarle al servidor
                    // (Alpine re-dibuja los campos igual). Con red tampoco hace falta el
                    // commit acá, y sin red el commit fallaría y no se restauraría nada.
                    Promise.resolve(Livewire.find(c.id).set('data', datos, false)).then(listo, listo);
                } catch (e) {
                    listo();
                }
                setTimeout(function () { restaurando = false; }, 900);
            } else if (intentos > 40) {
                clearInterval(iv);
            }
        }, 250);
    }

    window.addEventListener('load', function () {
        restaurar();
        setInterval(vigilar, 900);
        // Si ya está sin señal al abrir la pantalla, avisar que se puede guardar igual.
        if (esFormularioDeAccion() && navigator.onLine === false) {
            mostrarSincola();
        }
    });

    window.addEventListener('offline', function () {
        if (esFormularioDeAccion()) {
            mostrarSincola();
        }
    });

    window.addEventListener('online', function () {
        if (sincola && sincola.style.display !== 'none' && window.OiOfflineQueue && !window.OiOfflineQueue.leerCola().length) {
            ocultarSincola();
        }
    });

    if (boton) {
        boton.addEventListener('click', function () {
            try { localStorage.removeItem(KEY); } catch (e) {}
            // Lo que hay en pantalla pasa a ser la base: editar desde acá vuelve a
            // guardar un borrador nuevo, pero no hay aviso hasta que exista otro.
            inicial = serialActual();
            ultimo = null;
            ocultarAviso();
        });
    }

    // ----- Cargar la acción sin conexión --------------------------------------------------
    // Si no hay red, «Guardar» no puede llegar al servidor. En vez de perder lo cargado ni
    // dejar un error de Livewire, el estado del form se encola en la cola de acciones sin
    // conexión (pwa/offline-queue) y se sube solo cuando vuelve la señal.
    var sincola = document.getElementById('oi-borrador-sincola');
    var sincolaTexto = document.getElementById('oi-borrador-sincola-texto');

    function resumenDeLaPantalla(datos) {
        var partes = [];
        if (datos && datos.action_date) {
            partes.push(String(datos.action_date).slice(0, 10));
        }
        var indoor = document.querySelector('#data\\.indoor_id');
        if (indoor && indoor.selectedOptions && indoor.selectedOptions[0]) {
            partes.push(indoor.selectedOptions[0].textContent.trim());
        }
        var plantas = datos && Array.isArray(datos.plants) ? datos.plants.length : 0;
        if (plantas) {
            partes.push(plantas + (plantas === 1 ? ' planta' : ' plantas'));
        }
        return partes.join(' · ') || 'Acción cargada sin conexión';
    }

    var sincolaPorDefecto = sincolaTexto ? sincolaTexto.textContent : '';

    function mostrarSincola(texto) {
        if (!sincola) {
            return;
        }
        if (sincolaTexto) {
            sincolaTexto.textContent = texto || sincolaPorDefecto;
        }
        sincola.style.display = 'flex';
    }

    function ocultarSincola() {
        if (!sincola) {
            return;
        }
        sincola.style.display = 'none';
        if (sincolaTexto) {
            sincolaTexto.textContent = sincolaPorDefecto;
        }
    }

    // Lo mínimo para que una acción encolada tenga chance de subir después: si falta algo,
    // avisamos acá (sin conexión no hay validación del servidor que lo frene).
    function faltaEnElFormulario(datos) {
        if (!datos || !datos.action_date) {
            return 'Poné la fecha';
        }
        if (!datos.indoor_id) {
            return 'Elegí el lugar';
        }
        if (!datos.action_type_id) {
            return 'Elegí el tipo de acción';
        }
        if (!Array.isArray(datos.plants) || !datos.plants.length) {
            return 'Elegí al menos una planta';
        }
        return null;
    }

    function encolarSinRed(ev) {
        var cola = window.OiOfflineQueue;
        if (!cola) {
            return false;
        }
        var datos = estado();
        if (!datos) {
            return false;
        }
        // Frena la acción de Livewire (que igual fallaría sin red).
        ev.preventDefault();
        ev.stopImmediatePropagation();

        var falta = faltaEnElFormulario(datos);
        if (falta) {
            mostrarSincola('Sin conexión: ' + falta + ' antes de guardar (o cargala en el formulario sin conexión).');
            return true;
        }

        cola.encolar(datos, resumenDeLaPantalla(datos));
        try { localStorage.removeItem(KEY); } catch (e) {}
        inicial = serialActual();
        ultimo = null;
        ocultarAviso();
        mostrarSincola('Acción guardada en el celular — se sube sola cuando vuelva la señal.');
        cola.enviar();
        return true;
    }

    document.addEventListener('submit', function (ev) {
        if (navigator.onLine || !esFormularioDeAccion()) {
            return;
        }
        encolarSinRed(ev);
    }, true);

    // «Guardar y crear otro» es un botón de Livewire (no un submit del form).
    document.addEventListener('click', function (ev) {
        if (navigator.onLine || !esFormularioDeAccion()) {
            return;
        }
        var boton = ev.target && ev.target.closest ? ev.target.closest('button, a') : null;
        if (!boton) {
            return;
        }
        var texto = (boton.innerText || '').trim().toLowerCase();
        if (texto === 'guardar y crear otro') {
            encolarSinRed(ev);
        }
    }, true);

    window.addEventListener('oi-offline-enviada', function (ev) {
        var d = ev.detail || {};
        if (d.enviadas) {
            mostrarSincola('Se subió la acción que tenías guardada sin conexión.');
        } else if (d.rechazadas) {
            mostrarSincola('No se pudo subir la acción guardada: ' + (d.mensajes || []).join(' / '));
        }
    });

    window.addEventListener('oi-borrador-guardado', function () {
        try { localStorage.removeItem(KEY); } catch (e) {}
        // La acción se guardó (y en «Guardar y crear otro» el form se resetea): que el
        // próximo tick tome como base lo que quede en pantalla, sin escribir borrador.
        inicial = null;
        ultimo = null;
        ocultarAviso();
    });
})();
</script>
