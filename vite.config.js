import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

function offlinePosShell() {
    return {
        name: 'offline-pos-shell',
        writeBundle(options) {
            const manifest = JSON.parse(readFileSync(resolve(options.dir, 'manifest.json'), 'utf8'));
            const entry = manifest['resources/js/offline-pos.js'];
            if (!entry) {
                throw new Error('The offline POS entry was not built.');
            }
            const styles = new Set();
            const chunks = new Set();
            const visited = new Set();
            function collect(file) {
                (file.css ?? []).forEach((name) => styles.add(name));
                (file.imports ?? []).forEach((key) => {
                    if (!visited.has(key)) {
                        visited.add(key);
                        chunks.add(manifest[key].file);
                        collect(manifest[key]);
                    }
                });
            }
            collect(entry);
            const assets = [
                ...[...styles].map((file) => `<link rel="stylesheet" href="/build/${file}">`),
                ...[...chunks].map((file) => `<link rel="modulepreload" href="/build/${file}">`),
                `<script type="module" src="/build/${entry.file}"></script>`,
            ].join('\n');
            writeFileSync(resolve(options.dir, 'offline-pos.html'),
                readFileSync(new URL('./resources/offline-pos.html', import.meta.url), 'utf8')
                    .replace('<!-- OFFLINE_ASSETS -->', assets));
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/authenticated-print.js', 'resources/js/offline-pos.js', 'resources/js/analytics-forecast.js'],
            refresh: true,
        }),
        offlinePosShell(),
    ],
});
