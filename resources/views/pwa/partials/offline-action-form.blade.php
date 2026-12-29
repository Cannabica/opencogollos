{{--
    Formulario para cargar una acción sin conexión (PWA, Fase 3 punto 15).

    Lo usan dos envoltorios:
      - la página del panel AccionSinConexion (resources/views/filament/tenant/pages/
        accion-sin-conexion.blade.php): va con el marco de la app (menú, cabecera,
        colores) y es la que el service worker sirve en /tenant/actions/create sin red;
      - resources/views/pwa/offline-action.blade.php: página mínima suelta, por si el
        precache se hizo sin sesión (login) o si se abre /offline/accion a mano.

    Todo el CSS quedó bajo #oi-accion-offline para no tocar los estilos del panel.
    El catálogo (lugares, plantas vivas, tipos de acción y opciones) sale de localStorage,
    que lo actualiza pwa/offline-queue mientras hay red; lo que se carga acá queda en la
    cola oi_acciones_pendientes y se manda a POST /offline/acciones al volver la señal.
--}}
<style>
#oi-accion-offline { max-width: 42rem; }
#oi-accion-offline * { box-sizing: border-box; }
#oi-accion-offline .cabecera { display: flex; align-items: center; gap: .75rem; margin-bottom: 1rem; }
#oi-accion-offline .cabecera .marca { width: 2.25rem; height: 2.25rem; border-radius: .625rem; background: #2369B5; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: .875rem; flex: none; }
#oi-accion-offline h1 { margin: 0; font-size: 1.25rem; line-height: 1.25; }
#oi-accion-offline p.ayuda { margin: 0 0 1rem; font-size: .875rem; color: #4b5563; }
#oi-accion-offline .subtitulo { margin: 0; font-size: .8125rem; color: #4b5563; }
#oi-accion-offline .paso { display: flex; gap: .625rem; align-items: flex-start; margin-bottom: .875rem; }
#oi-accion-offline .paso .num { width: 1.75rem; height: 1.75rem; border-radius: 9999px; border: 2px solid #2369B5; color: #2369B5; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: .75rem; flex: none; }
#oi-accion-offline .paso h2 { margin: 0; font-size: 1rem; }
#oi-accion-offline .paso p { margin: .125rem 0 0; font-size: .8125rem; color: #4b5563; }
#oi-accion-offline .seccion { border: 1px solid #dbe3ec; border-radius: .75rem; padding: .875rem; margin-bottom: .875rem; background: #fff; }
#oi-accion-offline .acciones { display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; }
#oi-accion-offline a.cancelar { display: inline-flex; align-items: center; min-height: 44px; padding: 0 1.1rem; border-radius: .5rem; border: 1px solid #94a3b8; color: #334155; text-decoration: none; font-weight: 600; font-size: .9375rem; }
#oi-accion-offline .campo { margin-bottom: .875rem; }
#oi-accion-offline label, #oi-accion-offline .etiqueta { display: block; font-size: .875rem; font-weight: 600; margin-bottom: .3rem; }
#oi-accion-offline input[type="date"], #oi-accion-offline input[type="number"], #oi-accion-offline input[type="text"], #oi-accion-offline select, #oi-accion-offline textarea {
            width: 100%;
            min-height: 44px;
            padding: .5rem .625rem;
            border: 1px solid #cbd5e1;
            border-radius: .5rem;
            background: #fff;
            color: inherit;
            font: inherit;
            font-size: 1rem;
        }
#oi-accion-offline textarea { min-height: 80px; }
#oi-accion-offline input:focus-visible, #oi-accion-offline select:focus-visible, #oi-accion-offline textarea:focus-visible, #oi-accion-offline button:focus-visible {
            outline: 2px solid #1A4F88;
            outline-offset: 2px;
        }
#oi-accion-offline .plantas { display: grid; gap: .25rem; max-height: 40vh; overflow: auto; padding: .25rem; border: 1px solid #cbd5e1; border-radius: .5rem; background: #fff; }
#oi-accion-offline .planta { display: flex; align-items: center; gap: .5rem; min-height: 44px; padding: 0 .5rem; font-size: .9375rem; }
#oi-accion-offline .planta input { width: 1.15rem; height: 1.15rem; }
#oi-accion-offline .opciones { display: grid; gap: .25rem; }
#oi-accion-offline .opcion { display: flex; align-items: center; gap: .5rem; min-height: 44px; font-size: .9375rem; font-weight: 400; }
#oi-accion-offline .opcion input { width: 1.15rem; height: 1.15rem; }
#oi-accion-offline .fila { display: flex; gap: .5rem; }
#oi-accion-offline .fila > div { flex: 1; }
#oi-accion-offline button {
            min-height: 44px;
            padding: 0 1.1rem;
            border: 0;
            border-radius: .5rem;
            background: #2369B5;
            color: #fff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }
