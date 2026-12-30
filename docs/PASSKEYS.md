# Passkeys (WebAuthn)

Segundo factor del panel `superadmin` y método de entrada alternativo en el panel `tenant`.
Usa WebAuthn (`spatie/laravel-passkeys` en PHP, `@simplewebauthn/browser` en el navegador):
no hay códigos ni app de autenticación — la credencial vive en el dispositivo o en el gestor
de contraseñas (Face ID / Touch ID / Windows Hello / llave física).

## Reglas

- **superadmin (usuario sin tenant)**: la passkey es **obligatoria**. Lo garantiza
  `App\Http\Middleware\EnsurePasskeyVerified`, en el `authMiddleware` del panel:
  - sin ninguna passkey registrada → sólo puede ver **Seguridad** (`/superadmin/security`)
    para registrar la primera;
  - con passkey pero sesión sin verificar (login con contraseña) → sólo puede ver
    **Verificar identidad** (`/superadmin/verify-passkey`). Con la contraseña sola no se
    llega ni a la gestión de passkeys;
  - la sesión queda verificada cuando la ceremonia WebAuthn ocurre (entrar con passkey o
    registrar una); cualquier login nuevo la borra (`App\Listeners\*Passkey*`).
- **tenant**: las passkeys son opcionales. La página **Passkeys** (`/tenant/security`) está
  en el menú y el login tiene el botón «Entrar con passkey». No hay middleware de bloqueo.
- Un superadmin no puede borrar su última passkey (primero registra otra).

## Puntos de entrada

| Dónde | Qué hace |
|---|---|
| Botón «Entrar con passkey» en `/superadmin/login` y `/tenant/login` | Login sin contraseña: pide opciones, el navegador firma con la passkey y postea a `/passkeys/authenticate`. El redirect sale del panel (`renderHook` `AUTH_LOGIN_FORM_AFTER` de cada `PanelProvider`). |
| `/superadmin/verify-passkey` | Segundo paso tras el login con contraseña del superadmin. |
| `/superadmin/security` · `/tenant/security` | Alta/baja de passkeys propias (`App\Livewire\PasskeysManager`). |

Rutas de la librería (con `throttle:20,1` en `routes/web.php`):
`GET /passkeys/authentication-options` y `POST /passkeys/authenticate` (usernameless).

## Configuración

`config/passkeys.php`: el *relying party* sale de `config('app.url')` (el host de
`APP_URL`, hoy `plataforma.cannabica.ar`). **Una passkey sólo sirve para el dominio con el
que se creó**: si cambia el dominio hay que registrar de nuevo.

## Operación (break-glass por SSH)

```bash
php artisan passkeys:list tu@email     # qué dispositivos tiene
php artisan passkeys:reset tu@email    # borra todas sus passkeys
```

Si el superadmin pierde el único dispositivo: `passkeys:reset` y el próximo login con
contraseña lo manda a registrar una nueva (el ciclo de bootstrap del middleware).

## Puesta en marcha (primera vez)

1. Deploy de la versión (corre la migración `create_passkeys_table`).
2. Login del superadmin con contraseña → cae en **Seguridad**, registra al menos una
   passkey (ideal dos) → entra al panel.
3. Si el superadmin ya tenía sesión abierta de antes del deploy, no hay passkey todavía:
   el middleware lo manda a registrar una igual.

## Rollback

Volver a la imagen anterior (la tabla `passkeys` queda sin uso, no molesta). Los usuarios
siguen pudiendo entrar con contraseña.

## Notas de seguridad

- La verificación vive en la sesión (`passkey_verified_at`), no en la base.
- `passkeys.login` es un endpoint público: tiene `throttle:20,1` por IP (misma familia que
  el rate limit del login de Filament, que depende del `X-Forwarded-For` real → ver
  `trusted_proxies` de Cloudflare en el repo de deploy).
