// Slims the synced Android web bundle before assembleRelease.
//
// Every build loads the live Laravel app via server.url (capacitor.config.ts)
// — the files cap sync copies into android/app/src/main/assets/public are
// never rendered, they only satisfy sync's need for a webDir. Removing the
// hashed asset dir keeps ~25MB of dead weight out of the APK (docs images,
// vendor chunks, sw.js precache payload). Kept: index.html placeholder,
// capacitor.config.json (required at native boot).
import { existsSync, rmSync } from 'node:fs';

const bundledAssets = 'android/app/src/main/assets/public/assets';

if (existsSync(bundledAssets)) {
    rmSync(bundledAssets, { recursive: true, force: true });
    console.log(`cap-slim: removed ${bundledAssets}`);
} else {
    console.log(`cap-slim: nothing to remove (${bundledAssets} not found)`);
}
