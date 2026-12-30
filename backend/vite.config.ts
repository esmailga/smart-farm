import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/fonts.css',
                'resources/css/panels.css',
                'resources/js/app.tsx',
                'resources/js/panel-passkeys.ts',
                'resources/css/panel-figures.css',
                'resources/js/panel-figures.tsx',
                'resources/css/panel-farm-map.css',
                'resources/js/panel-farm-map.tsx',
            ],
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
