// Globals de WebAuthn que esperan los componentes de spatie/laravel-passkeys:
// <x-authenticate-passkey> llama a `startAuthentication(...)` y el componente
// Livewire de alta llama a `startRegistration(...)` (ambos de SimpleWebAuthn).
// Se cargan sólo en las pantallas de login/passkeys (vía @vite de este entry).
import { startAuthentication, startRegistration } from '@simplewebauthn/browser';

window.startAuthentication = startAuthentication;
window.startRegistration = startRegistration;
