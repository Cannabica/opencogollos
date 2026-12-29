{{-- En el celular, el menú lateral abierto no trae botón para cerrarlo (el de Filament es
     sólo de escritorio): sin esto, una vez abierto quedaba tapando la pantalla y no se
     podía volver al contenido. Sólo se muestra debajo de lg; en escritorio no cambia nada.
     Estilos inline a propósito: la hoja del panel no compila clases nuestras. --}}
<button
    type="button"
    aria-label="Cerrar menú"
    x-on:click="$store.sidebar.close()"
    style="min-height:44px;display:inline-flex;align-items:center;gap:.5rem;margin-bottom:.75rem;padding:0 .75rem;border:1px solid #d1d5db;border-radius:.5rem;background:#fff;color:#374151;font-size:.875rem;font-weight:600;cursor:pointer"
    class="lg:hidden"
>
    <span aria-hidden="true" style="font-size:1rem;line-height:1">✕</span> Cerrar menú
</button>
