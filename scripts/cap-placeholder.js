// `vite build` empties public/build, but `cap sync` requires an index.html in
// webDir. The native shell never renders it — it loads the live Laravel app
// through server.url (capacitor.config.json).
import { mkdirSync, writeFileSync } from 'node:fs';

mkdirSync('public/build', { recursive: true });
writeFileSync(
    'public/build/index.html',
    '<!DOCTYPE html>\n<html><head><meta charset="utf-8"><title>Sehacore</title></head>\n'
        + '<body><!-- Capacitor placeholder: the app loads the live Laravel server via server.url. --></body></html>\n',
);
