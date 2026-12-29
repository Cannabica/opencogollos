<?php

namespace App\Filament\Tenant\Resources;

use App\Filament\Tenant\Resources\IndoorResource\Pages;
use App\Filament\Tenant\Resources\IndoorResource\RelationManagers;
use App\Models\Indoor;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Fieldset;
use Filament\Tables\Columns\TextColumn;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use App\Support\WeatherText;
use App\Services\Weather\WeatherService;
use Filament\Infolists\Components\Section as InfoSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;

class IndoorResource extends Resource
{
    protected static ?string $model = Indoor::class;

    protected static ?string $navigationIcon = 'heroicon-o-home';
    protected static ?int $navigationSort = 4;
    protected static ?string $navigationGroup = 'Plantas';

    /** Los títulos salen tal cual la etiqueta ("Lugares de cultivo"), sin Title Case. */
    protected static bool $hasTitleCaseModelLabel = false;


    public static function getPluralLabel(): string
    {
        return __('Lugares de cultivo');
    }
    public static function getLabel(): string
    {
        return __('Lugar de cultivo');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required(),

                Select::make('type')
                    ->label(__('Tipo de espacio'))
                    ->options(Indoor::TYPES)
                    ->default('indoor')
                    ->required()
                    ->live(),

                TextInput::make('postal_code')
                    ->label(__('Código postal'))
                    ->placeholder('Ej: 1425')
                    ->hint(__('Se usa para el clima de la zona'))
                    ->maxLength(12)
                    ->visible(fn (Forms\Get $get): bool => $get('type') !== null && $get('type') !== 'indoor')
                    ->required(fn (Forms\Get $get): bool => $get('type') !== null && $get('type') !== 'indoor'),

                Select::make('sun_exposure')
                    ->label(__('Exposición solar'))
                    ->options(Indoor::SUN_EXPOSURES)
                    ->hint(__('Cuánto sol directo recibe el lugar'))
                    ->visible(fn (Forms\Get $get): bool => $get('type') !== null && $get('type') !== 'indoor'),

                Select::make('crop_plan_id')
                    ->label(__('Crop Plan'))
                    ->relationship(
                        'cropPlan',
                        'name',
                        fn(Builder $query) => $query->where(function ($query) {
                            $query->where('tenant_id', auth()->user()->tenant_id)
                                ->orWhereNull('tenant_id');
                        })
                    )
                    ->preload()
                    ->searchable()
                    ->createOptionForm([
                        TextInput::make('name')
                            ->label(__('Name'))
                            ->required(),
                    ])
                    ->required(),


                Fieldset::make(__('Dimensions'))
                    ->schema([

                        TextInput::make('large')
                            ->label(__('Large'))
                            ->suffix('cm')
                            ->numeric()
                            ->required(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor'),

                        TextInput::make('width')
                            ->label(__('Width'))
                            ->numeric()
                            ->suffix('cm')
                            ->required(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor'),

                        TextInput::make('height')
                            ->label(__('Height'))
                            ->numeric()
                            ->suffix('cm')
                            ->required(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor'),

                    ])
                    ->columns(3),

                Hidden::make('tenant_id')
                    ->default(fn() => auth()->user()->tenant_id),

                Section::make(__('light_and_ventilation'))
                    ->description(__('light_and_ventilation_description'))
                    ->visible(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor')
                    ->columns([
                        'sm' => 2,
                        'xl' => 4,
                    ])
                    ->schema(
                        [
                            Repeater::make(name: 'lamps')
                                ->label(__('Lamps'))
                                ->cloneable()
                                ->schema([

                                    TextInput::make('power')
                                        ->label(__('Power'))
                                        ->numeric()
                                        ->suffix('W')
                                        ->columnSpan(1)
                                        ->required(),

                                    Select::make('technology')
                                        ->label(__('Technology'))
                                        ->options([
                                            'led' => 'Led',
                                            'sodio' => 'Sodio',
                                        ])
                                        ->columnSpan(1)
                                        ->required(),

                                    TextInput::make('coverage_area')
                                        ->label(__('Coverage area'))
                                        ->suffix('m2')
                                        ->columnSpan(1)
                                        ->numeric(),

                                    Textarea::make('observations')
                                        ->label(label: __('Observaciones'))
                                        ->placeholder(__('lamp_observations_placeholder'))
                                        ->columnSpanFull(),
                                ])
                                ->minItems(count: 1)
                                ->columns(3)
                                ->columnSpan(2),

                            Repeater::make('fans')
                                ->label(__(key: 'Fans'))
                                ->schema([

                                    TextInput::make('inches')
                                        ->label(__('Inches'))
                                        ->numeric()
                                        ->required(),

                                ])
                                ->cloneable()
                                ->columnSpan(2),
                        ]
                    ),

                Section::make(__('Additional equipment'))
                    ->description('')
                    ->visible(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor')
                    ->schema([

                        Checkbox::make('hygometer')
                            ->label(__('Tengo higrómetro para medir temperatura y humedad')),

                        Checkbox::make('humidifier')
                            ->label(__('Tengo algún humidificador')),

                    ]),

                Hidden::make('tenant_id')
                    ->default(fn() => auth()->user()->tenant_id),

                Section::make(__('Automatic irrigation equipment'))
                    ->description('')
                    ->visible(fn (Forms\Get $get): bool => ($get('type') ?? 'indoor') === 'indoor')
                    ->schema([
                        TextInput::make('peak_quantity')
                            ->label(__('Peak Quantity'))
                            ->numeric(),

                        TextInput::make('scheduled_time')
                            ->label(__('Scheduled Time'))
                            ->numeric(),

                        TextInput::make('times_a_day')
                            ->label(__('Times a day'))
                            ->numeric(),

                        CheckboxList::make('scheduled_days')
                            ->label(__('Scheduled days'))
                            ->options([
                                'lunes' => 'Lunes',
                                'martes' => 'Martes',
                                'miércoles' => 'Miércoles',
                                'jueves' => 'Jueves',
                                'viernes' => 'Viernes',
                                'sábado' => 'Sábado',
                                'domingo' => 'Domingo',
                            ])
                            ->columns(3),

                    ]),


            ]);
    }
    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                InfoSection::make(__('Resumen'))
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('Name'))
                            ->weight('bold')
                            ->size(TextEntry\TextEntrySize::Large)
                            ->columnSpanFull(),

                        TextEntry::make('type')
                            ->label(__('Tipo de espacio'))
                            ->badge()
                            ->formatStateUsing(fn (?Indoor $record): string => $record?->typeLabel() ?? __('Interior'))
                            ->color(fn (?Indoor $record): string => self::colorTipo($record?->type)),

                        TextEntry::make('sun_exposure')
                            ->label(__('Exposición solar'))
                            ->icon('heroicon-o-sun')
                            ->state(fn (?Indoor $record): string => $record?->sunExposureLabel() ?? '—')
                            ->visible(fn (?Indoor $record): bool => $record?->isOutdoor() ?? false),

                        TextEntry::make('postal_code')
                            ->label(__('Código postal'))
                            ->icon('heroicon-o-map-pin')
                            ->state(fn (?Indoor $record): string => $record?->postal_code ? 'CP '.$record->postal_code : '—')
                            ->visible(fn (?Indoor $record): bool => $record?->isOutdoor() ?? false),

                        TextEntry::make('cropPlan.name')
                            ->label(__('Active Plan'))
                            ->badge()
                            ->color('primary')
                            ->default(__('Sin plan de cultivo')),

                        TextEntry::make('plants_count')
                            ->label(__('Plants in Indoor'))
                            ->icon('heroicon-o-archive-box-arrow-down')
                            ->state(fn (?Indoor $record): string => self::textoPlantas($record?->plants()->count())),

                        TextEntry::make('specifications')
                            ->label(__('Technical Specifications'))
                            ->icon('heroicon-o-cube')
                            ->state(fn (?Indoor $record): string => self::textoMedidas($record))
                            ->visible(fn (?Indoor $record): bool => self::tieneMedidas($record)),
                    ]),

