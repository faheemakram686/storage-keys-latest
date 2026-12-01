<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GoogleReports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GA4 and Search Console reports for the MCP connector. Read-only; "not configured" (503) until the
 * Google settings are in the server's .env.
 */
class McpAnalyticsController extends Controller
{
    private const GA_METRICS = ['activeUsers', 'newUsers', 'sessions', 'screenPageViews', 'engagementRate', 'averageSessionDuration'];

    public function __construct(private GoogleReports $google)
    {
    }

    public function summary(Request $request)
    {
        return $this->report('get_analytics_summary', 'ga4', function () use ($request) {
            $days = $this->days($request);
            $data = $this->google->analytics([
                'dateRanges' => [
                    ['startDate' => $days . 'daysAgo', 'endDate' => 'yesterday', 'name' => 'current'],
                    ['startDate' => (2 * $days) . 'daysAgo', 'endDate' => ($days + 1) . 'daysAgo', 'name' => 'previous'],
                ],
                'metrics' => $this->metrics(self::GA_METRICS),
            ]);

            // With two date ranges GA4 adds a dateRange dimension to each row.
            $totals = ['current' => null, 'previous' => null];
            foreach ($data['rows'] ?? [] as $row) {
                $range = $row['dimensionValues'][0]['value'] ?? 'current';
                $totals[$range] = $this->values(self::GA_METRICS, $row);
            }

            return ['days' => $days, 'current' => $totals['current'], 'previous' => $totals['previous']];
        });
    }

    public function topPages(Request $request)
    {
        return $this->report('get_top_pages', 'ga4', function () use ($request) {
            $days = $this->days($request);
            $metrics = ['screenPageViews', 'activeUsers', 'engagementRate'];
            $data = $this->google->analytics([
                'dateRanges' => [['startDate' => $days . 'daysAgo', 'endDate' => 'yesterday']],
                'dimensions' => [['name' => 'pagePath']],
                'metrics' => $this->metrics($metrics),
                'orderBys' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]],
                'limit' => $this->limit($request, 10, 100),
            ]);

            return [
                'days' => $days,
                'pages' => array_map(fn ($row) => ['path' => $row['dimensionValues'][0]['value'] ?? ''] + $this->values($metrics, $row), $data['rows'] ?? []),
            ];
        });
    }

    public function searchQueries(Request $request)
    {
        return $this->report('get_search_queries', 'gsc', function () use ($request) {
            $days = $this->days($request);
            $groups = ['query' => ['query'], 'page' => ['page'], 'query_page' => ['query', 'page']];
            $dimensions = $groups[(string) $request->query('group_by')] ?? $groups['query'];
            // Search Console figures lag by about two days.
            $end = Carbon::now()->subDays(2);

            $body = [
                'startDate' => $end->copy()->subDays($days - 1)->toDateString(),
                'endDate' => $end->toDateString(),
                'dimensions' => $dimensions,
                'rowLimit' => $this->limit($request, 25, 500),
            ];
            $filters = [];
            foreach (['query', 'page'] as $dimension) {
                if (($text = trim((string) $request->query($dimension))) !== '') {
                    $filters[] = ['dimension' => $dimension, 'operator' => 'contains', 'expression' => $text];
                }
            }
            if ($filters) {
                $body['dimensionFilterGroups'] = [['filters' => $filters]];
            }

            $rows = array_map(static function ($row) use ($dimensions) {
                return array_combine($dimensions, $row['keys']) + [
                    'clicks' => $row['clicks'] ?? 0,
                    'impressions' => $row['impressions'] ?? 0,
                    'ctr_percent' => round(($row['ctr'] ?? 0) * 100, 2),
                    'position' => round($row['position'] ?? 0, 1),
                ];
            }, $this->google->search($body)['rows'] ?? []);

            return ['from' => $body['startDate'], 'to' => $body['endDate'], 'rows' => $rows];
        });
    }

    private function report(string $tool, string $service, \Closure $run)
    {
        if ($missing = $this->google->missing($service)) {
            return response()->json([
                'success' => false,
                'tool' => $tool,
                'configured' => false,
                'message' => 'Analytics not configured on the server. Missing: ' . implode(', ', $missing) . '.',
                'needed' => $missing,
            ], 503);
        }

        try {
            return response()->json(['success' => true, 'tool' => $tool] + $run());
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'tool' => $tool, 'configured' => true, 'message' => $e->getMessage()], 502);
        }
    }

    /** "7d", "28" → days, 1 to 480 (Search Console keeps 16 months). */
    private function days(Request $request): int
    {
        $days = (int) $request->query('period', '28');

        return $days > 0 ? min($days, 480) : 28;
    }

    private function limit(Request $request, int $default, int $max): int
    {
        return max(1, min((int) $request->query('limit', $default), $max));
    }

    private function metrics(array $names): array
    {
        return array_map(static fn ($name) => ['name' => $name], $names);
    }

    private function values(array $names, array $row): array
    {
        $out = [];
        foreach ($names as $i => $name) {
            $out[$name] = round((float) ($row['metricValues'][$i]['value'] ?? 0), 4);
        }

        return $out;
    }
}
