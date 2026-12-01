<?php

namespace App\Services\Mcp;

use App\Models\Page;
use App\Models\PageSection;
use App\Support\CodedPages;

/**
 * Reads a coded (Blade) page so the CMS can take it over:
 *  - parts() renders the view and splits it into the page body and the things that stay in code
 *    (wrapper element, scripts, preload and CSS links);
 *  - import() turns that body into page sections that look exactly like the coded page.
 *
 * While rendering here, dynamic partials (quote form, Explore More, home products) print a
 * component marker instead of their HTML, so they keep working on the CMS page.
 */
class CodedPageSnapshot
{
    private static bool $exporting = false;

    private const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private const SCRIPT = '#<script\b(?![^>]*application/ld\+json)[^>]*>.*?</script>#is';

    public static function exporting(): bool
    {
        return self::$exporting;
    }

    /**
     * quote_form attributes that reproduce the form a coded page includes: only what differs
     * from the partial's own defaults.
     */
    public static function quoteAttrs(array $vars): array
    {
        $defaults = [
            'variant' => ['variant', 'hero'],
            'title' => ['title', 'Get a Free Quote'],
            'subtitle' => ['subtitle', null],
            'submit_label' => ['submitLabel', 'Get My Free Quote'],
            'default_storage' => ['defaultStorage', null],
            'source' => ['source', 'website'],
            'note' => ['noteHtml', null],
            'form_class' => ['formClass', 'sk-quote'],
            'field_class' => ['fieldClass', 'sk-field'],
            'row_class' => ['rowClass', 'sk-frow'],
            'submit_class' => ['submitClass', 'sk-btn sk-btn-primary'],
        ];
        $attrs = [];
        foreach ($defaults as $attr => [$var, $default]) {
            $value = $vars[$var] ?? $default;
            if ($value !== $default && $value !== null) {
                $attrs[$attr] = (string) $value;
            }
        }
        foreach (['compact' => ['compact', false], 'show_storage_select' => ['showStorageSelect', true], 'show_items_field' => ['showItemsField', false]] as $attr => [$var, $default]) {
            if ((bool) ($vars[$var] ?? $default) !== $default) {
                $attrs[$attr] = $default ? '0' : '1';
            }
        }
        $standard = ['Personal Storage', 'Business Storage', 'Warehouse Storage', 'Climate Controlled Storage', 'Moving', 'Luggage Storage', 'Car Storage'];
        if (!empty($vars['storageOptions']) && $vars['storageOptions'] !== array_combine($standard, $standard)) {
            $attrs['storage_options'] = self::optionsText($vars['storageOptions']);
        }
        if (!empty($vars['storingOptions'])) {
            $attrs['storing_options'] = self::optionsText($vars['storingOptions']);
        }

        return $attrs;
    }

    /** ['Moving' => 'Moving / Temporary'] → "Moving=Moving / Temporary|..." */
    private static function optionsText(array $options): string
    {
        $out = [];
        foreach ($options as $value => $label) {
            $out[] = (string) $value === (string) $label ? $label : $value . '=' . $label;
        }

        return implode('|', $out);
    }

