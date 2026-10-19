import { defineConfig } from 'vite';
import { fileURLToPath } from 'url';
import { existsSync } from 'node:fs';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';

// Plug-and-play module entries — only bundled when the module folder
// exists, so removing Modules/<Name> never breaks the build.
const crmPortalEntry = 'Modules/Crm/Resources/assets/js/portal.jsx';
const inputs = ['resources/css/app.css', 'resources/js/main.jsx'];
if (existsSync(fileURLToPath(new URL(`./${crmPortalEntry}`, import.meta.url)))) {
    inputs.push(crmPortalEntry);
}

export default defineConfig({
    base: './',
    resolve: {
        alias: {
            // All icons render through Font Awesome — lucide-react imports
            // resolve to the FA-backed shim keeping the lucide API surface.
            'lucide-react': fileURLToPath(new URL('./resources/js/lib/lucideFaShim.jsx', import.meta.url)),
            // Module JS lives in Modules/*/Resources/assets/js and imports
            // core code through these aliases (module → core direction only).
            '@app': fileURLToPath(new URL('./resources/js', import.meta.url)),
            '@shared': fileURLToPath(new URL('./resources/js/components/shared', import.meta.url)),
        },
    },
    plugins: [
        laravel({
            input: inputs,
            refresh: true,
        }),
        tailwindcss(),
        react(),
    ],
    server: {
        host: 'localhost',
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (id.includes('node_modules')) {
                        if (id.includes('apexcharts')) return 'vendor-apexcharts';
                        if (id.includes('@fullcalendar')) return 'vendor-fullcalendar';
                        if (id.includes('react-pdf') || id.includes('pdfjs')) return 'vendor-pdf';
                        if (id.includes('@tiptap') || id.includes('prosemirror')) return 'vendor-tiptap';
                        if (id.includes('react-dom') || id.includes('/react/') || id.includes('scheduler')) return 'vendor-react';
                        return 'vendor';
                    }
                },
            },
        },
    },
});