#oi-accion-offline button:hover { background: #1A4F88; }
#oi-accion-offline button.secundario { background: transparent; color: #2369B5; border: 1px solid #2369B5; }
#oi-accion-offline button.secundario:hover { background: #e8f1fb; }
#oi-accion-offline button.chico { min-height: 36px; padding: 0 .7rem; font-size: .8125rem; }
#oi-accion-offline button[disabled] { opacity: .55; cursor: not-allowed; }
#oi-accion-offline .cartel { margin: 0 0 1rem; padding: .625rem .875rem; border-radius: .75rem; font-size: .875rem; line-height: 1.35; }
#oi-accion-offline .cartel.aviso { background: #e8f1fb; border: 1px solid #2369B5; color: #123a63; }
#oi-accion-offline .cartel.bien { background: #e9f7ee; border: 1px solid #2f855a; color: #1c4532; }
#oi-accion-offline .cartel.error { background: #fdecec; border: 1px solid #c53030; color: #742a2a; }
#oi-accion-offline .cartel.oculto { display: none; }
#oi-accion-offline h2 { font-size: 1rem; margin: 1.5rem 0 .5rem; }
#oi-accion-offline .item { padding: .625rem .75rem; border: 1px solid #cbd5e1; border-radius: .625rem; margin-bottom: .5rem; background: #fff; }
#oi-accion-offline .item .resumen { font-size: .9375rem; font-weight: 600; margin-bottom: .25rem; }
#oi-accion-offline .item .meta { font-size: .8125rem; color: #4b5563; margin-bottom: .5rem; }
#oi-accion-offline .item .acciones { display: flex; gap: .5rem; flex-wrap: wrap; }
#oi-accion-offline .oculto { display: none !important; }
#oi-accion-offline a.volver { display: inline-block; margin-top: 1.25rem; color: #2369B5; font-size: .875rem; }
@media (prefers-color-scheme: dark) {#oi-accion-offline p.ayuda, #oi-accion-offline .item .meta, #oi-accion-offline .subtitulo, #oi-accion-offline .paso p { color: #CBD5E1; }
#oi-accion-offline input, #oi-accion-offline select, #oi-accion-offline textarea, #oi-accion-offline .plantas, #oi-accion-offline .item, #oi-accion-offline .seccion { background: #111C2E; border-color: #334155; color: #F8FAFC; }
#oi-accion-offline a.cancelar { color: #CBD5E1; border-color: #475569; }
#oi-accion-offline .paso .num { border-color: #5E9CE6; color: #8EBAEE; }
#oi-accion-offline button { background: #5E9CE6; color: #0B1220; }
#oi-accion-offline button:hover { background: #8EBAEE; }
#oi-accion-offline button.secundario { color: #8EBAEE; border-color: #5E9CE6; background: transparent; }
#oi-accion-offline button.secundario:hover { background: #16263c; }
#oi-accion-offline .cartel.aviso { background: #16263c; border-color: #5E9CE6; color: #DCE9FA; }
#oi-accion-offline .cartel.bien { background: #14301f; border-color: #48bb78; color: #C6F6D5; }
#oi-accion-offline .cartel.error { background: #3b1414; border-color: #fc8181; color: #FED7D7; }
#oi-accion-offline a.volver { color: #8EBAEE; }

        }
</style>

@include('pwa.offline-queue')

