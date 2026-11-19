<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

trait DocumentationTools
{
    private const DOCUMENTATION_TOOLS = [
        'documentation_topics' => [
            'description' => 'The Documentation page — the built-in user-guide library (sidebar → Documentation). Lists every published guide with nav label, title, tagline, menu path and section count. Currently 15 guides covering the POS side: POS Dashboard, All Products, Product Details, Create Product, Opening Stock, Print Labels, Sales, Purchases, Stock Transfers, Stock Adjustments, Expenses, Suppliers, Customers, Recycle Bin, and POS Reports.',
            'parameters' => [],
            'permission' => 'documentation.view', 'handler' => 't_documentation_topics',
        ],
        'get_documentation_topic' => [
            'description' => 'Read one published guide in full — by topic id (e.g. "sales") or nav/title text (e.g. "Print Labels"). Returns the intro, every numbered section (title, intro, labelled bullets, screenshot caption, tip) and the "Good to know" footer — exactly what the Documentation page renders, minus the screenshots themselves.',
            'parameters' => [
                'topic' => ['type' => 'string', 'required' => true, 'description' => 'topic id or nav/title, e.g. "sales", "all-products", "Print Labels"'],
                'section' => ['type' => 'string', 'description' => 'optional — a section id or title inside the topic to return just that section'],
            ],
            'permission' => 'documentation.view', 'handler' => 't_get_documentation_topic',
        ],
        'search_documentation' => [
            'description' => 'Full-text search across every published guide — titles, taglines, intros, bullet labels and text, tips, screenshot captions and footer items. The page itself has no search box; this tool is the way to answer "where is X documented / how do I do Y" from the official guides. Returns ranked section hits with their topic.',
            'parameters' => [
                'query' => ['type' => 'string', 'required' => true],
                'limit' => ['type' => 'integer', 'description' => 'max hits, default 10'],
            ],
            'permission' => 'documentation.view', 'handler' => 't_search_documentation',
        ],
        'get_documentation_guide' => [
            'description' => 'How the Documentation page itself works: the guides rail and on-this-page outline, scrollspy highlighting, topic hero, numbered section cards with labelled bullets and annotated screenshots, the zoom lightbox, tips, the "Good to know" footer, where the content lives (resources/data/documentation.json — the same source this assistant reads), screenshot regeneration scripts, and honest coverage limits — the 15 guides cover the POS side; HRM, Settings and admin pages are not yet written up.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_documentation_guide',
        ],
    ];

