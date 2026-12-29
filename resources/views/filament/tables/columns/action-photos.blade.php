@php
    $record = $getRecord();
    $data = is_string($record->data) ? json_decode($record->data, true) : $record->data;
    $imageData = $data['observation']['image'] ?? null;
    $paths = $imageData === null ? [] : (is_array($imageData) ? $imageData : [$imageData]);
    $fotos = [];
    foreach ($paths as $p) {
        // Ruta relativa (/storage/...) y no Storage::url(): el disk public arma la URL con
        // APP_URL, y en QA (APP_URL = http://localhost:8090) el panel abierto por el túnel
        // quedaba con fotos apuntando a localhost — Chrome en el celular lo frena con el
        // aviso de «dispositivos cercanos» y las fotos no cargaban.
        if ($p && \Illuminate\Support\Facades\Storage::disk('public')->exists($p)) {
            $fotos[] = '/storage/' . ltrim($p, '/');
        }
    }
@endphp
@if (count($fotos))
    <div class="flex items-center gap-1.5 flex-wrap">
        @foreach (array_slice($fotos, 0, 4) as $url)
            <a href="{{ $url }}" target="_blank" title="Ver foto">
                <img
                    src="{{ $url }}"
                    loading="lazy"
                    alt="Foto de la observación"
                    class="h-10 w-10 rounded-md object-cover ring-1 ring-gray-200 dark:ring-white/10 hover:opacity-80 transition"
                />
            </a>
        @endforeach
        @if (count($fotos) > 4)
            <span class="text-xs text-gray-400 dark:text-gray-500">+{{ count($fotos) - 4 }}</span>
        @endif
    </div>
@endif
