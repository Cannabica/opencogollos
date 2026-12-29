<x-filament::page>
    <div class="dashboard-container">

        @php
            $spaces = $this->getSpaces();
            $resumen = $this->getWorkSummary($spaces);
        @endphp

        {{-- Cabecera: estado de la plataforma + lo que pide atención hoy + controles --}}
        <div class="carta carta--resumen">
            <div class="aviso-plataforma">
                <x-icon name="heroicon-o-exclamation-triangle" class="w-6 h-6 flex-shrink-0" />
                <p>
                    <span class="font-bold">¡Plataforma en desarrollo!</span>
                    Esta es una versión <span class="font-bold">alfa</span> y puede presentar inestabilidades.
                    @if (filled(config('platform.community.feedback_url')))
                        Si encontras algún error,
                        <a href="{{ config('platform.community.feedback_url') }}" target="_blank" class="underline">mandalo acá</a>.
                    @endif
                </p>
            </div>

            <div class="resumen-cuerpo">
                <div class="metricas">
                    <div class="metrica">
                        <strong>{{ $resumen['espacios'] }}</strong>
                        <span>{{ $resumen['espacios'] === 1 ? 'lugar' : 'lugares' }}</span>
                    </div>
                    <div class="metrica">
                        <strong>{{ $resumen['plantas'] }}</strong>
                        <span>{{ \Illuminate\Support\Str::plural('planta', $resumen['plantas']) }}</span>
                    </div>

                    @if ($resumen['plantas_sin_riego'] > 0)
                        <div class="metrica metrica--alerta">
                            <strong>{{ $resumen['plantas_sin_riego'] }}</strong>
                            <span>{{ $resumen['plantas_sin_riego'] === 1 ? 'planta sin riego' : 'plantas sin riego' }}</span>
                        </div>
                    @endif

                    @if ($resumen['espacios_atrasados'] > 0)
                        <div class="metrica metrica--alerta">
                            <strong>{{ $resumen['espacios_atrasados'] }}</strong>
                            <span>{{ $resumen['espacios_atrasados'] === 1 ? 'lugar atrasado' : 'lugares atrasados' }}</span>
                        </div>
                    @endif
                </div>

                <div class="controles">
                    @if ($this->getTotalIndoors() <= 1)
                        {{-- Con un solo lugar no hay nada que elegir: se muestra el nombre --}}
                        <div class="filtro-estatico">
                            <span>Lugar</span>
                            <strong>{{ $spaces[0]['indoor']->name ?? '—' }}</strong>
                        </div>
                    @else
                        <div class="filtro-lugar">
                            {{ $this->filtersForm }}
                        </div>
                    @endif

                    <a href="{{ \App\Filament\Tenant\Resources\ActionsResource::getUrl('create') }}"
                        class="boton-principal">
                        <x-icon name="heroicon-o-plus" class="w-4 h-4" />
                        Registrar acción
                    </a>
                </div>
            </div>

            {{-- Invitación a la comunidad/marca: sólo si la instalación la configuró --}}
            @php
                $siteUrl = config('platform.site_url');
                $discordUrl = config('platform.community.discord_url');
                $brandName = config('platform.brand_name') ?: (filled($siteUrl) ? parse_url($siteUrl, PHP_URL_HOST) : null);
            @endphp

            @if (filled($siteUrl) || filled($discordUrl))
                <p class="nota-comunidad">
                    Este es un proyecto comunitario
                    @if (filled($discordUrl))
                        · te invito a sumarte al servidor de Discord
                    @endif
                    @if (filled($siteUrl))
                        · <a href="{{ $siteUrl }}" class="underline">{{ $brandName }}</a>
                    @endif
                </p>
            @endif
        </div>

        {{-- PWA instalable: la tarjeta se oculta sola si la app ya está instalada o si la cerraron --}}
        @include('filament.tenant.pages.partials.install-card')
        @include('filament.tenant.pages.partials.push-toggle')

        {{-- Primeros pasos: guía corta y descartable (se recuerda si la cerraste) --}}
        <div class="primeros-pasos" x-data="{
                abierto: localStorage.getItem('oi_primeros_pasos') !== 'cerrado',
                cerrar() { this.abierto = false; localStorage.setItem('oi_primeros_pasos', 'cerrado'); },
                abrir() { this.abierto = true; localStorage.setItem('oi_primeros_pasos', 'abierto'); },
            }">
            <div class="carta primeros-pasos-caja" x-show="abierto" x-cloak>
                <div class="primeros-pasos-cabeza">
                    <h3>Primeros pasos</h3>
                    <button type="button" @click="cerrar()" title="Ocultar los primeros pasos">
                        <x-icon name="heroicon-o-x-mark" class="w-5 h-5" />
                    </button>
                </div>

                <div class="primeros-pasos-tira">
                    <a href="/tenant/tutorials/telegram-bot" class="paso">
                        <img src="/images/tutorials/telegram-bot.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Configurar el bot de Telegram</h4>
                            <p>Recibí avisos y alertas en el celular.</p>
                        </div>
                    </a>
                    <a href="/tenant/indoors/create" class="paso">
                        <img src="/images/tutorial01.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Configurar tu lugar</h4>
                            <p>Dimensiones, luces y ventilación.</p>
                        </div>
                    </a>
                    <a href="/tenant/seeds" class="paso">
                        <img src="/images/tutorial02.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Revisá las semillas</h4>
                            <p>Listado precargado, por tipo y CBD/THC.</p>
                        </div>
                    </a>
                    <a href="/tenant/seeds/create" class="paso">
                        <img src="/images/tutorial03.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Cargar tus semillas</h4>
                            <p>Tipo, floración y proporciones.</p>
                        </div>
                    </a>
                    <a href="/tenant/plants/create" class="paso">
                        <img src="/images/tutorial04.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Registrar tus plantas</h4>
                            <p>Fechas, macetas y sustratos.</p>
                        </div>
                    </a>
                    <a href="/tenant/actions/create" class="paso">
                        <img src="/images/tutorial05.webp" alt="" loading="lazy" width="640" height="640" decoding="async">
                        <div>
                            <h4>Primer cuidado</h4>
                            <p>Riegos, podas y aplicaciones.</p>
                        </div>
                    </a>
                    {{-- PWA: cómo dejarla instalada en el celular. Es una tarjeta más de la
                         tira: la miniatura es la ilustración procedural (SVG inline, sin
                         archivo), la misma familia que la portada del tutorial. --}}
                    <a href="/tenant/tutorials/instalar-app" class="paso">
                        <span class="paso-ilustracion">{!! \App\Support\Pwa\TutorialCover::icon('instalar-app') !!}</span>
                        <div>
                            <h4>{{ __('How to install the app') }}</h4>
                            <p>Un ícono en la pantalla del celular.</p>
                        </div>
                    </a>
                </div>
            </div>

            <button type="button" class="primeros-pasos-abrir" x-show="!abierto" x-cloak @click="abrir()">
                <x-icon name="heroicon-o-academic-cap" class="w-4 h-4" />
                Ver los primeros pasos
            </button>
        </div>

        @if ($spaces === [])
            <div class="carta carta--vacia">
                <x-icon name="heroicon-o-home-modern" class="w-12 h-12" />
                <h3>Todavía no cargaste ningún lugar</h3>
                <p>El lugar donde crecen tus plantas puede ser una carpa, una habitación o el patio.</p>
                <a href="/tenant/indoors/create" class="boton-principal">Crear mi primer lugar</a>
            </div>
        @else
            <div class="grilla-lugares"
                x-data="{
                    acomodar() {
                        const cont = this.$el;
                        const bloques = [...cont.children].filter(b => b.classList.contains('bloque-lugar'));
                        if (!bloques.length) return;
                        const gap = 24;
                        const ancho = cont.clientWidth;
                        if (!ancho) return;

                        // 1 a 3 columnas de al menos ~21rem, y nunca más columnas que bloques
                        // (con un solo lugar, el bloque usa todo el ancho disponible)
                        const cols = Math.max(1, Math.min(3, bloques.length, Math.floor((ancho + gap) / (336 + gap))));
                        const colW = (ancho - gap * (cols - 1)) / cols;

                        // primer paso: ancho final a todos y medir la altura real con ese ancho
                        cont.style.height = 'auto';
                        bloques.forEach(b => {
                            b.style.position = 'relative';
                            b.style.left = '0';
                            b.style.top = '0';
                            b.style.width = colW + 'px';
                        });
                        const alturas = bloques.map(b => b.offsetHeight);

                        // segundo paso: cada bloque a la columna más corta (masonry)
                        const alturaCol = new Array(cols).fill(0);
                        bloques.forEach((b, k) => {
                            let i = 0;
                            for (let j = 1; j < cols; j++) {
                                if (alturaCol[j] < alturaCol[i]) i = j;
                            }
                            b.style.position = 'absolute';
                            b.style.left = (i * (colW + gap)) + 'px';
                            b.style.top = alturaCol[i] + 'px';
                            alturaCol[i] += alturas[k] + gap;
                        });

                        cont.style.position = 'relative';
                        cont.style.height = (Math.max(...alturaCol) - gap) + 'px';
                    },
                    init() {
                        this.acomodar();
                        this.$nextTick(() => this.acomodar());
                        if (window.ResizeObserver) {
                            const ro = new ResizeObserver(() => this.acomodar());
                            [...this.$el.children].forEach(b => ro.observe(b));
                            this.$el._ro = ro;
                        }
                        window.addEventListener('resize', () => this.acomodar());
                        document.addEventListener('livewire:navigated', () => this.acomodar());
                    },
                }"
                x-init="init()">
                @foreach ($spaces as $space)
                    @include('filament.tenant.pages.partials.space-block', ['space' => $space])
                @endforeach
            </div>
        @endif

        {{-- Acción rápida: repetir el último riego --}}
        @php
            $lastIrrigation = \App\Models\Action::where('tenant_id', auth()->user()->tenant_id)
                ->where('action_type_id', 1)
                ->latest()
                ->first();
        @endphp

        @if ($lastIrrigation)
            <a href="{{ \App\Filament\Tenant\Resources\ActionsResource::getUrl('create', [
                'indoor_id' => $lastIrrigation->indoor_id,
                'action_type_id' => 1,
                'irrigation_type' => $lastIrrigation->data['irrigation']['irrigation_type'] ?? '',
                'irrigation_value' => isset($lastIrrigation->data['irrigation']['irrigation_type'])
                    ? ($lastIrrigation->data['irrigation']['irrigation_type'] === 'liters'
                        ? ($lastIrrigation->data['irrigation']['liters'] ?? '')
                        : ($lastIrrigation->data['irrigation']['timer'] ?? ''))
                    : '',
                'selected_plants' => json_encode($lastIrrigation->plants->pluck('id')->toArray()),
            ]) }}"
                class="floating-button">
                <x-icon name="heroicon-o-beaker" class="w-6 h-6" />
                <span class="font-medium">Repetir último riego</span>
            </a>
        @endif
    </div>
</x-filament::page>
