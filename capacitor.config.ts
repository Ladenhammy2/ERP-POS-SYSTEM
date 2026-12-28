import type { CapacitorConfig } from '@capacitor/cli';

// Build-time server selection:
//   npm run cap:build      -> production (https://pos.hayatpharmassd.com)
//   npm run cap:build:dev  -> local LAN dev server
const serverUrl = process.env.CAP_SERVER_URL ?? 'https://pos.hayatpharmassd.com';

const config: CapacitorConfig = {
  appId: 'com.sehacore.app',
  appName: 'Sehacore',
  webDir: 'public/build',
  // Navy WebView behind the remote page — matches the app-launcher stage
  // (#0C1630) so there's no flash between launch splash and launcher.
  backgroundColor: '#0C1630',
  server: {
    url: serverUrl,
    cleartext: serverUrl.startsWith('http://'),
  },
  plugins: {
    // Keep the native splash on screen until the web splash is rendered —
    // SplashScreen.hide() is called from SplashScreen.jsx on mount.
    SplashScreen: {
      launchAutoHide: false,
    },
    Keyboard: {
      // Resize the webview body so focused inputs stay above the keyboard.
      resize: 'body',
      resizeOnFullScreen: true,
    },
  },
};

export default config;
