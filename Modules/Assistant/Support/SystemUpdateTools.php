<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Validator;

trait SystemUpdateTools
{
    private const SYSTEM_UPDATE_TOOLS = [
        'system_updates' => [
            'description' => 'The System Updates page — the published release notes for this application. Lists every shipped version newest-first with date, title, summary and sectioned changes (New / Improved / Fixed / Security). Pass a version to read one release in full, a tone to filter its sections, or a limit to shorten the list. These are the same notes the "What\'s new" login modal and the sidebar System Updates page render.',
            'parameters' => [
                'version' => ['type' => 'string', 'description' => 'e.g. "1.6.0" — one release, full sections'],
                'tone' => ['type' => 'string', 'enum' => ['new', 'improved', 'fixed', 'security'], 'description' => 'only sections of this kind'],
                'limit' => ['type' => 'integer', 'description' => 'max releases to return (default all)'],
            ],
            'permission' => null, 'handler' => 't_system_updates',
        ],
        'system_version_status' => [
            'description' => 'The deployed version picture: the published mobile-app manifest (version, versionCode, minVersionCode, apk URL the Android update prompt downloads), the newest release-notes version, and whether THIS user still has an unseen "What\'s new" modal pending. The installed-APK side lives on the device — this reports what the server publishes, plus your ack state.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_system_version_status',
        ],
        'mark_system_updates_seen' => [
            'description' => 'Stamp the "What\'s new" release-notes modal as seen for this user — the same POST /api/system-updates/seen the modal sends when dismissed. Defaults to the newest published version; only suppresses the modal for yourself, never anyone else.',
            'parameters' => [
                'version' => ['type' => 'string', 'description' => 'defaults to the latest published release'],
            ],
            'permission' => null, 'handler' => 't_mark_system_updates_seen',
        ],
        'get_system_updates_guide' => [
            'description' => 'Complete System Updates guide: where release notes live and why, the timeline (version tag, Latest badge, date, sections in New/Improved/Fixed/Security tones), the version hero, the once-per-user-per-release "What\'s new" modal and its ack endpoint, the Android in-app update check (app-version.json, versionCode vs installed build, mandatory when below minVersionCode), how a release is published, and honest limits — this page documents releases, it does not install anything on the web app.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_system_updates_guide',
        ],
    ];