                InfoSection::make(__('Clima'))
                    ->visible(fn (?Indoor $record): bool => $record !== null && ! empty($record->postal_code))
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('clima_ahora')
                            ->label(__('Clima ahora'))
                            ->icon('heroicon-o-cloud')
                            ->state(function (?Indoor $record): string {
                                $clima = self::climaDe($record);
                                if ($clima === null) {
                                    return __('No pudimos obtener el clima para este código postal.');
                                }

                                $lugar = ($clima['place'] ?? '') !== '' ? $clima['place'] : 'CP '.$record->postal_code;

                                return $lugar.' · '.WeatherText::nowLine($clima);
                            }),

                        TextEntry::make('clima_sol')
                            ->label(__('Sol y horas de luz'))
                            ->icon('heroicon-o-sun')
                            ->state(function (?Indoor $record): string {
                                $clima = self::climaDe($record);
                                if ($clima === null) {
                                    return '—';
                                }

                                $linea = WeatherText::sunLine($clima);
                                if ($record?->isOutdoor() && $record->sunExposureLabel() !== null) {
                                    $linea .= ' · Exposición: '.$record->sunExposureLabel();
                                }

                                return $linea;
                            })
                            ->visible(fn (?Indoor $record): bool => self::climaDe($record) !== null),

                        TextEntry::make('clima_alertas')
                            ->label(__('Alertas'))
                            ->icon('heroicon-o-exclamation-triangle')
                            ->state(function (?Indoor $record): array|string {
                                $clima = self::climaDe($record);
                                if ($clima === null) {
                                    return '—';
                                }

                                $lineas = WeatherText::alertLines($clima);

                                return $lineas === [] ? __('Sin alertas para los próximos días') : $lineas;
                            })
                            ->listWithLineBreaks()
                            ->visible(fn (?Indoor $record): bool => self::climaDe($record) !== null)
                            ->columnSpanFull(),

