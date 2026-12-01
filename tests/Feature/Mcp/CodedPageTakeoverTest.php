<?php

namespace Tests\Feature\Mcp;

use App\Models\Page;
use App\Models\PageSection;
use App\Services\Mcp\Components;
use App\Services\Mcp\Html;
use App\Services\Mcp\HtmlSanitizer;
use App\Services\Mcp\PageFetcher;
use App\Support\CodedPages;

class CodedPageTakeoverTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Start without CMS pages on the coded URLs (rolled back after each test).
        Page::query()->whereIn('slug', CodedPages::slugs())->get()->each(
            fn (Page $p) => $p->forceFill(['slug' => 'before-test-' . $p->id, 'status' => 0])->save()
        );
    }

    public function test_every_coded_page_copy_renders_like_the_coded_page(): void
    {
        foreach (CodedPages::slugs() as $slug) {
            $path = CodedPages::path($slug);
            $before = $this->snapshot($path);

            $created = $this->ok('create_page', ['slug' => $path === '/' ? '/' : $slug]);
            $this->assertSame($slug, $created['page']['slug']);
            $this->assertFalse($created['page']['live'], $slug);
            $this->assertSame($before, $this->snapshot($path), $slug . ': a draft must not change the site');

            $this->ok('update_page', ['slug' => $slug, 'status' => 1]);
            $page = Page::query()->active()->where('slug', $slug)->firstOrFail();
            $after = $this->snapshot($path);

            foreach ($before as $key => $value) {
                $this->assertSame($value, $after[$key], $slug . ': ' . $key);
            }

            $sections = PageSection::query()->where('page_id', $page->id)->active()->get();
            $this->assertGreaterThan(0, $sections->count(), $slug);
            foreach ($sections as $s) {
                if ($s->type === 'component') {
                    $this->assertSame((array) $s->attrs, Components::validateAttrs($s->component, (array) $s->attrs), $slug);
                } else {
                    // Nothing a later edit would strip.
                    $this->assertSame([], HtmlSanitizer::clean($s->html)['removed'], $slug . ' section ' . $s->name);
                    $this->assertStringNotContainsString('sk-component', $s->html, $slug);
                    $this->assertStringNotContainsString(url('/') . '/', $s->html, $slug);
                }
            }
        }
    }

    public function test_homepage_changes_go_live_only_after_publishing(): void
    {
        $this->ok('create_page', ['slug' => 'home']);
        $sections = collect($this->ok('get_page_sections', ['page_slug' => 'home'])['sections']);
        $hero = $sections->first(fn ($s) => str_contains($s['content'] ?? '', '<h1>'));
        $this->ok('update_page_section', [
            'section_id' => $hero['id'],
            'expected_updated_at' => $hero['updated_at'],
            'find' => 'Self Storage Solutions Across',
            'replace' => 'Storage Units Across',
        ]);
        $form = $sections->first(fn ($s) => ($s['component'] ?? '') === 'quote_form');
        $this->ok('update_page_section', [
            'section_id' => $form['id'],
            'expected_updated_at' => $form['updated_at'],
            'attrs' => ['storage_options' => 'Furniture Storage|Box Storage', 'default_storage' => 'Box Storage'],
        ]);

        $this->get('/')->assertOk()->assertDontSee('Storage Units Across');
        $this->ok('update_page', ['slug' => '/', 'status' => 1, 'meta_title' => 'MCP home title']);

        $this->get('/')->assertOk()
            ->assertSee('Storage Units Across')
            ->assertSee('<title>MCP home title</title>', false)
            ->assertSee('<option value="Box Storage" selected>Box Storage</option>', false);
        $this->get('/home')->assertRedirect('/');
        $this->assertSame('db_page', collect(app(\App\Services\Mcp\SiteCrawler::class)->inventory())->firstWhere('path', '/')['kind']);
        $this->assertStringNotContainsString('/home</loc>', $this->get('/sitemap.xml')->getContent());
        $this->assertSame('db_page', $this->ok('get_page_outline', ['slug' => '/'])['kind']);

        $this->fails('create_page', ['slug' => '/']);
        $this->ok('delete_page', ['slug' => 'home', 'confirm' => true]);
        $this->get('/')->assertOk()->assertSee('Self Storage Solutions Across')->assertDontSee('Storage Units Across');

        // Starting again after a delete keeps the same slug.
        $this->assertSame('home', $this->ok('create_page', ['slug' => '/'])['page']['slug']);
    }

    public function test_an_old_db_copy_never_replaces_the_coded_page(): void
    {
        $old = $this->makePage(['slug' => 'office-storage', 'status' => 1, 'content' => '<p>OLD OFFICE COPY</p>']);

        $this->get('/office-storage')->assertOk()->assertDontSee('OLD OFFICE COPY');
        $listed = collect($this->ok('list_pages', ['limit' => 50])['pages'])->firstWhere('id', $old->id);
        $this->assertFalse($listed['live']);
        $this->fails('update_page', ['slug' => 'office-storage', 'title' => 'Changed']);
        $this->fails('get_page_sections', ['page_slug' => 'office-storage']);

        $created = $this->ok('create_page', ['slug' => 'office-storage']);
        $this->assertSame('office-storage', $created['page']['slug']);
        $old->refresh();
        $this->assertSame('office-storage-old-' . $old->id, $old->slug);
        $this->assertSame(0, (int) $old->getRawOriginal('status'));
    }

    public function test_own_content_can_replace_a_coded_page_and_other_routes_stay_closed(): void
    {
        $this->ok('create_page', ['slug' => 'about-us', 'title' => 'About', 'content' => '<p>NEW ABOUT TEXT</p>', 'status' => 1]);
        $this->get('/about-us')->assertOk()->assertSee('NEW ABOUT TEXT');

        $this->fails('create_page', ['slug' => 'booking', 'title' => 'Booking', 'content' => '<p>Replacing the booking page</p>']);
        $this->fails('create_page', ['slug' => 'brand-new-page']);
        $other = $this->makePage();
        $this->fails('update_page', ['slug' => $other->slug, 'new_slug' => 'personal-storage']);
    }

    /** What a visitor and a search engine get, without whitespace and per-request values. */
    private function snapshot(string $path): array
    {
        $fetched = PageFetcher::fetch($path);
        $this->assertSame(200, $fetched['status'], $path);
        $main = preg_replace('/(name="_token" value=")[^"]*"/', '$1"', $fetched['main']);
        $main = str_replace(url('/') . '/', '/', $main);
        $main = str_replace('"' . url('/') . '"', '"/"', $main);

        preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $main, $scripts);
        $scripts = array_map(fn ($s) => preg_replace('/\s+/', '', $s), $scripts[1]);
        sort($scripts);
        $visible = preg_replace(['#<(script|style)\b[^>]*>.*?</\1>#is', '/<!--.*?-->/s'], ' ', $main);
        preg_match_all('#<[a-zA-Z][^>]*>#', $visible, $tags);
        $meta = Html::meta($fetched['html']);
        preg_match_all('/"@type":\s*"([A-Za-z]+)"/', $fetched['html'], $types);
        $types = $types[1];
        sort($types);
        preg_match_all('/<link\b[^>]*rel="(?:stylesheet|preload|dns-prefetch|canonical)"[^>]*>/i', $fetched['html'], $links);

        return [
            'text' => trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $visible)))),
            'tags' => array_map(fn ($t) => preg_replace('/\s+/', ' ', $t), $tags[0]),
            'scripts' => $scripts,
            'title' => $meta['title'],
            'description' => $meta['description'],
            'schema' => $types,
            'links' => str_replace(url('/'), '', $links[0]),
        ];
    }
}
