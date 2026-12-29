<x-filament-panels::page>
    <div class="max-w-4xl mx-auto space-y-6">

        {{-- Hero: imagen propia del tutorial o portada procedural (SVG por slug) --}}
        @if($image || $svg)
            {{-- La portada procedural es 320×180 (16:9): el hero toma esa proporción para que
                 llene todo el ancho sin marco; la imagen propia sí va a 2:1 con object-cover. --}}
            <div class="w-full rounded-xl overflow-hidden shadow-sm relative group" style="aspect-ratio: {{ $image ? '2/1' : '16/9' }};">
                @if($image)
                    <img src="{{ $image }}" alt="{{ $this->getTitle() }}"
                        class="w-full h-full object-cover transition-transform duration-500 group-hover:scale-105">
                @else
                    <div class="w-full h-full [&>svg]:w-full [&>svg]:h-full [&>svg]:block">{!! $svg !!}</div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-black/60 to-transparent flex items-end">
                    <h1 class="text-3xl md:text-4xl font-bold text-white p-6 drop-shadow-md">
                        {{ $this->getTitle() }}
                    </h1>
                </div>
            </div>
        @endif

        {{-- Content --}}
        <div
            class="prose prose-lg dark:prose-invert max-w-none bg-white dark:bg-gray-900 p-6 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800">
            {!! $content !!}
        </div>
    </div>
</x-filament-panels::page>