    private function documentationData(): ?array
    {
        $path = base_path('resources/data/documentation.json');
        if (! is_file($path)) return null;
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private function t_documentation_topics(array $a, $actor): array
    {
        $topics = $this->documentationData();
        if ($topics === null) return ['error' => 'Documentation content is not readable on this install.'];
        if ($topics === []) return ['summary' => 'No guides published yet.'];

        return ['summary' => count($topics).' guides published — covering the POS side of the app.',
            'data' => collect($topics)->map(fn ($t) => [
                'id' => $t['id'] ?? null, 'nav' => $t['nav'] ?? null,
                'title' => $t['title'] ?? null, 'tagline' => $t['tagline'] ?? null,
                'menu_path' => $t['menuPath'] ?? null,
                'sections' => count($t['sections'] ?? []),
            ])->all()];
    }

    private function t_get_documentation_topic(array $a, $actor): array
    {
        $v = Validator::make($a, ['topic' => 'required|string|max:120', 'section' => 'sometimes|string|max:160']);
        if ($v->fails()) return ['error' => $v->errors()->first()];
        $v = $v->validated();

        $topics = $this->documentationData();
        if ($topics === null) return ['error' => 'Documentation content is not readable on this install.'];

        $want = mb_strtolower(trim($v['topic']));
        $topic = collect($topics)->first(fn ($t) => in_array($want, array_filter([
            mb_strtolower((string) ($t['id'] ?? '')),
            mb_strtolower((string) ($t['nav'] ?? '')),
            mb_strtolower((string) ($t['title'] ?? '')),
        ]), true));
        if (! $topic) {
            return ['error' => "No guide '{$v['topic']}' — published guides: "
                .collect($topics)->map(fn ($t) => "{$t['nav']} ({$t['id']})")->implode(', ').'.'];
        }

        $sections = collect($topic['sections'] ?? []);
        if (! empty($v['section'])) {
            $sw = mb_strtolower(trim($v['section']));
            $sections = $sections->filter(fn ($s) =>
                mb_strtolower((string) ($s['id'] ?? '')) === $sw
                || str_contains(mb_strtolower((string) ($s['title'] ?? '')), $sw))->values();
            if ($sections->isEmpty()) {
                return ['error' => "No section matching '{$v['section']}' in {$topic['nav']} — sections: "
                    .collect($topic['sections'])->pluck('title')->implode(', ').'.'];
            }
        }

        $strip = fn ($s) => [
            'id' => $s['id'] ?? null, 'title' => $s['title'] ?? null,
            'intro' => $s['intro'] ?? null,
            'bullets' => $s['bullets'] ?? [],
            'tip' => $s['tip'] ?? null,
            'screenshot' => $s['caption'] ?? null, // the annotated screenshot's caption text
        ];

        return ['summary' => "{$topic['title']} — {$topic['tagline']} ({$topic['menuPath']}), "
            .$sections->count().' section'.($sections->count() === 1 ? '' : 's').'.',
            'data' => [
                'id' => $topic['id'], 'nav' => $topic['nav'], 'title' => $topic['title'],
                'tagline' => $topic['tagline'], 'menu_path' => $topic['menuPath'] ?? null,
                'intro' => $topic['intro'] ?? null,
                'hero_caption' => $topic['hero']['caption'] ?? null,
                'sections' => $sections->map($strip)->all(),
                'footer' => $topic['footer'] ?? null,
            ]];
    }

    private function t_search_documentation(array $a, $actor): array
    {
        $v = Validator::make($a, ['query' => 'required|string|min:2|max:200', 'limit' => 'sometimes|integer|min:1|max:25']);
        if ($v->fails()) return ['error' => $v->errors()->first()];
        $v = $v->validated();

        $topics = $this->documentationData();
        if ($topics === null) return ['error' => 'Documentation content is not readable on this install.'];

        $terms = collect(preg_split('/\s+/', mb_strtolower($v['query'])))->filter(fn ($t) => mb_strlen($t) >= 2)->values();
        if ($terms->isEmpty()) return ['error' => 'Give me at least one searchable word.'];

        $hits = collect();
        foreach ($topics as $t) {
            // Topic-level match counts once so guide-level hits still surface.
            $topicText = mb_strtolower(implode(' ', array_filter([$t['nav'] ?? '', $t['title'] ?? '', $t['tagline'] ?? '', $t['intro'] ?? ''])));
            $topicScore = $terms->sum(fn ($term) => Str::contains($topicText, $term) ? 2 : 0);

            foreach (($t['sections'] ?? []) as $s) {
                $text = mb_strtolower(implode(' ', array_filter([
                    $s['title'] ?? '', $s['intro'] ?? '', $s['tip'] ?? '', $s['caption'] ?? '',
                    ...collect($s['bullets'] ?? [])->flatMap(fn ($b) => [$b['label'] ?? '', $b['text'] ?? '']),
                ])));
                $score = $topicScore + $terms->sum(fn ($term) => Str::contains($text, $term) ? substr_count($text, $term) : 0);
                if ($score > 0) {
                    $hits->push([
                        'score' => $score, 'topic' => $t['nav'], 'topic_id' => $t['id'],
                        'section_id' => $s['id'] ?? null, 'section' => $s['title'] ?? null,
                        'intro' => $s['intro'] ?? null, 'tip' => $s['tip'] ?? null,
                        'bullets' => collect($s['bullets'] ?? [])->filter(fn ($b) =>
                            collect($terms)->contains(fn ($term) =>
                                Str::contains(mb_strtolower(($b['label'] ?? '').' '.($b['text'] ?? '')), $term)))
                            ->values()->all(),
                    ]);
                }
            }
        }

        $hits = $hits->sortByDesc('score')->take((int) ($v['limit'] ?? 10))->values();
        return ['summary' => $hits->isEmpty()
            ? "Nothing in the published guides matches '{$v['query']}' — the 15 guides cover the POS side; HRM, Settings and admin pages aren't written up."
            : $hits->count().' guide section'.($hits->count() === 1 ? '' : 's')." match '{$v['query']}'.",
            'data' => $hits->map(fn ($h) => \Illuminate\Support\Arr::except($h, 'score'))->all()];
    }

    private function t_get_documentation_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Documentation — the built-in user-guide library.', 'title' => 'Documentation — complete guide', 'steps' => [
            'The page is a self-contained guidebook: a left rail lists every published guide, an "On this page" outline lists the current guide\'s sections, and the main column renders the guide itself.',
            'Each guide is a screen in the app: its header shows the title, tagline and where the screen lives in the menu (e.g. "POS → Products → All Products"), plus an intro paragraph and a full-page screenshot.',
            'Sections are numbered cards — one per widget or area of the screen — with an intro, labelled bullets explaining each element, an annotated screenshot (rose highlight marks the area being explained) and an amber Tip box where the writers flagged something worth knowing.',
            'Screenshots open in a lightbox — click to enlarge, Esc or click-out to close. Bullet labels that start with numbers reference the numbered badges drawn on the screenshot.',
            'The outline uses scrollspy — the entry for the section in view highlights automatically — and clicking an entry smooth-scrolls to its card.',
            'A "Good to know" footer closes most guides with the cross-cutting facts: scoping, permissions, currency/timezone/date rules, export behaviour.',
            'Coverage today: 15 guides, all POS-side — POS Dashboard, All Products, Product Details, Create Product, Opening Stock, Print Labels, Sales, Purchases, Stock Transfers, Stock Adjustments, Expenses, Suppliers, Customers, Recycle Bin, POS Reports.',
            'Content is build-time data, not database rows: text lives in resources/data/documentation.json (deployed with the app — the same file this assistant reads), screenshots under docs/<topic>/ and are regenerated by the scripts/docs-screenshot*.mjs utilities.',
            'The page itself has no search box — asking the assistant IS the search: search_documentation does full-text ranking across every guide.',
            'Honest limits: no guides yet for HRM, Settings, Companies/Branches, Roles or the superadmin console; screenshots reflect the build they shipped with; and the library is identical for every user — nothing is tenant-scoped.',
        ], 'action' => $actor->hasPermission('documentation.view') ? ['type' => 'navigate', 'key' => 'documentation', 'label' => 'Documentation'] : null], fn ($v) => $v !== null);
    }
}