    /** The canonical release notes — shared with the frontend bundle. */
    private function systemUpdatesData(): ?array
    {
        $path = base_path('resources/data/system-updates.json');
        if (! is_file($path)) return null;
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private function t_system_updates(array $a, $actor): array
    {
        $v = Validator::make($a, [
            'version' => 'sometimes|string|max:40',
            'tone' => 'sometimes|in:new,improved,fixed,security',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);
        if ($v->fails()) return ['error' => $v->errors()->first()];
        $v = $v->validated();

        $releases = $this->systemUpdatesData();
        if ($releases === null) return ['error' => 'Release notes are not readable on this install.'];
        if ($releases === []) return ['summary' => 'No release notes published yet.'];

        if (! empty($v['version'])) {
            $want = ltrim(mb_strtolower($v['version']), 'v');
            $hit = collect($releases)->first(fn ($r) => mb_strtolower((string) ($r['version'] ?? '')) === $want);
            if (! $hit) {
                return ['error' => "No release notes for version {$v['version']} — published versions: "
                    .collect($releases)->pluck('version')->implode(', ').'.'];
            }
            $sections = collect($hit['sections'] ?? [])
                ->when(! empty($v['tone']), fn ($c) => $c->where('tone', $v['tone'])->values())
                ->all();
            $hit['sections'] = $sections;
            return ['summary' => "v{$hit['version']}".($hit['date'] ? " ({$hit['date']})" : '')." — {$hit['title']}.",
                'data' => $hit];
        }

        $list = collect($releases)->when(isset($v['limit']), fn ($c) => $c->take((int) $v['limit']))->values();
        return ['summary' => $list->count().' release'.($list->count() === 1 ? '' : 's')
            .' published — latest v'.($releases[0]['version'] ?? '?')
            .($releases[0]['date'] ?? '' ? " ({$releases[0]['date']})" : '').'.',
            'data' => $list->map(fn ($r) => [
                'version' => $r['version'] ?? null, 'date' => $r['date'] ?? null,
                'title' => $r['title'] ?? null, 'summary' => $r['summary'] ?? null,
                'sections' => collect($r['sections'] ?? [])
                    ->when(! empty($v['tone']), fn ($c) => $c->where('tone', $v['tone'])->values())
                    ->map(fn ($s) => ['label' => $s['label'] ?? null, 'tone' => $s['tone'] ?? 'new', 'items' => $s['items'] ?? []])
                    ->all(),
            ])->all()];
    }

    private function t_system_version_status(array $a, $actor): array
    {
        $manifestPath = public_path('app-version.json');
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;

        $releases = $this->systemUpdatesData() ?? [];
        $latest = $releases[0]['version'] ?? null;
        $seen = $actor->last_seen_update_version;
        $pending = $latest !== null && $seen !== $latest;

        return ['summary' => ($manifest['version'] ?? $latest)
            ? 'Published app v'.($manifest['version'] ?? '?')
              .($manifest ? " (versionCode {$manifest['versionCode']})" : '')
              ."; latest release notes v{$latest}"
              .($pending ? ' — you have an unseen "What\'s new" modal pending.' : ' — your "What\'s new" is up to date.')
            : 'No version manifest or release notes found on this install.',
            'data' => [
                'published_app' => $manifest ? [
                    'version' => $manifest['version'] ?? null,
                    'version_code' => $manifest['versionCode'] ?? null,
                    'min_version_code' => $manifest['minVersionCode'] ?? null,
                    'apk_url' => $manifest['apkUrl'] ?? null,
                ] : null,
                'latest_release_notes' => $latest,
                'your_last_seen_version' => $seen,
                'whats_new_pending_for_you' => $pending,
            ]];
    }

    private function t_mark_system_updates_seen(array $a, $actor): array
    {
        $v = Validator::make($a, ['version' => 'sometimes|string|max:40']);
        if ($v->fails()) return ['error' => $v->errors()->first()];

        $releases = $this->systemUpdatesData() ?? [];
        $version = $v->validated()['version'] ?? ($releases[0]['version'] ?? null);
        if (! $version) return ['error' => 'No published version to acknowledge.'];

        $actor->forceFill(['last_seen_update_version' => $version])->save();
        return ['summary' => "Marked release notes v{$version} as seen — the \"What's new\" modal won't greet you for this release again.",
            'data' => ['last_seen_update_version' => $version]];
    }

    private function t_get_system_updates_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'System Updates — the published changelog and how app updates actually reach you.',
            'title' => 'System Updates — complete guide', 'steps' => [
            'The page is the app\'s changelog: every shipped version, newest-first. Each card shows a version tag, a Latest badge on the newest, its publish date, a title and summary, then sectioned changes.',
            'Sections are tone-coded: New (teal) for features, Improved (blue) for refinements, Fixed (amber) for bug fixes, Security (red) for hardening — the same chips the login "What\'s new" modal uses.',
            'The hero banner reads "You\'re on version X": on the Android app that\'s your installed APK version; on the web it shows the latest published release (the web app always runs whatever is deployed — there is no web-side updater).',
            'The "What\'s new" modal greets you once per release per user after sign-in when a newer version is published than your last_seen_update_version stamp; dismissing it posts that stamp — only ever the NEWEST entry shows, older unseen ones are skipped.',
            'The Android update check runs at sign-in: the app compares its installed versionCode against public/app-version.json (regenerated on every deploy). Newer published build → "Update now" downloads the APK from downloads/sehacore.apk; "Update later" reminds you next sign-in.',
            'Mandatory updates: when the manifest\'s minVersionCode exceeds your installed build, the prompt drops "Later" — you must update to continue. Below it, updating is optional.',
            'The check is fail-safe: web sessions, unreadable or missing manifests, and already-current builds all silently skip — a broken manifest can never break sign-in.',
            'Release notes are build-time data, not database rows: they live in resources/data/system-updates.json, ship with each deploy, and are read identically by this page, the login modal and this assistant — one source, three surfaces.',
            'Publishing a release is a developer act: append the entry to that JSON, bump package.json/build.gradle versions, rebuild and deploy — the manifest regenerates and every client sees it.',
            'What is NOT here: no self-serve upgrade button for the web app (it is always current by definition), no rollback, no per-company release channels, and nothing tenant-scoped — release notes are identical for every user on the install.',
        ], 'action' => $actor->hasPermission('system_updates.view') ? ['type' => 'navigate', 'key' => 'system.updates', 'label' => 'System Updates'] : null], fn ($v) => $v !== null);
    }
}
