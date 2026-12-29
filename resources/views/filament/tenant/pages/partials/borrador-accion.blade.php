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
