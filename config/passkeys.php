<?php

use App\Models\User;
use Spatie\LaravelPasskeys\Actions\ConfigureCeremonyStepManagerFactoryAction;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Passkey;

return [

    /*
     * A dónde va el usuario después de autenticarse con una passkey. Es el fallback:
     * los componentes de cada panel pasan su propio `redirect` (ver los Blade de
     * login y la página de verificación), que tiene prioridad.
     */
    'redirect_to_after_login' => '/tenant',

    /*
     * Clases que hacen el trabajo pesado (se pueden overridear extendiéndolas).
     */
    'actions' => [
        'generate_passkey_register_options' => GeneratePasskeyRegisterOptionsAction::class,
        'store_passkey' => StorePasskeyAction::class,
        'generate_passkey_authentication_options' => GeneratePasskeyAuthenticationOptionsAction::class,
        'find_passkey' => FindPasskeyToAuthenticateAction::class,
        'configure_ceremony_step_manager_factory' => ConfigureCeremonyStepManagerFactoryAction::class,
    ],

    /*
     * Datos del "relying party" de WebAuthn. El id sale del host de APP_URL
     * (plataforma.cannabica.ar): una passkey creada para ese dominio no sirve
     * en otro (ni al revés), y en local es localhost. PASSKEYS_RP_ID lo pisa
     * cuando la URL pública no coincide con APP_URL (p. ej. QA detrás de un túnel).
     */
    'relying_party' => [
        'name' => config('platform.brand_name') ?: config('app.name'),
        'id' => env('PASSKEYS_RP_ID') ?: parse_url((string) config('app.url'), PHP_URL_HOST),
        'icon' => null,
    ],

    'models' => [
        'passkey' => Passkey::class,
        'authenticatable' => User::class,
    ],
];
