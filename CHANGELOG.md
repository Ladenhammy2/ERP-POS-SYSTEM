# Changelog

All notable changes to the SEHA CORE application are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com);
versions follow the Android `versionName` / `versionCode` in
`android/app/build.gradle` (mirrored in `package.json`).

## [1.3.2] — versionCode 6

### Added
- Branded notification small icon (`ic_stat_notify` in all densities) —
  the shade glyph now shows the hexagon logo silhouette tinted on the
  brand indigo circle instead of the crushed launcher icon.
- FCM manifest defaults (`default_notification_icon`,
  `default_notification_color`) plus `icon`/`color` in the HTTP v1
  `android.notification` payload.
- `scripts/gen-notify-icons.php` — regenerates the notification glyph
  from `public/app-logo.png` (hexagon → white silhouette, inner artwork
  knocked out transparent).

## [1.3.1] — versionCode 5

### Changed
- New application icon (dark hexagon with silver bars + gold dot):
  regenerated all launcher densities, adaptive-icon foreground
  (transparent, inside the mask safe zone), native splash artwork, and
  `public/app-logo.png`.
- Boot splash minimum display time raised to 3 seconds.

## [1.3.0] — versionCode 4

### Added
- Branded boot splash screen (app name, logo, animated loading bar) shown
  on every cold start, fading into the login page or dashboard.
- `@capacitor/splash-screen` — the native launch splash now stays up until
  the branded splash is painted; no gap between them.
- Page chunks (Dashboard, Employee Portal, register) preload during the
  splash so content appears instantly.
- Mobile drawer redesign: 84vw width with rounded edge, user profile
  header (avatar, name, email), swipe-left-to-close, blurred backdrop,
  safe-area padding, larger touch targets.
- Hardware/gesture back closes overlays first (drawer and all shared
  modals, LIFO) via `registerBackInterceptor`.
- Live app version displayed in the sidebar footer (replaces hardcoded
  `v2.0`) and bottom-right of the login page.
- `CHANGELOG.md` and release procedure for version tracking.

### Fixed
- Dark screen flash on Android 12+ cold start — `windowSplashScreenBackground`
  pinned to white, WebView `backgroundColor` set.
- Double "Loading…" flash after the splash (chunk preloading).
- Sidebar drawer could open icon-only at 88px on mobile when the desktop
  collapsed state leaked through — `collapsed` is now desktop-only.

### Removed
- Social-login buttons from the login page (Google, Facebook, GitHub,
  LinkedIn) — they were non-functional placeholders.

## [1.2.0] — versionCode 3

### Added
- `@capacitor/app` hardware back handler: back button / back swipe gesture
  navigates within the app via `history.back()`; exits only at the root.

## [1.1.0] — versionCode 2

### Added
- Full mobile-responsive redesign across all pages:
  - `DataTable` card mode on phones (rows → cards)
  - `MobileTabBar` bottom navigation (Home · Sales · POS · Purchases · Menu)
  - Bottom-sheet modals, compact pagination, mobile filter dropdowns
  - `CartTable` card-mode line items (qty/tax fields fully visible)
  - Mobile-friendly charts, KPI cards with auto-fit one-line values
  - Date pickers as full-width bottom sheets on phones
- `@capacitor/keyboard` (inputs stay above the keyboard) and
  `@capacitor/status-bar` (header-matched status bar) native plugins.
- In-app back arrow in the shared header on all non-root pages.

### Fixed
- Column-visibility dropdown clipped off-screen on mobile.
- Notification bell dropdown clipped on narrow screens.
- Form sections squeezed into half-width columns (FormSection only-child
  now spans full width).
- Mobile drawer overlapped by the tab bar — bar now hides while open.

## [1.0.0] — versionCode 1

### Added
- Initial release: Laravel + React POS & business-management platform in a
  Capacitor Android shell loading `https://sehacore.com`.
- Firebase Cloud Messaging push notifications (`@capacitor/push-notifications`,
  `sehacore_alerts` channel).
- Signed release APK distributed via `/downloads/sehacore.apk`.