    /**
     * @return array{open: string, close: string, body: string, scripts: string, preload: string, css: string,
     *               headExtra: string, javascriptWork: string, footerInsert: string, metaTitle: string, metaDescription: string}
     */
    public static function parts(string $slug): array
    {
        $view = CodedPages::views()[$slug] ?? null;
        if (!$view) {
            throw new McpException('"' . $slug . '" is not a coded page the CMS can take over.', 422);
        }

        $was = self::$exporting;
        self::$exporting = true;
        try {
            $sections = view($view)->renderSections();
        } finally {
            self::$exporting = $was;
        }

        $content = (string) ($sections['content'] ?? '');
        preg_match_all(self::SCRIPT, $content, $m);
        $scripts = implode("\n", $m[0]);
        $content = trim(preg_replace(self::SCRIPT, '', $content));
        [$open, $body, $close] = self::unwrap($content);

        $meta = static fn (string $key) => trim(html_entity_decode((string) ($sections[$key] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return [
            'open' => $open,
            'close' => $close,
            'body' => $body,
            'scripts' => $scripts,
            'preload' => (string) ($sections['preload'] ?? ''),
            'css' => (string) ($sections['css'] ?? ''),
            'headExtra' => (string) ($sections['headExtra'] ?? ''),
            'javascriptWork' => (string) ($sections['javascriptWork'] ?? ''),
            'footerInsert' => (string) ($sections['footerInsert'] ?? ''),
            'metaTitle' => $meta('metaTitle'),
            'metaDescription' => $meta('metaDescription'),
        ];
    }

    /** What a takeover page starts with: title (the H1), meta and schema of the coded page. */
    public static function meta(array $parts, string $slug): array
    {
        $h1 = null;
        foreach (Html::headings($parts['body']) as $heading) {
            if ($heading['level'] === 1) {
                $h1 = $heading['text'];
                break;
            }
        }

        $nodes = [];
        preg_match_all('#<script\b[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $parts['headExtra'], $m);
        foreach ($m[1] as $json) {
            $data = json_decode(trim($json), true);
            if (!is_array($data)) {
                continue;
            }
            foreach ($data['@graph'] ?? [$data] as $node) {
                unset($node['@context']);
                $nodes[] = $node;
            }
        }

        return [
            'title' => mb_substr($h1 ?: ucwords(str_replace('-', ' ', $slug)), 0, 255),
            'meta_title' => mb_substr($parts['metaTitle'], 0, 255) ?: null,
            'meta_description' => mb_substr($parts['metaDescription'], 0, 512) ?: null,
            'schema_nodes' => $nodes,
        ];
    }

    /** Create the sections of a new takeover page from the coded page and set its content. */
    public static function import(Page $page, array $parts): void
    {
        $position = 0;
        foreach (self::split(self::relativeUrls($parts['body'])) as $chunk) {
            // A block that is only a component (plus comments) becomes a component section of its own.
            $alone = trim(preg_replace('/<!--(?!sk-component:).*?-->/s', '', $chunk['html']));
            if (preg_match('/^<!--sk-component:([a-z_]+) (\{.*?\})-->$/s', $alone, $m)) {
                Sections::create($page, [
                    'type' => 'component',
                    'component' => $m[1],
                    'attrs' => json_decode($m[2], true) ?: [],
                    'name' => 'Component: ' . $m[1],
                    'position' => ++$position,
                ]);
                continue;
            }

            $section = Sections::create($page, [
                'type' => 'html',
                'name' => $chunk['name'] ?: Sections::guessName($chunk['html'], null, $position + 1),
                'html' => $chunk['html'],
                'position' => ++$position,
            ]);

            // Components inside the block: a hidden component section shown through {{embed:id}}.
            $embedded = 0;
            $html = preg_replace_callback(ContentRenderer::MARKER, function (array $m) use ($page, &$position, &$embedded) {
                $component = Sections::create($page, [
                    'type' => 'component',
                    'component' => $m[1],
                    'attrs' => json_decode($m[2], true) ?: [],
                    'name' => 'Component: ' . $m[1] . ' (embedded)',
                    'is_visible' => false,
                    'position' => ++$position,
                ]);
                $embedded++;

                return '{{embed:' . $component->id . '}}';
            }, $chunk['html']);
            if ($embedded) {
                $section->html = $html;
                $section->save();
            }
        }

        $page->content = Sections::build(Sections::active($page));
        $page->save();
        SiteCache::touch();
    }

    /** Links and images to this site are stored without the host. */
    private static function relativeUrls(string $html): string
    {
        $root = parse_url(url('/'));
        $origin = ($root['scheme'] ?? 'https') . '://' . ($root['host'] ?? '') . (isset($root['port']) ? ':' . $root['port'] : '');

        return str_replace([$origin . '/', '"' . $origin . '"'], ['/', '"/"'], $html);
    }

    /**
     * When the whole body sits in one <div>, return [its opening tag, inner HTML, closing tag].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function unwrap(string $html): array
    {
        $elements = self::topLevel($html);
        if (count($elements) !== 1) {
            return ['', $html, ''];
        }
        [$start, $end, $tag] = $elements[0];
        $outside = substr($html, 0, $start) . substr($html, $end);
        if ($tag !== 'div' || trim(preg_replace('/<!--.*?-->/s', '', $outside)) !== '') {
            return ['', $html, ''];
        }
        $element = substr($html, $start, $end - $start);
        if (!preg_match('/^<div\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>/', $element, $m) || !str_ends_with($element, '</div>')) {
            return ['', $html, ''];
        }

        return [$m[0], trim(substr($element, strlen($m[0]), -6)), '</div>'];
    }

    /**
     * One chunk per top-level element, with the comments before it; a comment names the chunk.
     *
     * @return list<array{name: ?string, html: string}>
     */
    private static function split(string $html): array
    {
        $chunks = [];
        $from = 0;
        foreach (self::topLevel($html) as [, $end]) {
            $piece = trim(substr($html, $from, $end - $from));
            $name = null;
            if (preg_match('/^<!--(?!sk-component:)[\s=\-]*([^<>]*?)[\s=\-]*-->/', $piece, $m) && $m[1] !== '') {
                $name = mb_substr(ucwords(mb_strtolower($m[1])), 0, 120);
            }
            $chunks[] = ['name' => $name, 'html' => $piece];
            $from = $end;
        }
        $rest = trim(substr($html, $from));
        if ($rest !== '') {
            // Trailing component markers are blocks of their own; other leftovers stay with the last block.
            if (!$chunks || str_contains($rest, '<!--sk-component:')) {
                $chunks[] = ['name' => null, 'html' => $rest];
            } else {
                $chunks[count($chunks) - 1]['html'] .= "\n" . $rest;
            }
        }

        // A component marker printed between two elements was attached to the second one: give it its own block.
        $out = [];
        foreach ($chunks as $chunk) {
            while (preg_match('/^((?:\s*<!--(?!sk-component:).*?-->)*\s*<!--sk-component:[a-z_]+ \{.*?\}-->)\s*(.+)$/s', $chunk['html'], $m)) {
                $out[] = ['name' => null, 'html' => trim($m[1])];
                $chunk = ['name' => null, 'html' => trim($m[2])];
            }
            $out[] = $chunk;
        }

        return $out;
    }

    /**
     * Byte ranges of the elements that are not inside another element.
     *
     * @return list<array{0: int, 1: int, 2: string}> start, end, tag name
     */
    private static function topLevel(string $html): array
    {
        $pattern = '#<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>|<(/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>#s';
        preg_match_all($pattern, $html, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $elements = [];
        $stack = [];
        $start = 0;
        foreach ($tokens as $t) {
            [$full, $offset] = $t[0];
            if (str_starts_with($full, '<!--')) {
                continue;
            }
            if (!empty($t[1][0])) { // a whole <script> or <style>
                if (!$stack) {
                    $elements[] = [$offset, $offset + strlen($full), strtolower($t[1][0])];
                }
                continue;
            }
            $tag = strtolower($t[3][0]);
            if ($t[2][0] === '/') {
                $open = array_keys($stack, $tag, true);
                if (!$open) {
                    continue; // stray closing tag, ignored as browsers do
                }
                $stack = array_slice($stack, 0, end($open));
                if (!$stack) {
                    $elements[] = [$start, $offset + strlen($full), $tag];
                }
                continue;
            }
            if (in_array($tag, self::VOID_TAGS, true) || str_ends_with(rtrim($t[4][0]), '/')) {
                if (!$stack) {
                    $elements[] = [$offset, $offset + strlen($full), $tag];
                }
                continue;
            }
            if (!$stack) {
                $start = $offset;
            }
            $stack[] = $tag;
        }
        if ($stack) { // an element left open runs to the end
            $elements[] = [$start, strlen($html), $stack[0]];
        }

        return $elements;
    }
}
