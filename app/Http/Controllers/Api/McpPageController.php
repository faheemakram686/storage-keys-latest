<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Mcp\CodedPageSnapshot;
use App\Services\Mcp\HtmlSanitizer;
use App\Services\Mcp\Sections;
use App\Services\Mcp\Versioning;
use App\Support\CodedPages;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * MCP CRUD for DB-driven CMS pages.
 * A coded content or location page is replaced only by a published takeover page (App\Support\CodedPages).
 * API lives under /api/mcp/cms-pages so GET /api/mcp/pages (static get_pages) is untouched.
 */
class McpPageController extends Controller
{
    public function index(Request $request)
    {
        $limit = min(50, max(1, (int) $request->query('limit', 20)));

        $pages = Page::query()
            ->active()
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $items = $pages->map(fn (Page $page) => $this->formatPage($page, false))->values();

        return response()->json([
            'success' => true,
            'count' => $items->count(),
            'pages' => $items,
        ]);
    }

    public function show(Request $request, $idOrSlug)
    {
        $page = $this->findActivePage($idOrSlug);
        if (!$page) {
            return response()->json(['success' => false, 'message' => 'Page not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'page' => $this->formatPage($page, true),
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'nullable|string|max:255',
            'content' => 'nullable|string',
            'status' => 'nullable|in:0,1',
            'slug' => 'nullable|string|max:255',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:512',
            'hide_banner' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $title = trim((string) $request->input('title'));
        $slugBase = $request->filled('slug')
            ? $this->slugFrom((string) $request->input('slug'))
            : Str::slug($title, '-');

        // A coded content page: an editable copy of it is made when no content is given.
        $coded = CodedPages::has($slugBase);
        $takeover = $coded || \App\Support\LocationPages::isCmsEditable($slugBase);
        $import = $coded && !$request->filled('content');
        $missing = array_keys(array_filter([
            'title' => $title === '' && !$import,
            'content' => !$request->filled('content') && !$import,
        ]));
        if ($missing) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error: ' . implode(' and ', $missing) . ' required (both optional only when taking over a coded content page).',
                'errors' => array_fill_keys($missing, ['Required.']),
            ], 422);
        }

        if ($slugBase === '') {
            $slugBase = 'page-' . Carbon::now()->format('YmdHis');
        }

        if ($this->isReservedSlug($slugBase)) {
            return response()->json([
                'success' => false,
                'message' => 'Slug is reserved by an existing static site route. Choose a different slug so current pages/URLs stay unchanged. '
                    . 'Coded pages a CMS page may replace: ' . implode(', ', $this->takeoverSlugs()) . '.',
                'reserved_slug' => $slugBase,
                'cms_editable_slugs' => $this->takeoverSlugs(),
            ], 422);
        }

        $existing = $takeover ? Page::query()->active()->where('slug', $slugBase)->first() : null;
        if ($existing && CodedPages::takesOver($existing)) {
            return response()->json([
                'success' => false,
                'message' => 'A CMS page for ' . CodedPages::path($slugBase) . ' already exists (id ' . $existing->id . '). Edit it with get_page_sections / update_page_section, publish it with update_page, or delete it first to start again.',
                'page' => $this->formatPage($existing, false),
            ], 422);
        }
        $status = $request->has('status') ? (int) $request->input('status') : 0;

        $clean = HtmlSanitizer::clean((string) $request->input('content'));
        if ($bad = \App\Services\Mcp\Placeholders::unknown($clean['html'])) {
            return response()->json(['success' => false, 'message' => 'Unknown placeholder(s): ' . implode(', ', $bad), 'unknown_placeholders' => $bad], 422);
        }

        $parts = $coded ? CodedPageSnapshot::parts($slugBase) : null;
        $codedMeta = $coded ? CodedPageSnapshot::meta($parts, $slugBase) : null;

        // Old copies and trashed pages must not keep the address of the page being taken over.
        $notes = $takeover ? $this->freeSlug($slugBase) : [];
        $slug = $takeover ? $slugBase : $this->uniqueSlug($slugBase);

        $page = new Page();
        $page->title = $title !== '' ? $title : $codedMeta['title'];
        $page->slug = $slug;
        $page->content = $clean['html'];
        $page->status = $status;
        $page->is_deleted = 0;
        $page->meta_title = $request->input('meta_title');
        $page->meta_description = $request->input('meta_description');
        if ($request->exists('hide_banner')) {
            $page->hide_banner = $this->parseBoolish($request->input('hide_banner'));
        } else {
            // Auto-flag when content already ships a full hero (service-page style).
            $page->hide_banner = (new Page(['content' => $page->content]))->contentStartsWithHero();
        }
        if ($coded) {
            $page->replaces_coded = true;
            $page->meta_title = $page->meta_title ?: $codedMeta['meta_title'];
            $page->meta_description = $page->meta_description ?: $codedMeta['meta_description'];
            // With new content the coded FAQs may be gone, so their schema is only kept with the copy.
            $nodes = array_values(array_filter($codedMeta['schema_nodes'], fn ($n) => $import || ($n['@type'] ?? '') !== 'FAQPage'));
            if ($nodes) {
                $page->schema_json = json_encode(['@context' => 'https://schema.org', '@graph' => $nodes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        if ($import) {
            $page->hide_banner = true;
            DB::transaction(function () use ($page, $parts) {
                $page->content = '';
                $page->save();
                CodedPageSnapshot::import($page, $parts);
            });
            $notes[] = 'The coded page was copied into sections: get_page_sections shows them. Quote forms and product blocks are component sections (hidden ones are shown through {{embed:id}}). Visible FAQ text and the FAQPage schema (get_schema) are separate: change both.';
        } else {
            $page->save();
            Sections::forPage($page);
        }

        return response()->json(array_merge([
            'success' => true,
            'message' => 'Page created successfully',
            'page' => $this->formatPage($page->fresh(), !$import),
        ], $notes ? ['note' => implode(' ', $notes)] : [], $clean['removed'] ? ['sanitized_removed' => $clean['removed']] : []), 201);
    }

    /** "/" is the homepage's slug. */
    private function slugFrom(string $input): string
    {
        return trim($input) === '/' ? CodedPages::HOME : Str::slug($input, '-');
    }

    /** @return list<string> */
    private function takeoverSlugs(): array
    {
        return array_merge(CodedPages::slugs(), \App\Support\LocationPages::cmsEditableSlugs());
    }

    /**
     * Rename every DB page still holding $slug (old copies of the coded page, trashed pages).
     *
     * @return list<string> what was renamed
     */
    private function freeSlug(string $slug): array
    {
        $notes = [];
        foreach (Page::query()->where('slug', $slug)->get() as $old) {
            $wasTrashed = (int) $old->is_deleted === 1;
            $old->slug = $this->uniqueSlug($slug . '-old-' . $old->id, (int) $old->id);
            $old->status = 0;
            $old->save();
            $notes[] = 'The ' . ($wasTrashed ? 'trashed' : 'old') . ' DB page ' . $old->id . ' that used this slug is now the draft "' . $old->slug . '".';
        }

        return $notes;
    }

    public function update(Request $request, $idOrSlug)
    {
        $page = $this->findActivePage($idOrSlug);
        if (!$page) {
            return response()->json(['success' => false, 'message' => 'Page not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:255',
            'content' => 'sometimes|required|string',
            'status' => 'nullable|in:0,1',
            'slug' => 'nullable|string|max:255',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:512',
            'hide_banner' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Optional for backwards compatibility: refuse when the page changed since it was read.
        if ($request->filled('expected_updated_at')) {
            try {
                Versioning::assertCurrent($page, $request->input('expected_updated_at'), 'Page');
            } catch (\App\Services\Mcp\McpException $e) {
                return response()->json($e->payload(), $e->status);
            }
        }

        // Editing a DB copy of a coded page would report success while nothing changes on the site.
        // Allowed only when the same request moves it to a free slug.
        $newSlug = $request->filled('slug') ? $this->slugFrom((string) $request->input('slug')) : null;
        $movingToFreeSlug = $newSlug !== null && !$this->isReservedSlug($newSlug) && !CodedPages::has($newSlug);
        if (($this->isReservedSlug((string) $page->slug) || CodedPages::isStaleCopy($page)) && !$movingToFreeSlug) {
            return response()->json([
                'success' => false,
                'message' => $this->liveNote($page),
                'live' => false,
                'slug' => $page->slug,
            ], 409);
        }

        if ($request->filled('title')) {
            $page->title = trim($request->input('title'));
        }
        $removed = [];
        $sectionNote = null;
        if ($request->has('content')) {
            $clean = HtmlSanitizer::clean((string) $request->input('content'));
            if ($bad = \App\Services\Mcp\Placeholders::unknown($clean['html'])) {
                return response()->json(['success' => false, 'message' => 'Unknown placeholder(s): ' . implode(', ', $bad), 'unknown_placeholders' => $bad], 422);
            }
            $removed = $clean['removed'];
            $page->content = $clean['html'];
            if ($page->isDirty('content') && Sections::active($page)->count() > 1) {
                $sectionNote = 'content replaced the whole page, so its sections became one html section (the earlier ones are in the trash). Use the section tools to edit one part of a page.';
            }
        }
        if ($request->has('status') && in_array((string) $request->input('status'), ['0', '1'], true)) {
            $page->status = (int) $request->input('status');
        }
        if ($newSlug !== null && $newSlug !== $page->slug) {
            $slugBase = $newSlug !== '' ? $newSlug : 'page-' . Carbon::now()->format('YmdHis');
            if (CodedPages::has($slugBase)) {
                return response()->json([
                    'success' => false,
                    'message' => 'A page cannot be renamed onto the coded page ' . CodedPages::path($slugBase) . '. Use create_page with that slug to take it over.',
                    'reserved_slug' => $slugBase,
                ], 422);
            }
            if ($this->isReservedSlug($slugBase)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Slug is reserved by an existing static site route. Coded pages a CMS page may replace: '
                        . implode(', ', $this->takeoverSlugs()) . '.',
                    'reserved_slug' => $slugBase,
                    'cms_editable_slugs' => $this->takeoverSlugs(),
                ], 422);
            }
            $page->slug = $this->uniqueSlug($slugBase, (int) $page->id);
            if ($page->replaces_coded) {
                $page->replaces_coded = false;
            }
        }
        if ($request->has('meta_title')) {
            $page->meta_title = $request->input('meta_title') ?: null;
        }
        if ($request->has('meta_description')) {
            $page->meta_description = $request->input('meta_description') ?: null;
        }
        if ($request->exists('hide_banner')) {
            $page->hide_banner = $this->parseBoolish($request->input('hide_banner'));
        } elseif ($request->has('content') && !$page->hide_banner) {
            // If still using default banner mode, auto-enable when new content has a hero.
            if ($page->contentStartsWithHero()) {
                $page->hide_banner = true;
            }
        }

        $contentChanged = $page->isDirty('content');
        $page->save();
        if ($contentChanged) {
            Sections::replaceWithContent($page, (string) $page->content);
        }

        return response()->json(array_merge([
            'success' => true,
            'message' => 'Page updated successfully',
            'page' => $this->formatPage($page->fresh(), true),
        ], $removed ? ['sanitized_removed' => $removed] : [], $sectionNote ? ['note' => $sectionNote] : []));
    }

    public function destroy(Request $request, $idOrSlug)
    {
        $confirm = filter_var($request->input('confirm', false), FILTER_VALIDATE_BOOLEAN);
        if (!$confirm && $request->input('confirm') !== 1 && $request->input('confirm') !== '1') {
            return response()->json([
                'success' => false,
                'message' => 'Soft delete requires confirm=true.',
            ], 422);
        }

        $page = $this->findActivePage($idOrSlug);
        if (!$page) {
            return response()->json(['success' => false, 'message' => 'Page not found.'], 404);
        }

        $page->is_deleted = 1;
        $page->save();

        return response()->json([
            'success' => true,
            'message' => 'Page soft-deleted.',
            'page' => $this->formatPage($page->fresh(), false),
        ]);
    }

    public function formatPage(Page $page, bool $includeContent): array
    {
        $rawStatus = (int) $page->getRawOriginal('status');

        $data = [
            'id' => $page->id,
            'title' => $page->title,
            'slug' => $page->slug,
            'status' => $rawStatus,
            'status_label' => $rawStatus === 1 ? 'Published' : 'Draft',
            'url' => url(CodedPages::path((string) $page->slug)),
            'live' => $this->isLive($page),
            'live_note' => $this->liveNote($page),
            'meta_title' => $page->meta_title,
            'meta_description' => $page->meta_description,
            'hide_banner' => (bool) $page->hide_banner,
            'banner_hidden' => $page->shouldHideBanner(),
            'full_bleed' => $page->shouldHideBanner(),
            'created_at' => optional($page->created_at)->toDateTimeString(),
            'updated_at' => optional($page->updated_at)->toDateTimeString(),
        ];

        if ($includeContent) {
            $data['content'] = $page->content;
        }

        return $data;
    }

    /**
     * Accept true/false, 1/0, "true"/"false", "yes"/"no" from MCP clients.
     */
    private function parseBoolish($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed !== null) {
            return $parsed;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function findActivePage($idOrSlug): ?Page
    {
        $q = Page::query()->active();
        if (is_numeric($idOrSlug)) {
            return $q->where('id', (int) $idOrSlug)->first();
        }

        return $q->where('slug', CodedPages::normalize((string) $idOrSlug))->first();
    }

    private function uniqueSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = $base;
        $i = 2;
        while (
            Page::query()
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base . '-' . $i;
            $i++;
        }

        return $slug;
    }

    /**
     * Slugs owned by existing static Blade / app routes — never override these.
     */
    public function isReservedSlug(string $slug): bool
    {
        $slug = strtolower(trim($slug, '/'));

        return in_array($slug, $this->reservedSlugs(), true);
    }

    /**
     * @return list<string>
     */
    public function reservedSlugs(): array
    {
        return array_merge([
            '',
            'admin',
            'api',
            'login',
            'logout',
            'register',
            'password',
            'storage',
            'sanctum',
            'horizon',
            'telescope',
            'sitemap.xml',
            'robots.txt',
            'notify',
            'shop',
            'product-details',
            'product-detail',
            'booking',
            'blogs',
            'blog-details',
            'thank-you',
            'cart',
            'checkout',
            'test',
            'inquiry',
            'save-lead',
            'get-cities',
            'get-locations',
            'get-warehouse',
            'get-storageunit',
            'country-wise',
            'send',
            'apply-coupon',
            'clear',
            'remove',
            'update-cart',
            'save-order',
            'redirectPaymentRef',
            'sign-contract',
            'upload-estimate-documents',
            'mcp-upload',
        ], array_values(array_filter(
            \App\Support\LocationPages::slugs(),
            static fn (string $slug) => !\App\Support\LocationPages::isCmsEditable($slug)
        )));
    }

    /**
     * Whether visitors see this page. A slug served by a coded route never shows the DB page.
     */
    private function isLive(Page $page): bool
    {
        return (int) $page->getRawOriginal('status') === 1
            && !$this->isReservedSlug((string) $page->slug)
            && !CodedPages::isStaleCopy($page);
    }

    private function liveNote(Page $page): string
    {
        $slug = (string) $page->slug;
        if ($this->isReservedSlug($slug)) {
            return '/' . $slug . ' is a coded page in the site\'s templates, so this DB copy is NOT shown on the site '
                . 'and edits to it will not go live. That page has to be changed in the code.';
        }
        if (CodedPages::isStaleCopy($page)) {
            return 'This is an old DB copy of the coded page ' . CodedPages::path($slug) . ' and is NOT shown on the site. '
                . 'To edit that page, call create_page with slug "' . $slug . '" and no content: it copies the live page into a new draft.';
        }
        if (CodedPages::takesOver($page)) {
            return (int) $page->getRawOriginal('status') === 1
                ? 'Published: this page replaces the coded ' . CodedPages::path($slug) . ' page on the live site.'
                : 'Draft: the coded ' . CodedPages::path($slug) . ' page stays live until this page is published (status=1).';
        }

        return (int) $page->getRawOriginal('status') === 1 ? 'Published and live.' : 'Draft: not visible on the site.';
    }
}
