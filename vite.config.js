import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.jsx',
            refresh: true,
            // فونت‌ها همراهِ build می‌روند تا هنگامِ نصبِ نسخه جا نمانند (App\Support\Fonts)
            assets: ['resources/fonts/*.woff2'],
        }),
        react(),
    ],
});
