import type { CapacitorConfig } from '@capacitor/cli';

// Build-time server selection:
//   npm run cap:build      -> production (https://pos.hayatpharmassd.com)
//   npm run cap:build:dev  -> local LAN dev server
const serverUrl = process.env.CAP_SERVER_URL ?? 'https://pos.hayatpharmassd.com';

const config: CapacitorConfig = {
  appId: 'com.sehacore.app',
  appName: 'Sehacore',
  webDir: 'public/build',
  // White WebView behind the remote page — prevents a dark/blank flash
  // between the launch splash and the branded boot splash.
  backgroundColor: '#ffffff',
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
