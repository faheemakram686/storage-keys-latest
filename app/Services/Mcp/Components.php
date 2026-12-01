<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\Log;

/**
 * Components a page section can hold. They are stored in pages.content as a marker
 * (<!--sk-component:name {json attrs}-->) and rendered at display time by ContentRenderer,
 * so forms get a fresh CSRF token and shared partials stay in one place.
 */
class Components
{
    public static function definitions(): array
    {
        return [
            'quote_form' => [
                'description' => 'The site\'s free-quote form (same as on the service pages). Sends an inquiry to the sales team.',
                'view' => 'ui.partials.inquiry-form',
                'attrs' => [
                    'variant' => ['type' => 'string', 'enum' => ['hero', 'simple', 'business', 'warehouse', 'contact'], 'description' => 'Which fields show. Default hero.', 'var' => 'variant'],
                    'title' => ['type' => 'string', 'description' => 'Form heading. Default "Get a Free Quote".', 'var' => 'title'],
                    'subtitle' => ['type' => 'string', 'var' => 'subtitle'],
                    'submit_label' => ['type' => 'string', 'description' => 'Button text.', 'var' => 'submitLabel'],
                    'default_storage' => ['type' => 'string', 'description' => 'Preselected storage type, e.g. "Personal Storage".', 'var' => 'defaultStorage'],
                    'source' => ['type' => 'string', 'description' => 'Lead source label saved with the inquiry.', 'var' => 'source'],
                    'storage_options' => ['type' => 'options', 'description' => 'Storage type choices, separated by |. Use "value=Label" when the label differs. Empty: the standard list.', 'var' => 'storageOptions'],
                    'storing_options' => ['type' => 'options', 'description' => '"What are you storing?" choices (business and warehouse variants), separated by |.', 'var' => 'storingOptions'],
                    'note' => ['type' => 'html', 'description' => 'Small line under the button; links allowed.', 'var' => 'noteHtml'],
                    'compact' => ['type' => 'string', 'enum' => ['0', '1'], 'description' => '1: fields in two columns.', 'var' => 'compact'],
                    'show_storage_select' => ['type' => 'string', 'enum' => ['0', '1'], 'description' => '0: no storage type field (default_storage is sent).', 'var' => 'showStorageSelect'],
                    'show_items_field' => ['type' => 'string', 'enum' => ['0', '1'], 'description' => 'Hidden items field used by the page\'s item picker.', 'var' => 'showItemsField'],
                    'form_class' => ['type' => 'string', 'description' => 'CSS class of the form (design).', 'var' => 'formClass'],
                    'field_class' => ['type' => 'string', 'description' => 'CSS class of a field (design).', 'var' => 'fieldClass'],
                    'row_class' => ['type' => 'string', 'description' => 'CSS class of a field row (design).', 'var' => 'rowClass'],
                    'submit_class' => ['type' => 'string', 'description' => 'CSS classes of the button (design).', 'var' => 'submitClass'],
                ],
            ],
            'shop_products' => [
                'description' => 'The homepage packing-supplies product cards (from the shop).',
                'view' => 'ui.partials.home-products',
                'attrs' => [],
            ],
            'faq_list' => [
                'description' => 'The published FAQs of this page (create_faq with this page in page_slugs) as an accordion. With it on the page, FAQ changes also update the FAQPage schema of the page.',
                'render' => 'faqList',
                'attrs' => [
                    'page' => ['type' => 'string', 'description' => 'Show the FAQs of another page slug (default: this page).', 'var' => 'page'],
                    'title' => ['type' => 'string', 'description' => 'Heading above the list (H2). Default "Frequently Asked Questions".', 'var' => 'title'],
                ],
            ],
            'testimonials' => [
                'description' => 'Published customer reviews (create_testimonial). No review schema is output.',
                'render' => 'testimonials',
                'attrs' => [
                    'limit' => ['type' => 'string', 'description' => 'How many to show (default 6).', 'var' => 'limit'],
                    'title' => ['type' => 'string', 'description' => 'Heading (H2). Default "What Our Customers Say".', 'var' => 'title'],
                ],
            ],
            'pricing_table' => [
                'description' => 'Published pricing plans (create_pricing_plan) as cards. Plans without a price show "Ask for a quote".',
                'render' => 'pricingTable',
                'attrs' => [
                    'plans' => ['type' => 'string', 'description' => 'Comma-separated plan slugs to show (default: all published).', 'var' => 'plans'],
                    'title' => ['type' => 'string', 'description' => 'Heading (H2). Default "Storage Unit Prices".', 'var' => 'title'],
                ],
            ],
            'explore_more' => [
                'description' => 'The "Explore More" internal-links block (related services and guides) used above the FAQ on service pages.',
                'view' => 'ui.partials.explore-more',
                'attrs' => [
                    'page' => ['type' => 'string', 'description' => 'Which page\'s link set to show, e.g. "personal-storage" or "self-storage-dubai".', 'var' => 'page', 'required' => true],
                ],
            ],
        ];
    }

