import tailwindcss from '@tailwindcss/vite';
import { defineConfig } from 'vite';

export default defineConfig({
    base: './',
    plugins: [tailwindcss()],
    server: {
        proxy: {
            '/api': 'http://127.0.0.1:8090',
        },
    },
});