<div id="oi-accion-offline">

        <div id="sin-catalogo" class="cartel aviso oculto">
            Todavía no bajamos tus lugares y plantas a este celular. Abrí la app con conexión una vez (con eso alcanza) y volvé a intentar.
        </div>
        <div id="resumen-envio" class="cartel oculto" role="status" aria-live="polite"></div>

        <form id="form-accion" novalidate>
            <div class="seccion">
                <div class="paso">
                    <span class="num">01</span>
                    <div>
                        <h2>Datos básicos</h2>
                        <p>Seleccioná la fecha y las plantas a las que querés crear un registro</p>
                    </div>
                </div>

                <div class="campo">
                    <label for="fecha">Fecha</label>
                    <input type="date" id="fecha" required>
                </div>

                <div class="campo">
                    <label for="indoor">Lugar</label>
                    <select id="indoor" required></select>
                </div>

                <div class="campo">
                    <span class="etiqueta">Plantas</span>
                    <div id="plantas" class="plantas"></div>
                    <button type="button" id="todas" class="secundario chico" style="margin-top:.4rem">Seleccionar todas</button>
                </div>
            </div>

            <div class="seccion">
                <div class="paso">
                    <span class="num">02</span>
                    <div>
                        <h2>Tipo de acción</h2>
                        <p>Seleccioná el tipo de acción que vas a registrar en la planta</p>
                    </div>
                </div>

                <div class="campo">
                    <label for="tipo">Tipo de acción</label>
                    <select id="tipo" required></select>
                </div>
            </div>

            <div class="seccion" id="seccion-datos">
                <div class="paso">
                    <span class="num">03</span>
                    <div>
                        <h2>Datos de la acción</h2>
                        <p>Completá los campos del tipo de acción elegido</p>
                    </div>
                </div>

            <div id="campos-riego" class="oculto">
                <div class="campo">
                    <label for="riego-tipo">Tipo de riego</label>
                    <select id="riego-tipo"></select>
                </div>
                <div class="campo">
                    <label for="riego-valor" id="riego-valor-label">Litros</label>
                    <input type="number" id="riego-valor" min="0" step="0.1" inputmode="decimal">
                </div>
            </div>

            <div id="campos-poda" class="oculto">
                <div class="campo">
                    <span class="etiqueta">Tipo de poda</span>
                    <div id="poda-tipos" class="opciones"></div>
                </div>
            </div>

            <div id="campos-producto" class="oculto">
                <div class="campo">
                    <label for="prod-tipo">Tipo de producto</label>
                    <select id="prod-tipo"></select>
                </div>
                <div class="campo">
                    <label for="prod-recordatorio">Recordatorio adicional</label>
                    <select id="prod-recordatorio"></select>
                </div>
                <div class="campo">
                    <label for="prod-observacion">Observaciones</label>
                    <textarea id="prod-observacion"></textarea>
                </div>
                <div class="campo">
                    <label for="prod-comentarios">Comentarios</label>
                    <textarea id="prod-comentarios"></textarea>
                </div>
            </div>

            <div id="campos-trasplante" class="oculto">
                <div class="fila">
                    <div class="campo">
                        <label for="tras-maceta">Maceta nueva</label>
                        <select id="tras-maceta"></select>
                    </div>
                    <div class="campo">
                        <label for="tras-capacidad">Capacidad nueva</label>
                        <select id="tras-capacidad"></select>
                    </div>
                </div>
            </div>

            <div id="campos-observacion" class="oculto">
                <div class="campo">
                    <label for="obs-comentarios">Comentarios</label>
                    <textarea id="obs-comentarios"></textarea>
                </div>
                <p class="ayuda">Las fotos se adjuntan desde la app cuando vuelva la señal (sin conexión no se pueden subir).</p>
            </div>

            <div id="campos-muerte" class="oculto">
                <p class="ayuda">Se registra la muerte de las plantas elegidas. Esta acción no tiene más datos.</p>
            </div>

            <div id="campos-estado" class="oculto">
                <div class="campo">
                    <label for="estado-nuevo">Estado nuevo</label>
                    <select id="estado-nuevo"></select>
                </div>
            </div>
            </div>

            <div id="error-form" class="cartel error oculto" role="alert"></div>

            <div class="acciones">
                <button type="submit" id="guardar">Guardar</button>
                <button type="button" id="guardar-otro" class="secundario">Guardar y crear otro</button>
                <a class="cancelar" href="/tenant/actions">Cancelar</a>
            </div>
        </form>

        <h2 id="titulo-cola" class="oculto">Esperando conexión</h2>
        <div id="cola"></div>

        <h2 id="titulo-rechazadas" class="oculto">No se pudieron subir</h2>
        <div id="rechazadas"></div>
</div>