                        TextEntry::make('clima_dias')
                            ->label(__('Próximos días'))
                            ->icon('heroicon-o-calendar-days')
                            ->state(fn (?Indoor $record): array => ($clima = self::climaDe($record)) !== null ? WeatherText::daysLines($clima) : [])
                            ->listWithLineBreaks()
                            ->visible(fn (?Indoor $record): bool => self::climaDe($record) !== null)
                            ->columnSpanFull(),
                    ]),

                InfoSection::make(__('Equipamiento'))
                    ->visible(fn (?Indoor $record): bool => ! ($record?->isOutdoor() ?? false))
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('lighting_system')
                            ->label(__('Lighting System'))
                            ->icon('heroicon-o-sun')
                            ->state(fn (?Indoor $record): string => self::textoIluminacion($record)),

                        TextEntry::make('ventilation_system')
                            ->label(__('Ventilation System'))
                            ->icon('heroicon-o-arrow-path')
                            ->state(fn (?Indoor $record): string => self::textoVentilacion($record)),

                        TextEntry::make('monitoring_systems')
                            ->label(__('Control Systems'))
                            ->icon('heroicon-o-chart-bar-square')
                            ->state(fn (?Indoor $record): string => self::textoMonitoreo($record)),

                        TextEntry::make('irrigation')
                            ->label(__('Riego automático'))
                            ->icon('heroicon-o-beaker')
                            ->state(fn (?Indoor $record): string => self::textoRiego($record)),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->icon('heroicon-o-plus')
                    ->button()
                    ->size('sm'),
            ])
            ->contentGrid([
                'default' => 1,
                'sm' => 1,
                'md' => 2,
                'lg' => 2,
            ])
            ->columns([
                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\Layout\Panel::make([
                        // Información básica
                        TextColumn::make('name')
                            ->label(__('Name'))
                            ->icon('heroicon-o-building-office-2')
                            ->size(TextColumn\TextColumnSize::Large)
                            ->weight('bold')
                            ->searchable()
                            ->sortable()
                            ->alignCenter()
                            ->extraAttributes(['class' => 'py-3 text-primary-600']),

                        Tables\Columns\Layout\Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextColumn::make('type')
                                    ->label(__('Tipo de espacio'))
                                    ->icon('heroicon-o-map-pin')
                                    ->formatStateUsing(fn ($state, ?Indoor $record): string => $record?->typeLabel() ?? __('Interior'))
                                    ->badge()
                                    ->color(fn (?Indoor $record): string => match ($record?->type) {
                                        'balcony', 'terrace' => 'info',
                                        'outdoor' => 'success',
                                        default => 'gray',
                                    })
                                    ->alignCenter(),

                                TextColumn::make('sun_exposure')
                                    ->label(__('Exposición solar'))
                                    ->icon('heroicon-o-sun')
                                    ->state(fn (?Indoor $record): string => $record?->sunExposureLabel() ?? '—')
                                    ->visible(fn (?Indoor $record): bool => $record?->isOutdoor() ?? false)
                                    ->alignCenter(),

                                TextColumn::make('postal_code')
                                    ->label(__('Código postal'))
                                    ->icon('heroicon-o-envelope')
                                    ->state(fn (?Indoor $record): string => $record?->postal_code ? 'CP '.$record->postal_code : '—')
                                    ->visible(fn (?Indoor $record): bool => $record?->isOutdoor() ?? false)
                                    ->alignCenter(),
                            ])
                            ->extraAttributes(['class' => 'gap-3 py-2']),

                        // Estadísticas principales
                        Tables\Columns\Layout\Grid::make(['default' => 1,'sm' => 2, 'md' => 2])
                            ->schema([
                                TextColumn::make('plants_count')
                                    ->label(__('Plants in Indoor'))
                                    ->icon('heroicon-o-archive-box-arrow-down')
                                    ->counts('plants')
                                    ->formatStateUsing(fn ($state): string => self::textoPlantas($state === null ? null : (int) $state))
                                    ->badge()
                                    ->color('success')
                                    ->size(TextColumn\TextColumnSize::Large)
                                    ->alignCenter(),

                                TextColumn::make('cropPlan.name')
                                    ->label(__('Active Plan'))
                                    ->icon('heroicon-o-clipboard-document-check')
                                    ->badge()
                                    ->color('primary')
                                    ->size(TextColumn\TextColumnSize::Large)
                                    ->alignCenter(),
                            ])
                            ->extraAttributes(['class' => 'gap-3 py-2']),



                        // Sección de equipamiento
                        Tables\Columns\Layout\Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                // Especificaciones técnicas
                               
                                // Sistema de iluminación
                                TextColumn::make('lighting_system')
                                    ->label(__('Lighting System'))
                                    ->icon('heroicon-o-sun')
                                    ->state(fn (?Indoor $record): string => self::textoIluminacion($record))
                                    ->visible(fn (?Indoor $record): bool => ! ($record?->isOutdoor() ?? false))
                                    ->listWithLineBreaks()
                                    ->extraAttributes(['class' => 'indoor-info-section']),

                                // Sistema de ventilación
                                TextColumn::make('ventilation_system')
                                    ->label(__('Ventilation System'))
                                    ->icon('heroicon-o-arrow-path')
                                    ->state(fn (?Indoor $record): string => self::textoVentilacion($record))
                                    ->visible(fn (?Indoor $record): bool => ! ($record?->isOutdoor() ?? false))
                                    ->listWithLineBreaks()
                                    ->extraAttributes(['class' => 'indoor-info-section']),
                            ])
                            ->extraAttributes(['class' => 'gap-3 py-2']),

                        // Sistemas de control y monitoreo
                        Tables\Columns\Layout\Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextColumn::make('specifications')
                                ->label(__('Technical Specifications'))
                                ->icon('heroicon-o-cube')
                                ->state(fn (?Indoor $record): string => self::textoMedidas($record))
                                ->visible(fn (?Indoor $record): bool => self::tieneMedidas($record))
                                ->extraAttributes(['class' => 'indoor-info-section']),

                                TextColumn::make('monitoring_systems')
                                    ->label(__('Control Systems'))
                                    ->icon('heroicon-o-chart-bar-square')
                                    ->state(fn (?Indoor $record): string => self::textoMonitoreo($record))
                                    ->visible(fn (?Indoor $record): bool => ! ($record?->isOutdoor() ?? false))
                                    ->listWithLineBreaks()
                                    ->extraAttributes(['class' => 'indoor-info-section']),


                            ])
                            ->extraAttributes(['class' => 'gap-3 py-2']),
                    ])
                        ->collapsible(false),
                ]),
            ])
            ->defaultSort('name', 'asc')
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->icon('heroicon-o-eye')
                    ->button()
                    ->size('sm')
                    ->color('gray'),
                Tables\Actions\EditAction::make()
                    ->icon('heroicon-o-pencil-square')
                    ->button()
                    ->size('sm'),
                Tables\Actions\DeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->button()
                    ->size('sm')
                    ->color('accent'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIndoors::route('/'),
            'create' => Pages\CreateIndoor::route('/create'),
            'edit' => Pages\EditIndoor::route('/{record}/edit'),
            'view' => Pages\ViewIndoor::route('/{record}'),
        ];
    }

    /** Color del badge según el tipo de lugar (celeste para balcón/terraza, verde para exterior). */
    private static function colorTipo(?string $tipo): string
    {
        return match ($tipo) {
            'balcony', 'terrace' => 'info',
            'outdoor' => 'success',
            default => 'gray',
        };
    }

    /** Clima del lugar según su código postal; null si no tiene CP o el servicio no responde. */
    private static function climaDe(?Indoor $record): ?array
    {
        if ($record === null || empty($record->postal_code)) {
            return null;
        }

        return app(WeatherService::class)->forPostalCode($record->postal_code);
    }

    private static function textoPlantas(?int $cantidad): string
    {
        $cantidad ??= 0;

        return $cantidad === 1 ? '1 planta' : "{$cantidad} plantas";
    }

    private static function tieneMedidas(?Indoor $record): bool
    {
        return $record !== null
            && ($record->large !== null || $record->width !== null || $record->height !== null);
    }

    private static function textoMedidas(?Indoor $record): string
    {
        if (! self::tieneMedidas($record)) {
            return '—';
        }

        $valores = array_filter(
            [$record->large, $record->width, $record->height],
            fn ($valor): bool => $valor !== null
        );

        $valores = array_map(
            fn ($valor): string => rtrim(rtrim(number_format((float) $valor, 2, '.', ''), '0'), '.'),
            $valores
        );

        return implode(' × ', $valores).' cm';
    }

    private static function textoIluminacion(?Indoor $record): string
    {
        if ($record === null || empty($record->lamps)) {
            return __('No lighting system installed');
        }

        return collect($record->lamps)
            ->map(fn ($lamp): string => "{$lamp['power']}W ".strtoupper((string) $lamp['technology']))
            ->join(', ');
    }

    private static function textoVentilacion(?Indoor $record): string
    {
        if ($record === null || empty($record->fans)) {
            return __('No ventilation system installed');
        }

        $porTamano = collect($record->fans)
            ->groupBy('inches')
            ->map(fn ($fans, $inches): string => count($fans)." × {$inches}\"")
            ->values()
            ->join(', ');

        return __('Fans: :fans', ['fans' => $porTamano]);
    }

    private static function textoMonitoreo(?Indoor $record): string
    {
        $sistemas = [];
        if ($record?->hygometer) {
            $sistemas[] = __('Higrómetro');
        }
        if ($record?->humidifier) {
            $sistemas[] = __('Humidificador');
        }

        return empty($sistemas)
            ? __('No control systems installed')
            : implode(', ', $sistemas);
    }

    private static function textoRiego(?Indoor $record): string
    {
        if ($record === null || empty($record->times_a_day)) {
            return __('Sin riego automático programado');
        }

        $partes = [];
        if (! empty($record->peak_quantity)) {
            $partes[] = __(':cantidad picos por planta', ['cantidad' => $record->peak_quantity]);
        }
        $partes[] = __(':cantidad veces al día', ['cantidad' => $record->times_a_day]);

        return implode(' · ', $partes);
    }
}
