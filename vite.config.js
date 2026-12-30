import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/passkeys.js',
                'resources/css/filament/tenant/theme.css',
                'resources/css/filament/tenant/dashboard.css',
            ],
            refresh: true,
        }),
    ],
});