<script>
(function () {
    var Q = window.OiOfflineQueue;
    if (!Q) {
        return;
    }

    var $ = function (id) { return document.getElementById(id); };
    var catalogo = null;

    function el(tag, attrs, texto) {
        var n = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        }
        if (texto !== undefined && texto !== null) {
            n.textContent = texto;
        }
        return n;
    }

    function llenarSelect(select, opciones, valor, vacio) {
        select.innerHTML = '';
        if (vacio) {
            select.appendChild(el('option', { value: '' }, vacio));
        }
        opciones.forEach(function (op) {
            var o = el('option', null, op.texto);
            o.value = String(op.valor);
            select.appendChild(o);
        });
        if (valor !== undefined && valor !== null) {
            select.value = String(valor);
        }
    }

    function hoy() {
        var d = new Date();
        var mm = String(d.getMonth() + 1).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + mm + '-' + dd;
    }

    function dibujarCatalogo() {
        var guardado = Q.leerCatalogo();
        catalogo = guardado ? guardado.datos : null;
        var hay = !!(catalogo && catalogo.indoor && catalogo.indoor.length && catalogo.tipos);
        $('sin-catalogo').classList.toggle('oculto', hay);
        $('form-accion').classList.toggle('oculto', !hay);
        if (!hay) {
            return;
        }

        var reglas = catalogo.reglas || {};

        llenarSelect($('indoor'), catalogo.indoor.map(function (i) { return { valor: i.id, texto: i.name }; }), null, 'Elegí el lugar…');
        llenarSelect($('tipo'), Object.keys(catalogo.tipos).map(function (id) { return { valor: id, texto: catalogo.tipos[id] }; }), null, 'Elegí el tipo…');
        $('indoor').value = '';
        $('tipo').value = '';

        llenarSelect($('riego-tipo'), Object.keys(reglas.riegos || {}).map(function (k) { return { valor: k, texto: reglas.riegos[k] }; }));
        llenarSelect($('prod-tipo'), Object.keys(reglas.aplicaciones || {}).map(function (k) { return { valor: k, texto: reglas.aplicaciones[k] }; }));
        llenarSelect($('prod-recordatorio'), Object.keys(reglas.recordatorios || {}).filter(function (k) { return k !== '5s'; }).map(function (k) { return { valor: k, texto: reglas.recordatorios[k] }; }), 'none');
        llenarSelect($('tras-maceta'), (reglas.macetas || []).map(function (m) { return { valor: m, texto: m }; }));
        llenarSelect($('tras-capacidad'), (reglas.capacidades || []).map(function (c) { return { valor: c, texto: c + 'L' }; }));
        llenarSelect($('estado-nuevo'), (reglas.estados || []).map(function (e) { return { valor: e, texto: e }; }));

        var podas = $('poda-tipos');
        podas.innerHTML = '';
        Object.keys(reglas.podas || {}).forEach(function (k) {
            var l = el('label', { 'class': 'opcion' });
            var c = el('input', { type: 'checkbox', value: k });
            l.appendChild(c);
            l.appendChild(document.createTextNode(reglas.podas[k]));
            podas.appendChild(l);
        });

        dibujarPlantas();
        dibujarCamposPorTipo();
    }

    function dibujarPlantas() {
        var cont = $('plantas');
        cont.innerHTML = '';
        var id = $('indoor').value;
        var lista = (catalogo && catalogo.plantas && catalogo.plantas[id]) || [];
        if (!id) {
            cont.appendChild(el('p', { 'class': 'ayuda', style: 'padding:.4rem;margin:0' }, 'Elegí primero el lugar.'));
            return;
        }
        if (!lista.length) {
            cont.appendChild(el('p', { 'class': 'ayuda', style: 'padding:.4rem;margin:0' }, 'No hay plantas vivas en este lugar.'));
            return;
        }
        lista.forEach(function (p) {
            var l = el('label', { 'class': 'planta' });
            var c = el('input', { type: 'checkbox', value: String(p.id) });
            l.appendChild(c);
            l.appendChild(document.createTextNode(p.name));
            cont.appendChild(l);
        });
    }

    function dibujarCamposPorTipo() {
        var t = $('tipo').value;
        ['riego', 'poda', 'producto', 'trasplante', 'observacion', 'muerte', 'estado'].forEach(function (k) {
            $('campos-' + k).classList.toggle('oculto', String(t) !== String({ riego: 1, poda: 2, producto: 3, trasplante: 4, observacion: 5, muerte: 6, estado: 7 }[k]));
        });
        $('riego-valor-label').textContent = $('riego-tipo').value === 'timer' ? 'Minutos' : 'Litros';
        $('seccion-datos').classList.toggle('oculto', !t);
    }

    function plantasElegidas() {
        return Array.prototype.slice.call($('plantas').querySelectorAll('input:checked')).map(function (c) { return c.value; });
    }

    function limpiarError() {
        $('error-form').classList.add('oculto');
        $('error-form').textContent = '';
    }

    function mostrarError(texto) {
        $('error-form').textContent = texto;
        $('error-form').classList.remove('oculto');
        $('error-form').scrollIntoView({ block: 'center', behavior: 'smooth' });
    }

    function armarDatos() {
        var plantas = plantasElegidas();
        var tipo = $('tipo').value;
        var indoor = $('indoor').value;

        if (!indoor) { return { error: 'Elegí el lugar.' }; }
        if (!plantas.length) { return { error: 'Elegí al menos una planta.' }; }
        if (!tipo) { return { error: 'Elegí el tipo de acción.' }; }
        if (!$('fecha').value) { return { error: 'Poné la fecha.' }; }

        var data = {};
        if (String(tipo) === '1') {
            var modo = $('riego-tipo').value;
            var valor = parseFloat($('riego-valor').value);
            if (!modo) { return { error: 'Elegí el tipo de riego.' }; }
            if (!(valor > 0)) { return { error: modo === 'liters' ? 'Poné los litros (mayor a 0).' : 'Poné los minutos del timer (mayor a 0).' }; }
            data.irrigation = modo === 'liters' ? { irrigation_type: 'liters', liters: valor } : { irrigation_type: 'timer', timer: valor };
        } else if (String(tipo) === '2') {
            var podas = Array.prototype.slice.call($('poda-tipos').querySelectorAll('input:checked')).map(function (c) { return c.value; });
            data.pruning = { pruning_type: podas };
        } else if (String(tipo) === '3') {
            if (!$('prod-tipo').value) { return { error: 'Elegí el tipo de producto.' }; }
            data.product_application = {
                application_type: $('prod-tipo').value,
                reminder_time: $('prod-recordatorio').value || 'none',
                observation: $('prod-observacion').value || '',
                comments: $('prod-comentarios').value || '',
            };
        } else if (String(tipo) === '4') {
            if (!$('tras-maceta').value) { return { error: 'Elegí la maceta nueva.' }; }
            if (!$('tras-capacidad').value) { return { error: 'Elegí la capacidad nueva.' }; }
            data.transplant = { new_flowerpot: $('tras-maceta').value, new_capacity: $('tras-capacidad').value };
        } else if (String(tipo) === '5') {
            data.observation = { comments: $('obs-comentarios').value || '' };
        } else if (String(tipo) === '7') {
            if (!$('estado-nuevo').value) { return { error: 'Elegí el estado nuevo.' }; }
            data.change_state = { state: $('estado-nuevo').value };
        }

        return {
            datos: {
                action_date: $('fecha').value,
                indoor_id: indoor,
                action_type_id: tipo,
                plants: plantas,
                data: data,
            },
            resumen: resumen(),
        };
    }

    function resumen() {
        var indoor = catalogo.indoor.filter(function (i) { return String(i.id) === $('indoor').value; })[0];
        var plantas = plantasElegidas().length;
        var tipo = catalogo.tipos[$('tipo').value] || 'Acción';
        var fecha = $('fecha').value || '';
        var partes = [fecha, tipo, indoor ? indoor.name : '', plantas + (plantas === 1 ? ' planta' : ' plantas')];
        return partes.filter(function (x) { return x; }).join(' · ');
    }

    function dibujarCola() {
        var cola = Q.leerCola();
        var cont = $('cola');
        cont.innerHTML = '';
        $('titulo-cola').classList.toggle('oculto', !cola.length);
        cola.forEach(function (item) {
            var caja = el('div', { 'class': 'item' });
            caja.appendChild(el('div', { 'class': 'resumen' }, item.resumen || 'Acción'));
            caja.appendChild(el('div', { 'class': 'meta' }, 'Guardada en el celular — se sube sola cuando vuelva la señal' + ((item.intentos || 0) > 0 ? ' (intentos: ' + item.intentos + ')' : '')));
            var acciones = el('div', { 'class': 'acciones' });
            var enviar = el('button', { type: 'button', 'class': 'chico' }, navigator.onLine ? 'Enviar ahora' : 'Enviar cuando haya señal');
            enviar.disabled = !navigator.onLine;
            enviar.addEventListener('click', function () { Q.enviar(); });
            var quitar = el('button', { type: 'button', 'class': 'chico secundario' }, 'Quitar');
            quitar.addEventListener('click', function () { Q.quitarDeCola(item.id); dibujarCola(); });
            acciones.appendChild(enviar);
            acciones.appendChild(quitar);
            caja.appendChild(acciones);
            cont.appendChild(caja);
        });
    }

    function dibujarRechazadas() {
        var lista = Q.leerRechazadas();
        var cont = $('rechazadas');
        cont.innerHTML = '';
        $('titulo-rechazadas').classList.toggle('oculto', !lista.length);
        lista.forEach(function (item) {
            var caja = el('div', { 'class': 'item' });
            caja.appendChild(el('div', { 'class': 'resumen' }, item.resumen || 'Acción'));
            caja.appendChild(el('div', { 'class': 'meta' }, item.motivo || 'El servidor la rechazó'));
            var acciones = el('div', { 'class': 'acciones' });
            var borrar = el('button', { type: 'button', 'class': 'chico secundario' }, 'Descartar');
            borrar.addEventListener('click', function () {
                var nueva = Q.leerRechazadas().filter(function (x) { return x.id !== item.id; });
                try { localStorage.setItem('oi_acciones_rechazadas', JSON.stringify(nueva)); } catch (e) {}
                dibujarRechazadas();
            });
            acciones.appendChild(borrar);
            caja.appendChild(acciones);
            cont.appendChild(caja);
        });
    }

    function cartel(texto, tipo) {
        var c = $('resumen-envio');
        if (!texto) {
            c.classList.add('oculto');
            return;
        }
        c.className = 'cartel ' + (tipo || 'aviso');
        c.textContent = texto;
    }

    $('fecha').value = hoy();
    $('indoor').addEventListener('change', function () { dibujarPlantas(); });
    $('tipo').addEventListener('change', dibujarCamposPorTipo);
    $('riego-tipo').addEventListener('change', dibujarCamposPorTipo);
    $('todas').addEventListener('click', function () {
        var cajas = Array.prototype.slice.call($('plantas').querySelectorAll('input'));
        var marcar = cajas.some(function (c) { return !c.checked; });
        cajas.forEach(function (c) { c.checked = marcar; });
    });

    function limpiarFormulario() {
        $('form-accion').reset();
        $('fecha').value = hoy();
        $('indoor').value = '';
        $('tipo').value = '';
        $('prod-recordatorio').value = 'none';
        dibujarPlantas();
        dibujarCamposPorTipo();
    }

    function guardar(seguirCargando) {
        limpiarError();
        if (!catalogo) {
            return;
        }
        var armado = armarDatos();
        if (armado.error) {
            mostrarError(armado.error);
            return;
        }
        Q.encolar(armado.datos, armado.resumen);
        cartel(navigator.onLine
            ? 'Guardada. Se está enviando al servidor…'
            : 'Guardada en el celular. Se sube sola cuando vuelva la señal.', 'aviso');
        if (!seguirCargando) {
            limpiarFormulario();
        }
        dibujarCola();
        Q.enviar();
    }

    $('form-accion').addEventListener('submit', function (ev) {
        ev.preventDefault();
        guardar(false);
    });

    $('guardar-otro').addEventListener('click', function () {
        guardar(true);
    });

    window.addEventListener('oi-offline-catalogo', dibujarCatalogo);
    window.addEventListener('oi-offline-cola', dibujarCola);
    window.addEventListener('oi-offline-enviada', function (ev) {
        var d = ev.detail || {};
        if (d.enviadas) {
            cartel('Se subieron ' + d.enviadas + ' acción' + (d.enviadas === 1 ? '' : 'es') + ' al servidor.', 'bien');
        } else if (d.rechazadas) {
            cartel('No se pudo subir ' + d.rechazadas + ' acción' + (d.rechazadas === 1 ? '' : 'es') + ': ' + (d.mensajes || []).join(' / '), 'error');
        }
        dibujarCola();
        dibujarRechazadas();
    });
    window.addEventListener('online', function () { dibujarCola(); });
    window.addEventListener('offline', function () { dibujarCola(); });

    dibujarCatalogo();
    dibujarCola();
    dibujarRechazadas();

    // En el celular el menú del panel arranca abierto (Filament lo persiste así): sin esto
    // taparía el formulario. Se cierra solo en pantallas chicas; se abre con la hamburguesa.
    window.addEventListener('load', function () {
        try {
            if (window.innerWidth < 1024 && window.Alpine && window.Alpine.store && document.querySelector('.fi-sidebar')) {
                window.Alpine.store('sidebar').isOpen = false;
            }
        } catch (e) {}
    });
})();
</script>