    /** "Moving=Moving / Temporary|Car Storage" → [value => label] */
    private static function options(string $text): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode('|', $text)), 'strlen') as $item) {
            [$value, $label] = array_pad(explode('=', $item, 2), 2, null);
            $out[trim($value)] = trim($label ?? $value);
        }

        return $out;
    }

    public static function get(string $name): array
    {
        $defs = self::definitions();
        if (!isset($defs[$name])) {
            throw new McpException('Unknown component "' . $name . '". Use list_components.', 422, ['components' => array_keys($defs)]);
        }

        return $defs[$name];
    }

    /**
     * Keep only known attributes; refuse unknown ones and bad enum values.
     */
    public static function validateAttrs(string $name, array $attrs): array
    {
        $def = self::get($name);
        $clean = [];
        foreach ($attrs as $key => $value) {
            if (!isset($def['attrs'][$key])) {
                throw new McpException('Component ' . $name . ' has no attribute "' . $key . '".', 422, ['attrs' => array_keys($def['attrs'])]);
            }
            if (!is_scalar($value)) {
                throw new McpException('Attribute ' . $key . ' must be text.', 422);
            }
            $value = ($def['attrs'][$key]['type'] ?? '') === 'html'
                ? trim(HtmlSanitizer::clean((string) $value)['html'])
                : trim(strip_tags((string) $value));
            $enum = $def['attrs'][$key]['enum'] ?? null;
            if ($enum && !in_array($value, $enum, true)) {
                throw new McpException('Attribute ' . $key . ' must be one of: ' . implode(', ', $enum) . '.', 422);
            }
            $clean[$key] = $value;
        }
        foreach ($def['attrs'] as $key => $spec) {
            if (!empty($spec['required']) && ($clean[$key] ?? '') === '') {
                throw new McpException('Component ' . $name . ' needs attribute "' . $key . '".', 422);
            }
        }

        return $clean;
    }

    public static function marker(string $name, array $attrs): string
    {
        return '<!--sk-component:' . $name . ' ' . json_encode((object) $attrs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '-->';
    }

    public static function render(string $name, array $attrs, ?int $pageId = null): string
    {
        $defs = self::definitions();
        if (!isset($defs[$name])) {
            return '';
        }
        $vars = [];
        foreach ($attrs as $key => $value) {
            $spec = $defs[$name]['attrs'][$key] ?? null;
            if ($spec === null) {
                continue;
            }
            if ($spec['type'] === 'options') {
                $value = self::options((string) $value);
                if (!$value) {
                    continue;
                }
            }
            $vars[$spec['var']] = $value;
        }

        try {
            if (isset($defs[$name]['render'])) {
                return BusinessBlocks::{$defs[$name]['render']}($vars, $pageId);
            }

            return view($defs[$name]['view'], $vars)->render();
        } catch (\Throwable $e) {
            Log::warning('MCP component render failed', ['component' => $name, 'error' => $e->getMessage()]);

            return '';
        }
    }
}
