<?php

namespace Tests\Feature\Mcp;

use App\Models\Blog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class BlogSeoAndAnalyticsTest extends McpTestCase
{
    private ?string $keyFile = null;

    protected function tearDown(): void
    {
        if ($this->keyFile) {
            @unlink($this->keyFile);
        }
        parent::tearDown();
    }

    public function test_meta_and_schema_are_saved_on_create_and_read_back_everywhere(): void
    {
        $schema = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => 'SEO test'];
        $created = $this->ok('create_blog', [
            'title' => 'MCP SEO test post ' . uniqid(),
            'description' => '<p>Body text of the SEO test post, long enough.</p>',
            'meta_title' => 'Created meta title',
            'meta_description' => 'Created meta description',
            'schema' => $schema,
        ])['blog'];
        $this->assertSame('Created meta title', $created['seo']['meta_title']);
        $this->assertSame($schema, $created['schema']);

        $listed = collect($this->ok('list_blogs', ['limit' => 5])['blogs'])->firstWhere('id', $created['id']);
        $this->assertSame('Created meta title', $listed['seo']['meta_title']);
        $this->assertSame('Created meta description', $listed['seo']['resolved_description']);
        $this->assertSame($schema, $listed['schema']);

        $found = collect($this->ok('search_content', ['q' => $created['title']])['blogs'])->firstWhere('id', $created['id']);
        $this->assertSame('Created meta description', $found['seo']['meta_description']);
    }

    public function test_update_blog_and_update_seo_meta_save_meta_and_schema(): void
    {
        $id = $this->ok('create_blog', ['title' => 'MCP SEO update ' . uniqid(), 'description' => '<p>Body text of the SEO update post.</p>'])['blog']['id'];

        $updated = $this->ok('update_blog', [
            'id' => $id,
            'meta_title' => 'Updated title',
            'robots' => 'noindex',
            'schema' => ['@context' => 'https://schema.org', '@type' => 'BlogPosting'],
        ])['blog'];
        $this->assertSame('Updated title', $updated['seo']['meta_title']);
        $this->assertSame('noindex', $updated['seo']['robots']);
        $this->assertSame('BlogPosting', $updated['schema']['@type']);

        $this->ok('update_seo_meta', ['id' => $id, 'meta_description' => 'Set by update_seo_meta']);
        $this->assertSame('Set by update_seo_meta', $this->ok('get_seo_meta', ['id' => $id])['seo']['meta_description']);

        // Fields that are not sent stay; a title-only update keeps the meta.
        $this->ok('update_blog', ['id' => $id, 'title' => 'MCP SEO renamed']);
        $blog = Blog::find($id);
        $this->assertSame('Updated title', $blog->meta_title);
        $this->assertNotNull($blog->schema_json);

        // A refused schema changes nothing.
        $this->fails('update_blog', ['id' => $id, 'meta_title' => 'Not saved', 'schema' => ['@type' => 'Review']]);
        $this->assertSame('Updated title', Blog::find($id)->meta_title);
    }

    public function test_furniture_appliance_and_box_pages_preselect_their_storage_type(): void
    {
        $pages = [
            '/furniture-storage-sharjah' => 'Furniture Storage',
            '/box-storage-sharjah' => 'Box Storage',
            '/appliance-storage-sharjah' => 'Appliance Storage',
            '/luggage-storage-sharjah' => 'Luggage Storage',
        ];
        foreach ($pages as $path => $type) {
            $this->get($path)->assertOk()->assertSee('<option value="' . $type . '" selected>' . $type . '</option>', false);
        }
    }

    public function test_analytics_tools_say_what_is_missing(): void
    {
        config(['services.google_analytics' => ['credentials' => null, 'ga4_property_id' => null, 'gsc_site_url' => null]]);

        $this->assertStringContainsString('GA4_PROPERTY_ID', $this->fails('get_top_pages')['message']);
        $this->assertStringContainsString('GSC_SITE_URL', $this->fails('get_search_queries')['message']);
    }

    public function test_analytics_tools_read_google_with_the_service_account(): void
    {
        $this->configureGoogle();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            'analyticsdata.googleapis.com/*' => function (Request $request) {
                $value = fn ($v) => ['value' => (string) $v];
                if (isset($request['dimensions'])) {
                    return Http::response(['rows' => [['dimensionValues' => [$value('/')], 'metricValues' => [$value(120), $value(80), $value(0.5)]]]]);
                }

                return Http::response(['rows' => [
                    ['dimensionValues' => [$value('current')], 'metricValues' => array_map($value, [10, 4, 12, 30, 0.6, 45])],
                    ['dimensionValues' => [$value('previous')], 'metricValues' => array_map($value, [8, 3, 9, 20, 0.5, 40])],
                ]]);
            },
            'searchconsole.googleapis.com/*' => Http::response(['rows' => [
                ['keys' => ['storage dubai', 'https://storagekeys.com/'], 'clicks' => 5, 'impressions' => 100, 'ctr' => 0.05, 'position' => 7.26],
            ]]),
        ]);

        $summary = $this->ok('get_analytics_summary', ['period' => '7d']);
        $this->assertEquals(10, $summary['current']['activeUsers']);
        $this->assertEquals(8, $summary['previous']['activeUsers']);

        $this->assertSame('/', $this->ok('get_top_pages')['pages'][0]['path']);

        $row = $this->ok('get_search_queries', ['group_by' => 'query_page', 'query' => 'storage'])['rows'][0];
        $this->assertSame('storage dubai', $row['query']);
        $this->assertSame('https://storagekeys.com/', $row['page']);
        $this->assertEquals(5.0, $row['ctr_percent']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'properties/123456:runReport') && $r->hasHeader('Authorization', 'Bearer test-token'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), rawurlencode('https://storagekeys.com/'))
            && $r['dimensionFilterGroups'][0]['filters'][0]['expression'] === 'storage');
    }

    public function test_a_google_refusal_is_reported(): void
    {
        $this->configureGoogle();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            '*' => Http::response(['error' => ['message' => 'User does not have sufficient permissions']], 403),
        ]);

        $this->assertStringContainsString('sufficient permissions', $this->fails('get_top_pages')['message']);
    }

    /** A throwaway service account key, made for this test run. */
    private function configureGoogle(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        foreach (['C:/xampp/php/extras/ssl/openssl.cnf', 'D:/xampp/php/extras/ssl/openssl.cnf'] as $cnf) {
            if (is_file($cnf)) {
                $options['config'] = $cnf;
            }
        }
        $key = openssl_pkey_new($options);
        if ($key === false || !openssl_pkey_export($key, $pem, null, $options)) {
            $this->markTestSkipped('This PHP cannot generate an RSA key.');
        }
        $this->keyFile = tempnam(sys_get_temp_dir(), 'sk-google');
        file_put_contents($this->keyFile, json_encode(['client_email' => 'test@example.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.google_analytics' => [
            'credentials' => $this->keyFile,
            'ga4_property_id' => 'properties/123456',
            'gsc_site_url' => 'https://storagekeys.com/',
        ]]);
    }
}
