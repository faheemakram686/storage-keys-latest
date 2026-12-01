<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\McpException;
use App\Services\Mcp\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Streamable HTTP MCP endpoint for Claude.ai custom connectors.
 * Protocol: https://modelcontextprotocol.io/specification/2025-03-26/basic/transports
 *
 * Phase 1 adds blog CRUD + site/media tools without removing create_blog / list_blogs.
 */
class McpStreamController extends Controller
{
    private const PROTOCOL_VERSION = '2025-03-26';

    public function handle(Request $request)
    {
        if ($request->isMethod('DELETE')) {
            return response('', 405);
        }

        if ($request->isMethod('GET')) {
            return response('Method Not Allowed', 405);
        }

        $payload = $request->json()->all();
        if ($payload === []) {
            return response()->json([
                'jsonrpc' => '2.0',
                'error' => ['code' => -32700, 'message' => 'Parse error'],
                'id' => null,
            ], 400);
        }

        if (array_is_list($payload)) {
            $hasRequest = false;
            $responses = [];

            foreach ($payload as $message) {
                if (!is_array($message)) {
                    continue;
                }
                $result = $this->dispatchMessage($message);
                if ($result === null) {
                    continue;
                }
                $hasRequest = true;
                $responses[] = $result;
            }

            if (!$hasRequest) {
                return response('', 202);
            }

            return response()->json(count($responses) === 1 ? $responses[0] : $responses);
        }

        $result = $this->dispatchMessage($payload);
        if ($result === null) {
            return response('', 202);
        }

        return response()->json($result);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dispatchMessage(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if ($method === null && array_key_exists('result', $message)) {
            return null;
        }

        if (!is_string($method) || $method === '') {
            return $this->error($id, -32600, 'Invalid Request');
        }

        $isNotification = !array_key_exists('id', $message);

        try {
            switch ($method) {
                case 'initialize':
                    return $this->rpcResult($id, [
                        'protocolVersion' => self::PROTOCOL_VERSION,
                        'capabilities' => [
                            'tools' => new \stdClass(),
                        ],
                        'serverInfo' => [
                            'name' => 'storagekeys-blog',
                            'version' => '2.0.0',
                        ],
                        'instructions' => 'StorageKeys site MCP v2.0. Pages are coded (Blade) until the CMS takes them over. Content pages (' . $this->codedList() . '; slug "/" or "home" is the homepage): create_page with only the slug copies the live page into draft sections; edit them, then publish with update_page status=1. Location pages (' . $this->cmsEditableList() . '): create_page with the slug, a title and your content as a draft, then publish. Until published the coded page stays live. Shop, cart, checkout, booking and the blog list stay coded. DB pages (list_pages) are edited by section: get_page_sections, then update_page_section with expected_updated_at. Blog posts: create_blog/update_blog. Rules: read before you write (pass back updated_at as expected_updated_at); new content is a draft, publish only when the owner asks; sitewide and bulk tools preview until dry_run=false; deletes go to the trash (list_trash, restore_item; purge_item needs confirm=true); every change is in activity_log. HTML is sanitized, a page has one H1, use only known {{placeholders}} (get_settings). Never invent addresses, prices or reviews, and never add Review/AggregateRating schema for StorageKeys. Analytics tools (GA4, Search Console) return 503 until the Google credentials are set on the server.',
                    ]);

                case 'notifications/initialized':
                case 'notifications/cancelled':
                    return null;

                case 'ping':
                    return $this->rpcResult($id, new \stdClass());

                case 'tools/list':
                    return $this->rpcResult($id, [
                        'tools' => array_merge($this->toolDefinitions(), app(ToolRegistry::class)->definitions()),
                    ]);

                case 'tools/call':
                    $params = is_array($message['params'] ?? null) ? $message['params'] : [];
                    $name = (string) ($params['name'] ?? '');
                    $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

                    return $this->rpcResult($id, McpContext::as($name, fn () => $this->callTool($name, $arguments)));

                default:
                    if ($isNotification) {
                        return null;
                    }

                    return $this->error($id, -32601, 'Method not found: ' . $method);
            }
        } catch (\Throwable $e) {
            if ($isNotification) {
                return null;
            }

            return $this->rpcResult($id, [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Error: ' . $e->getMessage(),
                    ],
                ],
                'isError' => true,
            ]);
        }
    }

    /** The location slugs a CMS page may take over, for tool texts (always matches App\Support\LocationPages). */
    private function cmsEditableList(): string
    {
        return implode(', ', \App\Support\LocationPages::cmsEditableSlugs());
    }

    private function codedList(): string
    {
        return implode(', ', \App\Support\CodedPages::slugs());
    }

    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'list_blogs',
                'description' => 'List recent StorageKeys blogs from the database (newest first).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => 50,
                            'description' => 'How many blogs to return (default 10)',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'create_blog',
                'description' => 'Create a blog post. Defaults to draft (status=0). Pass image_url (external) OR image (filename from upload_media). Image is saved for drafts and published posts alike.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 255],
                        'description' => ['type' => 'string', 'minLength' => 20, 'description' => 'HTML or text body'],
                        'status' => ['type' => 'integer', 'enum' => [0, 1]],
                        'image_url' => ['type' => 'string', 'format' => 'uri', 'description' => 'External image URL, or local /storage/uploads/blog-images/... URL from upload_media'],
                        'image' => ['type' => 'string', 'description' => 'Filename returned by upload_media (preferred after upload_media)'],
                        'slug' => ['type' => 'string'],
                    ] + $this->blogSeoProperties(),
                    'required' => ['title', 'description'],
                ],
            ],
            [
                'name' => 'get_blog',
                'description' => 'Get one blog by numeric id or slug (includes full description).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Blog id'],
                        'slug' => ['type' => 'string', 'description' => 'Blog slug'],
                    ],
                ],
            ],
            [
                'name' => 'update_blog',
                'description' => 'Update an existing blog by id or slug. Only send fields to change. Image is independent of status.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'status' => ['type' => 'integer', 'enum' => [0, 1]],
                        'image_url' => ['type' => 'string', 'format' => 'uri'],
                        'image' => ['type' => 'string', 'description' => 'Filename from upload_media'],
                        'new_slug' => ['type' => 'string', 'description' => 'Optional new slug'],
                    ] + $this->blogSeoProperties(),
                ],
            ],
            [
                'name' => 'delete_blog',
                'description' => 'Soft-delete a blog (is_deleted=1). Requires confirm=true.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'confirm' => ['type' => 'boolean', 'description' => 'Must be true'],
                    ],
                    'required' => ['confirm'],
                ],
            ],
            [
                'name' => 'bulk_update_posts',
                'description' => 'Bulk update status for multiple blog ids. Requires confirm=true.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'minItems' => 1,
                            'maxItems' => 50,
                        ],
                        'status' => ['type' => 'integer', 'enum' => [0, 1]],
                        'confirm' => ['type' => 'boolean'],
                    ],
                    'required' => ['ids', 'status', 'confirm'],
                ],
            ],
            [
                'name' => 'search_content',
                'description' => 'Search blogs by title, slug, or description text.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'q' => ['type' => 'string', 'minLength' => 2],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                    'required' => ['q'],
                ],
            ],
            [
                'name' => 'get_site_info',
                'description' => 'Base URL, timezone, blog permalink pattern, sitemap URL.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'get_pages',
                'description' => 'List the coded (Blade) page URLs in the sitemap. Their content is in the code: read one with get_page_outline or audit_seo; edit DB pages and blog posts instead.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_pages',
                'description' => 'List DB CMS pages. Each has live/live_note: whether visitors see it. A published page made with create_page for a coded content page (' . $this->codedList() . ') or a location page (' . $this->cmsEditableList() . ') replaces that coded page; older DB copies of coded pages stay hidden.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                ],
            ],
            [
                'name' => 'get_page',
                'description' => 'Get one DB CMS page by id or slug (includes content).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'create_page',
                'description' => 'Create a DB CMS page. Defaults to draft (status=0). To edit a coded content page (' . $this->codedList() . '; slug "/" or "home" is the homepage) pass only slug: the live page is copied into sections with its title, meta and schema, and stays coded on the site until you publish with update_page status=1. Location pages (' . $this->cmsEditableList() . ') need title and content, then publish the same way. Any other new page needs title and content (the H1 comes from title unless content has its own hero; hide_banner=true renders HTML edge-to-edge). Slugs of other coded routes are refused.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 255],
                        'content' => ['type' => 'string', 'minLength' => 20, 'description' => 'HTML body'],
                        'status' => ['type' => 'integer', 'enum' => [0, 1]],
                        'slug' => ['type' => 'string'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'hide_banner' => [
                            'type' => 'boolean',
                            'description' => 'Set true to hide default title banner and allow full-width sections (like static service pages)',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'update_page',
                'description' => 'Update a DB CMS page by id or slug. Refused (409) for DB copies of coded pages, because those edits would never go live. Pass hide_banner=true to suppress default banner and use full-bleed content wrapper.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                        'status' => ['type' => 'integer', 'enum' => [0, 1]],
                        'new_slug' => ['type' => 'string'],
                        'expected_updated_at' => ['type' => 'string', 'description' => 'Optional: the page updated_at from your last read; refused (409) if it changed since'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'hide_banner' => [
                            'type' => 'boolean',
                            'description' => 'Set true to hide default title banner and render content full-bleed',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'delete_page',
                'description' => 'Soft-delete a DB CMS page (is_deleted=1). Requires confirm=true. Static Blade pages are never deleted.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'confirm' => ['type' => 'boolean'],
                    ],
                    'required' => ['confirm'],
                ],
            ],
            [
                'name' => 'get_sitemap',
                'description' => 'JSON sitemap entries (static pages + blogs + CMS pages) plus sitemap.xml URL.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_media',
                'description' => 'List recent files in storage/uploads/blog-images.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                ],
            ],
            [
                'name' => 'upload_media',
                'description' => 'Download an image from a public URL into blog-images and return filename + url. Then pass image=filename (or image_url=returned url) to create_blog/update_blog.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'image_url' => ['type' => 'string', 'format' => 'uri'],
                    ],
                    'required' => ['image_url'],
                ],
            ],
            [
                'name' => 'get_seo_meta',
                'description' => 'Get SEO meta for a blog (stored + resolved fallbacks).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'update_seo_meta',
                'description' => 'Update SEO meta fields (meta_title, meta_description, canonical_url, robots). Empty string clears.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'canonical_url' => ['type' => 'string', 'format' => 'uri'],
                        'robots' => ['type' => 'string', 'description' => 'e.g. index,follow or noindex'],
                    ],
                ],
            ],
            [
                'name' => 'get_schema',
                'description' => 'Get JSON-LD schema stored for a blog (null if none).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'update_schema',
                'description' => 'Set JSON-LD schema object for a blog. Pass schema=null to clear.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'schema' => ['description' => 'JSON-LD object/array, or null to clear'],
                        'schema_json' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'get_categories',
                'description' => 'List blog categories.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'create_category',
                'description' => 'Create a blog category.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'get_tags',
                'description' => 'List blog tags.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'create_tag',
                'description' => 'Create a blog tag.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'set_blog_taxonomies',
                'description' => 'Assign categories/tags to a blog (sync).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                        'category_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'category_slugs' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'tag_slugs' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ],
            [
                'name' => 'get_redirects',
                'description' => 'List URL redirects.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                ],
            ],
            [
                'name' => 'create_redirect',
                'description' => 'Create or update a URL redirect (from_path → to_url).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'from_path' => ['type' => 'string'],
                        'to_url' => ['type' => 'string'],
                        'status_code' => ['type' => 'integer', 'enum' => [301, 302, 307, 308]],
                        'is_active' => ['type' => 'boolean'],
                    ],
                    'required' => ['from_path', 'to_url'],
                ],
            ],
            [
                'name' => 'delete_redirect',
                'description' => 'Delete a redirect by id. Requires confirm=true.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'confirm' => ['type' => 'boolean'],
                    ],
                    'required' => ['id', 'confirm'],
                ],
            ],
            [
                'name' => 'get_internal_links',
                'description' => 'Build internal link edges from blog HTML and list orphan blogs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                ],
            ],
            [
                'name' => 'check_broken_links',
                'description' => 'HTTP-check a limited sample of links found in recent blogs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30],
                    ],
                ],
            ],
            [
                'name' => 'audit_content',
                'description' => 'Flag thin content, missing SEO meta, duplicate titles, similar-title cannibalization.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'validate_sitemap_robots',
                'description' => 'Validate sitemap.xml reachability and robots.txt Sitemap directive.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_stale_posts',
                'description' => 'List blogs not reviewed within N days (default 180).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'minimum' => 30, 'maximum' => 730],
                    ],
                ],
            ],
            [
                'name' => 'mark_blog_reviewed',
                'description' => 'Set last_reviewed_at=now for a blog.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'slug' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'get_analytics_summary',
                'description' => 'Google Analytics 4 totals (users, sessions, views, engagement) for a period, with the period before it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => ['type' => 'string', 'description' => 'Days back, e.g. 7d, 28d (default), 90d'],
                    ],
                ],
            ],
            [
                'name' => 'get_top_pages',
                'description' => 'Most viewed pages from Google Analytics 4.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                        'period' => ['type' => 'string', 'description' => 'Days back, default 28d'],
                    ],
                ],
            ],
            [
                'name' => 'get_search_queries',
                'description' => 'Google Search Console clicks, impressions, CTR and average position. For cannibalisation use group_by=query_page (every query with each page that ranks for it).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                        'period' => ['type' => 'string', 'description' => 'Days back, default 28d'],
                        'group_by' => ['type' => 'string', 'enum' => ['query', 'page', 'query_page'], 'description' => 'Default query'],
                        'query' => ['type' => 'string', 'description' => 'Only queries containing this text'],
                        'page' => ['type' => 'string', 'description' => 'Only pages whose URL contains this text, e.g. /furniture-storage'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{content: list<array{type: string, text: string}>, isError?: bool}
     */
    private function callTool(string $name, array $arguments): array
    {
        $arguments = $this->normalizeToolArguments($arguments);
        $blogs = app(McpBlogController::class);
        $site = app(McpSiteController::class);

        switch ($name) {
            case 'list_blogs':
                return $this->fromResponse($blogs->index($this->jsonRequest('GET', '/api/mcp/blogs', [
                    'limit' => $arguments['limit'] ?? 10,
                ])));

            case 'create_blog':
                $payload = $this->createPayload($arguments);

                return $this->fromResponse($blogs->store($this->jsonRequest('POST', '/api/mcp/blogs', $payload)));

            case 'get_blog':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse($blogs->show($this->jsonRequest('GET', '/api/mcp/blogs/' . $key), $key));

            case 'update_blog':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }
                $payload = [];
                foreach (['title', 'description', 'status', 'image_url', 'image'] as $field) {
                    if (array_key_exists($field, $arguments)) {
                        $payload[$field] = $arguments[$field];
                    }
                }
                if (!empty($arguments['new_slug'])) {
                    $payload['slug'] = $arguments['new_slug'];
                }
                $payload += $this->blogSeoArguments($arguments);

                return $this->fromResponse($blogs->update($this->jsonRequest('PATCH', '/api/mcp/blogs/' . $key, $payload), $key));

            case 'delete_blog':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse($blogs->destroy($this->jsonRequest('DELETE', '/api/mcp/blogs/' . $key, [
                    'confirm' => $arguments['confirm'] ?? false,
                ]), $key));

            case 'bulk_update_posts':
                return $this->fromResponse($blogs->bulkUpdate($this->jsonRequest('POST', '/api/mcp/blogs/bulk-update', [
                    'ids' => $arguments['ids'] ?? [],
                    'status' => $arguments['status'] ?? null,
                    'confirm' => $arguments['confirm'] ?? false,
                ])));

            case 'search_content':
                return $this->fromResponse($blogs->search($this->jsonRequest('GET', '/api/mcp/blogs/search', [
                    'q' => $arguments['q'] ?? '',
                    'limit' => $arguments['limit'] ?? 10,
                ])));

            case 'get_site_info':
                return $this->fromResponse($site->siteInfo());

            case 'get_pages':
                return $this->fromResponse($site->pages());

            case 'list_pages':
                return $this->fromResponse(app(McpPageController::class)->index($this->jsonRequest('GET', '/api/mcp/cms-pages', [
                    'limit' => $arguments['limit'] ?? 20,
                ])));

            case 'get_page':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse(app(McpPageController::class)->show($this->jsonRequest('GET', '/api/mcp/cms-pages/' . $key), $key));

            case 'create_page':
                $payload = [
                    'title' => $arguments['title'] ?? '',
                    'content' => $arguments['content'] ?? '',
                ];
                if (array_key_exists('status', $arguments) && in_array($arguments['status'], [0, 1, '0', '1'], true)) {
                    $payload['status'] = (int) $arguments['status'];
                }
                foreach (['slug', 'meta_title', 'meta_description'] as $field) {
                    if (!empty($arguments[$field]) && is_string($arguments[$field])) {
                        $payload[$field] = $arguments[$field];
                    }
                }
                if (array_key_exists('hide_banner', $arguments)) {
                    $payload['hide_banner'] = $this->parseToolBool($arguments['hide_banner']);
                }

                return $this->fromResponse(app(McpPageController::class)->store($this->jsonRequest('POST', '/api/mcp/cms-pages', $payload)));

            case 'update_page':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }
                $payload = [];
                foreach (['title', 'content', 'status', 'meta_title', 'meta_description', 'expected_updated_at'] as $field) {
                    if (array_key_exists($field, $arguments)) {
                        $payload[$field] = $arguments[$field];
                    }
                }
                if (array_key_exists('hide_banner', $arguments)) {
                    $payload['hide_banner'] = $this->parseToolBool($arguments['hide_banner']);
                }
                if (!empty($arguments['new_slug'])) {
                    $payload['slug'] = $arguments['new_slug'];
                }

                return $this->fromResponse(app(McpPageController::class)->update($this->jsonRequest('PATCH', '/api/mcp/cms-pages/' . $key, $payload), $key));

            case 'delete_page':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse(app(McpPageController::class)->destroy($this->jsonRequest('DELETE', '/api/mcp/cms-pages/' . $key, [
                    'confirm' => $arguments['confirm'] ?? false,
                ]), $key));

            case 'get_sitemap':
                return $this->fromResponse($site->sitemap());

            case 'list_media':
                return $this->fromResponse($site->listMedia($this->jsonRequest('GET', '/api/mcp/media', [
                    'limit' => $arguments['limit'] ?? 30,
                ])));

            case 'upload_media':
                return $this->fromResponse($site->uploadMedia($this->jsonRequest('POST', '/api/mcp/media', [
                    'image_url' => $arguments['image_url'] ?? '',
                ])));

            case 'get_seo_meta':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse($blogs->seoMeta($this->jsonRequest('GET', '/api/mcp/blogs/' . $key . '/seo'), $key));

            case 'update_seo_meta':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }
                $payload = [];
                foreach (['meta_title', 'meta_description', 'canonical_url', 'robots'] as $field) {
                    if (array_key_exists($field, $arguments)) {
                        $payload[$field] = $arguments[$field];
                    }
                }

                return $this->fromResponse($blogs->updateSeoMeta($this->jsonRequest('PATCH', '/api/mcp/blogs/' . $key . '/seo', $payload), $key));

            case 'get_schema':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse($blogs->schema($this->jsonRequest('GET', '/api/mcp/blogs/' . $key . '/schema'), $key));

            case 'update_schema':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }
                $payload = [];
                if (array_key_exists('schema', $arguments)) {
                    $payload['schema'] = $arguments['schema'];
                }
                if (array_key_exists('schema_json', $arguments)) {
                    $payload['schema_json'] = $arguments['schema_json'];
                }
                if (!isset($payload['schema']) && (isset($arguments['@context']) || isset($arguments['@graph']) || isset($arguments['@type']))) {
                    $schema = $arguments;
                    unset($schema['id'], $schema['slug']);
                    $payload['schema'] = $schema;
                }

                return $this->fromResponse($blogs->updateSchema($this->jsonRequest('PATCH', '/api/mcp/blogs/' . $key . '/schema', $payload), $key));

            case 'get_categories':
                return $this->fromResponse(app(McpTaxonomyController::class)->categories());

            case 'create_category':
                return $this->fromResponse(app(McpTaxonomyController::class)->createCategory($this->jsonRequest('POST', '/api/mcp/categories', [
                    'name' => $arguments['name'] ?? '',
                    'slug' => $arguments['slug'] ?? null,
                    'description' => $arguments['description'] ?? null,
                ])));

            case 'get_tags':
                return $this->fromResponse(app(McpTaxonomyController::class)->tags());

            case 'create_tag':
                return $this->fromResponse(app(McpTaxonomyController::class)->createTag($this->jsonRequest('POST', '/api/mcp/tags', [
                    'name' => $arguments['name'] ?? '',
                    'slug' => $arguments['slug'] ?? null,
                ])));

            case 'set_blog_taxonomies':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }
                $payload = [];
                foreach (['category_ids', 'tag_ids', 'category_slugs', 'tag_slugs'] as $field) {
                    if (array_key_exists($field, $arguments)) {
                        $payload[$field] = $arguments[$field];
                    }
                }

                return $this->fromResponse(app(McpTaxonomyController::class)->setBlogTaxonomies($this->jsonRequest('POST', '/api/mcp/blogs/' . $key . '/taxonomies', $payload), $key));

            case 'get_redirects':
                return $this->fromResponse(app(McpRedirectController::class)->index($this->jsonRequest('GET', '/api/mcp/redirects', [
                    'limit' => $arguments['limit'] ?? 50,
                ])));

            case 'create_redirect':
                return $this->fromResponse(app(McpRedirectController::class)->store($this->jsonRequest('POST', '/api/mcp/redirects', [
                    'from_path' => $arguments['from_path'] ?? '',
                    'to_url' => $arguments['to_url'] ?? '',
                    'status_code' => $arguments['status_code'] ?? 301,
                    'is_active' => $arguments['is_active'] ?? true,
                ])));

            case 'delete_redirect':
                return $this->fromResponse(app(McpRedirectController::class)->destroy($this->jsonRequest('DELETE', '/api/mcp/redirects/' . ($arguments['id'] ?? 0), [
                    'confirm' => $arguments['confirm'] ?? false,
                ]), $arguments['id'] ?? 0));

            case 'get_internal_links':
                return $this->fromResponse(app(McpAuditController::class)->internalLinks($this->jsonRequest('GET', '/api/mcp/internal-links', [
                    'limit' => $arguments['limit'] ?? 50,
                ])));

            case 'check_broken_links':
                return $this->fromResponse(app(McpAuditController::class)->checkBrokenLinks($this->jsonRequest('POST', '/api/mcp/broken-links', [
                    'limit' => $arguments['limit'] ?? 15,
                ])));

            case 'audit_content':
                return $this->fromResponse(app(McpAuditController::class)->auditContent($this->jsonRequest('GET', '/api/mcp/content-audit')));

            case 'validate_sitemap_robots':
                return $this->fromResponse(app(McpAuditController::class)->validateSitemapRobots());

            case 'list_stale_posts':
                return $this->fromResponse(app(McpAuditController::class)->stalePosts($this->jsonRequest('GET', '/api/mcp/stale-posts', [
                    'days' => $arguments['days'] ?? 180,
                ])));

            case 'mark_blog_reviewed':
                $key = $this->blogKey($arguments);
                if ($key === null) {
                    return $this->toolError('Provide id or slug.');
                }

                return $this->fromResponse(app(McpAuditController::class)->markReviewed($this->jsonRequest('POST', '/api/mcp/blogs/' . $key . '/mark-reviewed'), $key));

            case 'get_analytics_summary':
                return $this->fromResponse(app(McpAnalyticsController::class)->summary($this->jsonRequest('GET', '/api/mcp/analytics/summary', [
                    'period' => $arguments['period'] ?? '28d',
                ])));

            case 'get_top_pages':
                return $this->fromResponse(app(McpAnalyticsController::class)->topPages($this->jsonRequest('GET', '/api/mcp/analytics/top-pages', [
                    'limit' => $arguments['limit'] ?? 10,
                    'period' => $arguments['period'] ?? '28d',
                ])));

            case 'get_search_queries':
                return $this->fromResponse(app(McpAnalyticsController::class)->searchQueries($this->jsonRequest('GET', '/api/mcp/analytics/search-queries', array_filter([
                    'limit' => $arguments['limit'] ?? 25,
                    'period' => $arguments['period'] ?? '28d',
                    'group_by' => $arguments['group_by'] ?? null,
                    'query' => $arguments['query'] ?? null,
                    'page' => $arguments['page'] ?? null,
                ]))));

            default:
                return $this->callRegistryTool($name, $arguments);
        }
    }

    /**
     * Tools added after v1.3 live in App\Services\Mcp\Tools; same result shape as the REST-backed tools.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function callRegistryTool(string $name, array $arguments): array
    {
        $set = app(ToolRegistry::class)->find($name);
        if ($set === null) {
            return $this->toolError('Unknown tool: ' . $name);
        }

        try {
            $data = array_merge(['success' => true], $set->call($name, $arguments));
            $isError = false;
        } catch (McpException $e) {
            $data = $e->payload();
            $isError = true;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $data = ['success' => false, 'message' => 'Validation error', 'errors' => $e->errors()];
            $isError = true;
        }

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
            ],
            'isError' => $isError,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{title: string, description: string, status?: int, image_url?: string, slug?: string}
     */
    private function createPayload(array $arguments): array
    {
        $title = trim((string) ($arguments['title'] ?? $arguments['name'] ?? ''));
        $description = $arguments['description'] ?? $arguments['content'] ?? $arguments['body'] ?? '';
        if (is_array($description)) {
            $description = json_encode($description, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $description = trim((string) $description);

        $payload = [
            'title' => $title,
            'description' => $description,
        ];
        if (array_key_exists('status', $arguments) && in_array($arguments['status'], [0, 1, '0', '1'], true)) {
            $payload['status'] = (int) $arguments['status'];
        }
        if (!empty($arguments['image_url']) && is_string($arguments['image_url'])) {
            $payload['image_url'] = $arguments['image_url'];
        }
        if (!empty($arguments['image']) && is_string($arguments['image'])) {
            $payload['image'] = $arguments['image'];
        }
        if (!empty($arguments['slug']) && is_string($arguments['slug'])) {
            $payload['slug'] = $arguments['slug'];
        }

        return $payload + $this->blogSeoArguments($arguments);
    }

    /**
     * The meta and schema fields of create_blog / update_blog that were sent.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function blogSeoArguments(array $arguments): array
    {
        return array_intersect_key($arguments, array_flip(['meta_title', 'meta_description', 'canonical_url', 'robots', 'schema', 'schema_json']));
    }

    /** @return array<string, mixed> */
    private function blogSeoProperties(): array
    {
        return [
            'meta_title' => ['type' => 'string', 'description' => 'Empty string clears'],
            'meta_description' => ['type' => 'string', 'description' => 'Empty string clears'],
            'canonical_url' => ['type' => 'string'],
            'robots' => ['type' => 'string', 'description' => 'e.g. index,follow or noindex'],
            'schema' => ['description' => 'JSON-LD object/array, or null to clear'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function blogKey(array $arguments): ?string
    {
        if (isset($arguments['id']) && $arguments['id'] !== '' && $arguments['id'] !== null) {
            return (string) $arguments['id'];
        }
        if (!empty($arguments['slug']) && is_string($arguments['slug'])) {
            return $arguments['slug'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $queryOrJson
     */
    private function jsonRequest(string $method, string $uri, array $queryOrJson = []): Request
    {
        if (strtoupper($method) === 'GET' || strtoupper($method) === 'DELETE') {
            $request = Request::create($uri, $method, $queryOrJson);
            $request->headers->set('Accept', 'application/json');

            return $request;
        }

        return Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            json_encode($queryOrJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private function fromResponse(JsonResponse $response): array
    {
        $data = $response->getData(true);
        $status = $response->getStatusCode();

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ],
            ],
            'isError' => $status >= 400,
        ];
    }

    private function toolError(string $message): array
    {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $message,
                ],
            ],
            'isError' => true,
        ];
    }

    /**
     * @param  mixed  $value
     */
    private function parseToolBool($value): bool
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

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function normalizeToolArguments(array $arguments): array
    {
        if (isset($arguments['arguments']) && is_array($arguments['arguments'])) {
            $arguments = array_merge($arguments, $arguments['arguments']);
        }

        if (isset($arguments['description']) && is_string($arguments['description'])) {
            $trimmed = trim($arguments['description']);
            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded) && isset($decoded['title'], $decoded['description'])) {
                    $arguments = $decoded;
                }
            }
        }

        if (isset($arguments['seo']) && is_array($arguments['seo'])) {
            foreach (['meta_title', 'meta_description', 'canonical_url', 'robots', 'seo_title', 'seo_description', 'canonical'] as $key) {
                if (!array_key_exists($key, $arguments) && array_key_exists($key, $arguments['seo'])) {
                    $arguments[$key] = $arguments['seo'][$key];
                }
            }
            if (!array_key_exists('meta_description', $arguments) && array_key_exists('description', $arguments['seo'])) {
                $arguments['meta_description'] = $arguments['seo']['description'];
            }
        }

        $aliases = [
            'seo_title' => 'meta_title',
            'metaTitle' => 'meta_title',
            'seoTitle' => 'meta_title',
            'seo_description' => 'meta_description',
            'metaDescription' => 'meta_description',
            'seoDescription' => 'meta_description',
            'canonical' => 'canonical_url',
            'canonicalUrl' => 'canonical_url',
            'imageUrl' => 'image_url',
            'featured_image' => 'image_url',
            'featuredImage' => 'image_url',
            'cover_image' => 'image_url',
            'json_ld' => 'schema',
            'jsonLd' => 'schema',
            'structured_data' => 'schema',
            'structuredData' => 'schema',
        ];
        foreach ($aliases as $from => $to) {
            if (!array_key_exists($to, $arguments) && array_key_exists($from, $arguments)) {
                $arguments[$to] = $arguments[$from];
            }
        }

        if (isset($arguments['image_url']) && is_array($arguments['image_url'])) {
            $image = $arguments['image_url'];
            $arguments['image_url'] = '';
            foreach (['url', 'src', 'href', 'image_url'] as $key) {
                if (!empty($image[$key]) && is_string($image[$key])) {
                    $arguments['image_url'] = $image[$key];
                    break;
                }
            }
        }
        if (isset($arguments['robots']) && is_array($arguments['robots'])) {
            $arguments['robots'] = implode(',', array_map('strval', $arguments['robots']));
        }

        return $arguments;
    }

    /**
     * @param  mixed  $id
     * @param  mixed  $result
     * @return array<string, mixed>
     */
    private function rpcResult($id, $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @param  mixed  $id
     * @return array<string, mixed>
     */
    private function error($id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
