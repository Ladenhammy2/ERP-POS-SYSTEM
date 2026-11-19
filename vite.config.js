import { defineConfig } from 'vite';
import { fileURLToPath } from 'url';
import { existsSync } from 'node:fs';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { VitePWA } from 'vite-plugin-pwa';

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
        VitePWA({
            registerType: 'autoUpdate',
            // Registration is wired manually in resources/js/main.jsx via
            // virtual:pwa-register — the blade shell isn't an HTML entry
            // the plugin can inject into.
            injectRegister: false,
            manifest: false, // public/manifest.webmanifest is served directly
            devOptions: { enabled: false },
            workbox: {
                // Precache the immutable build output (content-hashed).
                globPatterns: ['**/*.{js,css,svg,png,ico,woff,woff2}'],
                maximumFileSizeToCacheInBytes: 8 * 1024 * 1024,
                // The app shell is blade-rendered (no static index.html), so
                // navigations go NetworkFirst: fresh HTML online, last-cached
                // shell offline. API/data responses are never cached — the
                // terminal's IndexedDB catalog is the offline data path.
                navigateFallback: null,
                runtimeCaching: [
                    {
                        urlPattern: ({ request }) => request.mode === 'navigate',
                        handler: 'NetworkFirst',
                        options: {
                            cacheName: 'app-shell',
                            networkTimeoutSeconds: 3,
                            cacheableResponse: { statuses: [200] },
                        },
                    },
                ],
            },
        }),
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
                        // mermaid + its heavy dep tree — only fetched on demand
                        // when the assistant renders a diagram (dynamic import).
                        if (id.includes('mermaid') || id.includes('/d3') || id.includes('dagre')
                            || id.includes('cytoscape') || id.includes('elkjs') || id.includes('katex')
                            || id.includes('roughjs') || id.includes('khroma')) {
                            return 'vendor-mermaid';
                        }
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
