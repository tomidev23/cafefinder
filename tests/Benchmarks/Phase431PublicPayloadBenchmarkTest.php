<?php

namespace Tests\Benchmarks;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Reproducible, opt-in HTTP payload benchmark for Phase 4.3.1.
 *
 * Run directly with `vendor/bin/phpunit tests/Benchmarks/Phase431PublicPayloadBenchmarkTest.php`.
 * This directory is intentionally outside the default PHPUnit suites.
 */
class Phase431PublicPayloadBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE_SEED = 431031;

    private bool $queryListenerInstalled = false;

    private bool $collectingQueries = false;

    private int $queryCount = 0;

    private float $sqlMilliseconds = 0.0;

    #[DataProvider('cafeCounts')]
    public function test_prints_public_and_authenticated_visitor_http_payload_metrics(int $cafeCount): void
    {
        mt_srand(self::FIXTURE_SEED);
        $visitor = User::factory()->create([
            'name' => 'Phase 4.3.1 Benchmark Visitor',
            'email' => 'phase431-visitor@example.test',
            'role' => 'visitor',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);

        $this->seedCafeDataset($cafeCount, (int) $visitor->id);
        $orderCafe = DB::table('cafes')->where('verification_status', 'approved')
            ->whereNull('archived_at')->whereNull('suspended_at')->where('is_open', true)->orderBy('id')->first();
        $this->assertNotNull($orderCafe);
        $searchPage = $this->actingAs($visitor)->getJson(route('api.v2.cafes.index', [
            'q' => 'Benchmark Cafe',
            'per_page' => 20,
        ]))->assertOk()->json('data');
        $favoriteStateUri = route('visitor.favorites.status', [
            'cafe_ids' => array_column($searchPage, 'id'),
        ]);
        $metrics = [
            'home' => $this->measureRequests('/', 5),
            'visitor' => $this->measureRequests(route('dashboard.role', ['role' => 'visitor']), 5, $visitor),
            'cafe_search_v2_page_20' => $this->measureJsonRequests(route('api.v2.cafes.index', [
                'q' => 'Benchmark Cafe',
                'per_page' => 20,
            ]), 5, $visitor),
            'map_markers_viewport_200' => $this->measureJsonRequests(route('api.v2.cafes.viewport', [
                'north' => 2,
                'south' => 0,
                'east' => 140,
                'west' => 94,
                'zoom' => 8,
            ]), 5, $visitor),
            'favorite_state_search_page' => $this->measureJsonRequests($favoriteStateUri, 5, $visitor),
            'representative_visitor_search_journey' => $this->measureVisitorSearchJourney($visitor, (int) $orderCafe->id),
            'search_workloads' => $this->measureSearchWorkloads($cafeCount, $visitor),
            'order_history_page_1' => $this->measureJsonRequests(route('visitor.orders.index', ['page' => 1]), 5, $visitor),
            'reservation_history_page_1' => $this->measureJsonRequests(route('visitor.reservations.index', ['page' => 1]), 5, $visitor),
        ];
        if (! filter_var(env('PHASE431_SKIP_ORDER_CATALOG', false), FILTER_VALIDATE_BOOL)) {
            $metrics['order_catalog'] = $this->measureJsonRequests(
                route('visitor.cafes.order-catalog', $orderCafe->id),
                5,
                $visitor,
            );
        }
        if (filter_var(env('PHASE431_INCLUDE_LEGACY_UNBOUNDED', false), FILTER_VALIDATE_BOOL)) {
            $metrics['legacy_cafe_search_unbounded'] = $this->measureJsonRequests(
                route('api.cafes.index', ['q' => 'Benchmark Cafe']),
                5,
                $visitor,
            );
        }

        fwrite(STDERR, json_encode([
            'seed' => self::FIXTURE_SEED,
            'cafe_count' => $cafeCount,
            'dataset_distribution' => $this->datasetDistribution(),
            'authenticated_visitor' => true,
            'samples' => $metrics,
            'search_query_plan' => $this->publicSearchQueryPlan(),
            'search_actual_execution_plan' => $this->publicSearchActualExecutionPlan(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);

        $this->assertSame(5, count($metrics['home']['samples']));
        $this->assertSame(5, count($metrics['visitor']['samples']));
    }

    /** @return array<string, int> */
    public static function cafeCounts(): array
    {
        return [
            '100 cafes' => [100],
            '1000 cafes' => [1000],
            '10000 cafes' => [10000],
        ];
    }

    /** @return array{samples: list<array<string, int|float>>, median: array<string, int|float>, minimum: array<string, int|float>, maximum: array<string, int|float>} */
    private function measureRequests(string $uri, int $repetitions, ?User $visitor = null): array
    {
        if (! $this->queryListenerInstalled) {
            DB::listen(function (QueryExecuted $query): void {
                if (! $this->collectingQueries) {
                    return;
                }

                $this->queryCount++;
                $this->sqlMilliseconds += $query->time;

            });
            $this->queryListenerInstalled = true;
        }

        $samples = [];

        for ($sample = 0; $sample < $repetitions; $sample++) {
            $this->queryCount = 0;
            $this->sqlMilliseconds = 0.0;
            $this->collectingQueries = true;

            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage(false);
            $startedAt = hrtime(true);
            $request = $this->withHeaders([
                'Accept' => 'text/html',
            ]);
            if ($visitor !== null) {
                $request = $request->actingAs($visitor);
            }
            $response = $request->get($uri);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collectingQueries = false;
            $response->assertOk();
            $content = $response->getContent();

            $samples[] = [
                'query_count' => $this->queryCount,
                'sql_ms' => round($this->sqlMilliseconds, 3),
                'http_ms' => round($elapsedMilliseconds, 3),
                'payload_bytes' => strlen($content),
                'additional_php_memory_bytes' => max(0, memory_get_peak_usage(false) - $memoryBefore),
            ];
            unset($response, $content);
        }

        $keys = array_keys($samples[0]);
        $statistics = [];
        foreach ($keys as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $statistics[$key] = [
                'median' => $values[intdiv(count($values), 2)],
                'minimum' => min($values),
                'maximum' => max($values),
            ];
        }

        return [
            'samples' => $samples,
            'median' => array_map(fn (array $stat): int|float => $stat['median'], $statistics),
            'minimum' => array_map(fn (array $stat): int|float => $stat['minimum'], $statistics),
            'maximum' => array_map(fn (array $stat): int|float => $stat['maximum'], $statistics),
        ];
    }

    /** @return array{samples: list<array<string, int|float>>, median: array<string, int|float>, minimum: array<string, int|float>, maximum: array<string, int|float>} */
    private function measureJsonRequests(string $uri, int $repetitions, User $visitor): array
    {
        $samples = [];

        for ($sample = 0; $sample < $repetitions; $sample++) {
            $this->queryCount = 0;
            $this->sqlMilliseconds = 0.0;
            $this->collectingQueries = true;
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage(false);
            $startedAt = hrtime(true);
            $response = $this->actingAs($visitor)->getJson($uri);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collectingQueries = false;
            $response->assertOk();
            $content = $response->getContent();
            $samples[] = [
                'query_count' => $this->queryCount,
                'sql_ms' => round($this->sqlMilliseconds, 3),
                'http_ms' => round($elapsedMilliseconds, 3),
                'payload_bytes' => strlen($content),
                'additional_php_memory_bytes' => max(0, memory_get_peak_usage(false) - $memoryBefore),
            ];
            unset($response, $content);
        }

        $keys = array_keys($samples[0]);
        $statistics = [];
        foreach ($keys as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $statistics[$key] = [
                'median' => $values[intdiv(count($values), 2)],
                'minimum' => min($values),
                'maximum' => max($values),
            ];
        }

        return [
            'samples' => $samples,
            'median' => array_map(fn (array $stat): int|float => $stat['median'], $statistics),
            'minimum' => array_map(fn (array $stat): int|float => $stat['minimum'], $statistics),
            'maximum' => array_map(fn (array $stat): int|float => $stat['maximum'], $statistics),
        ];
    }

    /** @return array{samples: list<array<string, int|float>>, median: array<string, int|float>, minimum: array<string, int|float>, maximum: array<string, int|float>} */
    private function measureVisitorSearchJourney(User $visitor, int $cafeId): array
    {
        $samples = [];

        for ($sample = 0; $sample < 5; $sample++) {
            $this->queryCount = 0;
            $this->sqlMilliseconds = 0.0;
            $this->collectingQueries = true;
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage(false);
            $startedAt = hrtime(true);
            $totalPayloadBytes = 0;

            foreach ([1, 2] as $page) {
                $searchResponse = $this->actingAs($visitor)->getJson(route('api.v2.cafes.index', [
                    'q' => 'Benchmark Cafe',
                    'per_page' => 20,
                    'page' => $page,
                ]))->assertOk();
                $totalPayloadBytes += strlen($searchResponse->getContent());
                $cafeIds = array_column($searchResponse->json('data'), 'id');

                if ($cafeIds !== []) {
                    $favoriteResponse = $this->actingAs($visitor)->getJson(route('visitor.favorites.status', [
                        'cafe_ids' => $cafeIds,
                    ]))->assertOk();
                    $totalPayloadBytes += strlen($favoriteResponse->getContent());
                }
            }

            $catalogResponse = $this->actingAs($visitor)
                ->getJson(route('visitor.cafes.order-catalog', $cafeId))
                ->assertOk();
            $totalPayloadBytes += strlen($catalogResponse->getContent());
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collectingQueries = false;

            $samples[] = [
                'request_count' => 5,
                'query_count' => $this->queryCount,
                'sql_ms' => round($this->sqlMilliseconds, 3),
                'http_ms' => round($elapsedMilliseconds, 3),
                'payload_bytes_total' => $totalPayloadBytes,
                'additional_php_memory_bytes' => max(0, memory_get_peak_usage(false) - $memoryBefore),
            ];
        }

        $statistics = [];
        foreach (array_keys($samples[0]) as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $statistics[$key] = [
                'median' => $values[intdiv(count($values), 2)],
                'minimum' => min($values),
                'maximum' => max($values),
            ];
        }

        return [
            'samples' => $samples,
            'median' => array_map(fn (array $stat): int|float => $stat['median'], $statistics),
            'minimum' => array_map(fn (array $stat): int|float => $stat['minimum'], $statistics),
            'maximum' => array_map(fn (array $stat): int|float => $stat['maximum'], $statistics),
        ];
    }

    /** @return array<string, mixed> */
    private function measureSearchWorkloads(int $cafeCount, User $visitor): array
    {
        $origin = ['from_lat' => 0.9, 'from_lng' => 115];
        $workloads = [
            'default_browse' => [],
            'broad_text_search' => ['q' => 'Benchmark Cafe'],
            'selective_text_search' => ['q' => 'Benchmark Cafe '.($cafeCount - 1)],
            'explicit_rating_sort' => ['sort' => 'rating'],
            'explicit_name_sort' => ['sort' => 'name'],
            'distance_sort' => [...$origin, 'sort' => 'distance'],
            'radius_filter' => [...$origin, 'radius' => 100000],
            'category_filter' => ['category' => 'Signature'],
            'amenity_filter' => ['coworking' => 1],
            'hero_note_search' => ['q' => 'description', 'search_context' => 'hero'],
            'map_related_search' => ['q' => 'Benchmark Cafe', 'search_context' => 'map'],
            'first_page' => ['q' => 'Benchmark Cafe', 'page' => 1],
            'later_page' => ['q' => 'Benchmark Cafe', 'page' => 2],
            'maximum_page_size' => ['q' => 'Benchmark Cafe', 'per_page' => 50],
        ];
        $results = [];

        foreach ($workloads as $name => $parameters) {
            $results[$name] = $this->measureProfiledSearch($parameters, $visitor);
        }

        $previousEntitlementFlag = config('subscriptions.entitlements_enabled');
        $previousPriorityFlag = config('subscriptions.features.search_priority');
        config()->set('subscriptions.entitlements_enabled', true);
        config()->set('subscriptions.features.search_priority', true);

        try {
            $results['premium_priority_relevance'] = $this->measureProfiledSearch([
                'q' => 'Benchmark Cafe',
            ], $visitor);
        } finally {
            config()->set('subscriptions.entitlements_enabled', $previousEntitlementFlag);
            config()->set('subscriptions.features.search_priority', $previousPriorityFlag);
        }

        return $results;
    }

    /** @param array<string, int|float|string> $parameters
     * @return array<string, mixed>
     */
    private function measureProfiledSearch(array $parameters, User $visitor): array
    {
        $samples = [];

        for ($sample = 0; $sample < 5; $sample++) {
            $this->queryCount = 0;
            $this->sqlMilliseconds = 0.0;
            $this->collectingQueries = true;
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage(false);
            $startedAt = hrtime(true);
            $response = $this->withServerVariables([
                'REMOTE_ADDR' => '198.51.100.'.($sample + 1),
            ])->actingAs($visitor)->getJson(route('api.v2.cafes.index', $parameters));
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collectingQueries = false;
            $response->assertOk();
            $content = $response->getContent();
            $samples[] = [
                'query_count' => $this->queryCount,
                'sql_ms' => round($this->sqlMilliseconds, 3),
                'http_ms' => round($elapsedMilliseconds, 3),
                'payload_bytes' => strlen($content),
                'additional_php_memory_bytes' => max(0, memory_get_peak_usage(false) - $memoryBefore),
                'result_ids' => array_column($response->json('data'), 'id'),
            ];
            unset($response, $content);
        }

        $numericKeys = array_keys(array_filter(
            array_diff_key($samples[0], ['result_ids' => true]),
            'is_numeric',
        ));
        $medians = [];
        $ranges = [];
        foreach ($numericKeys as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $medians[$key] = $values[intdiv(count($values), 2)];
            $ranges[$key] = [min($values), max($values)];
        }

        $this->assertSame($samples[0]['result_ids'], $samples[4]['result_ids']);

        return [
            'median' => $medians,
            'min_max' => $ranges,
        ];
    }

    private function seedCafeDataset(int $cafeCount, int $visitorId): void
    {
        $now = '2026-01-15 12:00:00';
        $ownerRows = [];
        $ownerStartId = (int) DB::table('users')->max('id') + 1;
        for ($index = 0; $index < $cafeCount; $index++) {
            $ownerRows[] = [
                'id' => $ownerStartId + $index,
                'name' => 'Benchmark Owner '.$index,
                'email' => 'phase431-owner-'.$index.'@example.test',
                'email_verified_at' => $index % 50 === 0 ? null : $now,
                'password' => 'benchmark-only-hash',
                'role' => 'owner',
                'created_at' => $now,
                'updated_at' => $now,
                'deactivated_at' => $index % 100 === 1 ? $now : null,
            ];
        }
        foreach (array_chunk($ownerRows, 500) as $rows) {
            DB::table('users')->insert($rows);
        }

        $cafeStartId = (int) DB::table('cafes')->max('id') + 1;
        $cafeRows = [];
        for ($index = 0; $index < $cafeCount; $index++) {
            $statusIndex = $index % 100;
            $cafeRows[] = [
                'id' => $cafeStartId + $index,
                'name' => 'Benchmark Cafe '.$index,
                'slug' => 'phase431-benchmark-cafe-'.$index,
                'area' => ['Batam Center', 'Nagoya', 'Sekupang', 'Bengkong'][$index % 4],
                'address' => 'Benchmark address '.$index,
                'latitude' => 0.5 + (($index * 37) % 8500) / 10000,
                'longitude' => 95 + (($index * 113) % 44000) / 1000,
                'maps_url' => null,
                'rating' => number_format(3.0 + (($index * 17) % 21) / 10, 1, '.', ''),
                'reviews_count' => $index % 40,
                'wifi_speed' => 40 + ($index % 240),
                'wifi_rating' => 1 + ($index % 5),
                'price_min' => 15000 + ($index % 5) * 5000,
                'price_max' => 45000 + ($index % 7) * 5000,
                'coworking' => $index % 2 === 0,
                'long_table' => $index % 3 === 0,
                'smoking' => $index % 4 === 0,
                'mushola' => $index % 5 === 0,
                'is_open' => $index % 6 !== 0,
                'note' => 'Benchmark cafe description '.$index,
                'image' => '/images/cafe-placeholder.svg',
                'created_at' => $now,
                'updated_at' => $now,
                'verification_status' => $statusIndex < 5 ? 'pending' : 'approved',
                'suspended_at' => $statusIndex === 6 ? $now : null,
                'archived_at' => $statusIndex === 7 ? $now : null,
                'owner_id' => $index % 25 === 0 ? null : $ownerStartId + $index,
            ];
        }
        foreach (array_chunk($cafeRows, 500) as $rows) {
            DB::table('cafes')->insert($rows);
        }

        $this->assertSame($cafeCount, (int) DB::table('cafes')
            ->where('slug', 'like', 'phase431-benchmark-cafe-%')->count());

        $this->seedCatalog($cafeCount, $cafeStartId, $visitorId, $now);
        if (filter_var(env('PHASE431_EXTENDED_FIXTURES', true), FILTER_VALIDATE_BOOL)) {
            $this->seedExtendedVisitorActivity($cafeCount, $cafeStartId, $visitorId, $now);
            $this->seedReviewsAndPromotions($cafeCount, $cafeStartId, $ownerStartId, $visitorId, $now);
            $this->seedSubscriptions($cafeCount, $cafeStartId, $now);
        }
    }

    /** @return array<string, int> */
    private function datasetDistribution(): array
    {
        $counts = [
            'cafes' => 'cafes',
            'menu_items' => 'menu_items',
            'cafe_tables' => 'cafe_tables',
            'orders' => 'orders',
            'payments' => 'payments',
            'reservations' => 'reservations',
            'reviews' => 'reviews',
            'favorites' => 'favorites',
            'subscriptions' => 'subscriptions',
            'cafe_promotions' => 'cafe_promotions',
        ];

        $distribution = collect($counts)->mapWithKeys(fn (string $table, string $key): array => [
            $key => (int) DB::table($table)->count(),
        ])->all();
        $distribution['cafes_pending'] = (int) DB::table('cafes')->where('verification_status', 'pending')->count();
        $distribution['cafes_approved'] = (int) DB::table('cafes')->where('verification_status', 'approved')->count();
        $distribution['cafes_suspended'] = (int) DB::table('cafes')->whereNotNull('suspended_at')->count();
        $distribution['cafes_archived'] = (int) DB::table('cafes')->whereNotNull('archived_at')->count();
        $distribution['cafes_without_owner'] = (int) DB::table('cafes')->whereNull('owner_id')->count();
        $distribution['cafes_open'] = (int) DB::table('cafes')->where('is_open', true)->count();
        $distribution['cafes_without_coordinates'] = (int) DB::table('cafes')
            ->where(fn ($query) => $query->whereNull('latitude')->orWhereNull('longitude'))->count();
        $distribution['benchmark_owners'] = (int) DB::table('users')->where('email', 'like', 'phase431-owner-%')->count();
        $distribution['benchmark_owners_unverified'] = (int) DB::table('users')
            ->where('email', 'like', 'phase431-owner-%')->whereNull('email_verified_at')->count();
        $distribution['benchmark_owners_deactivated'] = (int) DB::table('users')
            ->where('email', 'like', 'phase431-owner-%')->whereNotNull('deactivated_at')->count();
        $distribution['menu_items_out_of_stock'] = (int) DB::table('menu_items')->where('in_stock', false)->count();
        $distribution['orders_completed'] = (int) DB::table('orders')->where('status', 'completed')->count();
        $distribution['orders_pending'] = (int) DB::table('orders')->where('status', 'pending')->count();
        $distribution['payments_paid'] = (int) DB::table('payments')->where('status', 'paid')->count();
        $distribution['payments_pending'] = (int) DB::table('payments')->where('status', 'pending')->count();
        $distribution['reservations_confirmed'] = (int) DB::table('reservations')->where('status', 'confirmed')->count();
        $distribution['reservations_pending'] = (int) DB::table('reservations')->where('status', 'pending')->count();
        $distribution['promotions_active'] = (int) DB::table('cafe_promotions')->where('status', 'active')->count();
        $distribution['promotions_scheduled'] = (int) DB::table('cafe_promotions')->where('status', 'scheduled')->count();
        $distribution['promotions_paused'] = (int) DB::table('cafe_promotions')->where('status', 'paused')->count();
        foreach (['active', 'trialing', 'past_due', 'pending_payment', 'expired', 'canceled'] as $status) {
            $distribution['subscriptions_'.$status] = (int) DB::table('subscriptions')->where('status', $status)->count();
        }

        return $distribution;
    }

    /** @return array<string, mixed>|null */
    private function publicSearchQueryPlan(): ?array
    {
        if (DB::getDriverName() !== 'mariadb') {
            return null;
        }

        $plan = DB::selectOne(
            'EXPLAIN FORMAT=JSON SELECT cafes.id, cafes.owner_id, cafes.name, cafes.area, cafes.address, '
                .'cafes.latitude, cafes.longitude, cafes.rating, cafes.wifi_speed, cafes.wifi_rating, '
                .'cafes.coworking, cafes.long_table, cafes.smoking, cafes.mushola, cafes.is_open, cafes.note, '
                .'public_cafe_owners.deactivated_at, public_cafe_owners.email_verified_at FROM cafes '
                .'LEFT JOIN users AS public_cafe_owners ON public_cafe_owners.id = cafes.owner_id '
                .'WHERE cafes.archived_at IS NULL AND cafes.suspended_at IS NULL '
                .'AND cafes.verification_status = ? AND cafes.latitude IS NOT NULL AND cafes.longitude IS NOT NULL '
                .'AND (cafes.name LIKE ? OR cafes.area LIKE ? OR cafes.address LIKE ?) '
                .'ORDER BY cafes.id LIMIT 1000',
            ['approved', '%Benchmark Cafe%', '%Benchmark Cafe%', '%Benchmark Cafe%'],
        );

        return json_decode((string) array_values((array) $plan)[0], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed>|null */
    private function publicSearchActualExecutionPlan(): ?array
    {
        if (DB::getDriverName() !== 'mariadb') {
            return null;
        }

        $plan = DB::selectOne(
            'ANALYZE FORMAT=JSON SELECT cafes.id, cafes.owner_id, cafes.name, cafes.area, cafes.address, '
                .'cafes.latitude, cafes.longitude, cafes.rating, cafes.wifi_speed, cafes.wifi_rating, '
                .'cafes.coworking, cafes.long_table, cafes.smoking, cafes.mushola, cafes.is_open, cafes.note, '
                .'public_cafe_owners.deactivated_at, public_cafe_owners.email_verified_at FROM cafes '
                .'LEFT JOIN users AS public_cafe_owners ON public_cafe_owners.id = cafes.owner_id '
                .'WHERE cafes.archived_at IS NULL AND cafes.suspended_at IS NULL '
                .'AND cafes.verification_status = ? AND cafes.latitude IS NOT NULL AND cafes.longitude IS NOT NULL '
                .'AND (cafes.name LIKE ? OR cafes.area LIKE ? OR cafes.address LIKE ?) '
                .'ORDER BY cafes.id LIMIT 1000',
            ['approved', '%Benchmark Cafe%', '%Benchmark Cafe%', '%Benchmark Cafe%'],
        );

        return json_decode((string) array_values((array) $plan)[0], true, flags: JSON_THROW_ON_ERROR);
    }

    private function seedExtendedVisitorActivity(int $cafeCount, int $cafeStartId, int $visitorId, string $now): void
    {
        $favoriteTarget = min($cafeCount, max(50, intdiv($cafeCount, 10)));
        $favoriteRows = [];
        for ($index = min($cafeCount, 50); $index < $favoriteTarget; $index++) {
            $favoriteRows[] = [
                'user_id' => $visitorId,
                'cafe_id' => $cafeStartId + $index,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($favoriteRows, 500) as $chunk) {
            DB::table('favorites')->insert($chunk);
        }

        $existingOrderCount = min($cafeCount, 20);
        $targetOrderCount = max($existingOrderCount, intdiv($cafeCount, 10));
        $nextOrderId = (int) DB::table('orders')->max('id') + 1;
        $tableIdsByCafe = DB::table('cafe_tables')
            ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->orderBy('table_zones.cafe_id')
            ->pluck('cafe_tables.id', 'table_zones.cafe_id');
        $benchmarkTime = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));
        $orderRows = [];
        $paymentRows = [];
        $reservationRows = [];

        for ($index = $existingOrderCount; $index < $targetOrderCount; $index++) {
            $orderId = $nextOrderId + ($index - $existingOrderCount);
            $cafeId = $cafeStartId + $index;
            $isPaidAndCompleted = $index % 4 < 2;
            $orderRows[] = [
                'id' => $orderId,
                'cafe_id' => $cafeId,
                'user_id' => $visitorId,
                'table_id' => $index % 2 === 0 ? (int) $tableIdsByCafe[$cafeId] : null,
                'order_code' => 'PHASE431-EXTENDED-ORDER-'.$index,
                'order_type' => $index % 2 === 0 ? 'dine-in' : 'take-away',
                'status' => $isPaidAndCompleted ? 'completed' : 'pending',
                'subtotal' => '25000.00',
                'discount_amount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '25000.00',
                'ordered_at' => $benchmarkTime->modify('-'.($index % 720).' hours')->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $paymentRows[] = [
                'order_id' => $orderId,
                'method' => 'cash_on_site',
                'status' => $isPaidAndCompleted ? 'paid' : 'pending',
                'amount' => '25000.00',
                'paid_at' => $isPaidAndCompleted ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($index % 4 === 0) {
                $reservationRows[] = [
                    'cafe_id' => $cafeId,
                    'user_id' => $visitorId,
                    'table_id' => (int) $tableIdsByCafe[$cafeId],
                    'booking_code' => 'PHASE431-EXTENDED-RESERVATION-'.$index,
                    'reservation_date' => '2026-01-20',
                    'time_slot' => '10:00-12:00',
                    'guests' => 2,
                    'area' => 'Indoor',
                    'status' => $index % 8 === 0 ? 'confirmed' : 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach ([[$orderRows, 'orders'], [$paymentRows, 'payments'], [$reservationRows, 'reservations']] as [$rows, $table]) {
            foreach (array_chunk($rows, 500) as $chunk) {
                if ($chunk !== []) {
                    DB::table($table)->insert($chunk);
                }
            }
        }
    }

    private function seedReviewsAndPromotions(int $cafeCount, int $cafeStartId, int $ownerStartId, int $visitorId, string $now): void
    {
        $reviews = [];
        $legacyPromotions = [];
        $cafePromotions = [];
        $createdAt = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));
        $startsAt = $createdAt->modify('-1 day')->format('Y-m-d H:i:s');
        $endsAt = $createdAt->modify('+30 days')->format('Y-m-d H:i:s');

        for ($index = 8; $index < $cafeCount; $index += 10) {
            if ($index % 100 === 8) {
                $cafeId = $cafeStartId + $index;
                $reviews[] = [
                    'cafe_id' => $cafeId,
                    'user_id' => $visitorId,
                    'rating' => 4 + ($index % 2),
                    'category' => 'Benchmark',
                    'content' => 'Deterministic benchmark review '.$index,
                    'verified' => false,
                    'helpful_count' => $index % 7,
                    'published_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        for ($index = 8; $index < $cafeCount; $index += 60) {
            $cafeId = $cafeStartId + $index;
            $legacyPromotions[] = [
                'cafe_id' => $cafeId,
                'code' => 'PHASE431-VOUCHER-'.$index,
                'title' => 'Benchmark cafe offer '.$index,
                'description' => 'Deterministic legacy voucher fixture',
                'discount_amount' => '5000.00',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $destinationMenuId = DB::table('menu_items')->where('cafe_id', $cafeId)->orderBy('id')->value('id');
            $cafePromotions[] = [
                'cafe_id' => $cafeId,
                'created_by' => $index % 25 === 0 ? null : $ownerStartId + $index,
                'title' => 'Benchmark placement '.$index,
                'description' => 'Deterministic text-only promotional fixture',
                'media_path' => null,
                'destination_menu_item_id' => $destinationMenuId,
                'status' => match ((int) ($index / 50) % 3) {
                    0 => 'active',
                    1 => 'scheduled',
                    default => 'paused',
                },
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'activated_at' => $startsAt,
                'paused_at' => null,
                'pause_reason_code' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ([[$reviews, 'reviews'], [$legacyPromotions, 'promotions'], [$cafePromotions, 'cafe_promotions']] as [$rows, $table]) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    private function seedSubscriptions(int $cafeCount, int $cafeStartId, string $now): void
    {
        $plans = [];
        foreach ([['starter', 'Starter'], ['growth', 'Growth'], ['pro', 'Pro']] as [$slug, $name]) {
            $plans[$slug] = DB::table('subscription_plans')->insertGetId([
                'slug' => $slug,
                'name' => $name,
                'eyebrow' => 'Benchmark fixture',
                'description' => 'Deterministic benchmark plan fixture',
                'status' => 'active',
                'sort_order' => count($plans),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('subscription_plan_features')->insert([
                'subscription_plan_id' => $plans[$slug],
                'feature_code' => 'search_priority',
                'feature_value' => json_encode($slug === 'pro', JSON_THROW_ON_ERROR),
                'is_implemented' => true,
                'sort_order' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $amounts = [
            'starter' => ['monthly' => 149000, 'annual' => 1430400],
            'growth' => ['monthly' => 299000, 'annual' => 2870400],
            'pro' => ['monthly' => 599000, 'annual' => 5750400],
        ];
        $priceIds = [];
        foreach ($plans as $slug => $planId) {
            foreach ($amounts[$slug] as $interval => $amount) {
                $priceIds[$slug][$interval] = DB::table('subscription_plan_prices')->insertGetId([
                    'subscription_plan_id' => $planId,
                    'currency' => 'IDR',
                    'billing_interval' => $interval,
                    'version' => 1,
                    'amount' => $amount,
                    'effective_from' => $now,
                    'effective_until' => null,
                    'is_available' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $statusCycle = ['active', 'trialing', 'past_due', 'expired', 'canceled', 'pending_payment'];
        $subscriptionRows = [];
        for ($index = 8; $index < $cafeCount; $index += 10) {
            $planSlug = match ($index % 3) {
                0 => 'starter',
                1 => 'growth',
                default => 'pro',
            };
            $interval = $index % 2 === 0 ? 'monthly' : 'annual';
            $status = $statusCycle[(int) ($index / 10) % count($statusCycle)];
            if ($status === 'trialing') {
                $planSlug = 'growth';
                $interval = 'monthly';
            }
            $currentStart = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));
            $periodStart = $status === 'trialing'
                ? $currentStart->modify('-4 days')->format('Y-m-d H:i:s')
                : $currentStart->modify('-20 days')->format('Y-m-d H:i:s');
            $periodEnd = $currentStart->modify(match ($status) {
                'past_due' => '-2 days',
                'expired', 'canceled' => '-20 days',
                default => $interval === 'annual' ? '+345 days' : '+10 days',
            })->format('Y-m-d H:i:s');

            $subscriptionRows[] = [
                'cafe_id' => $cafeStartId + $index,
                'subscription_plan_price_id' => $priceIds[$planSlug][$interval],
                'status' => $status,
                'current_period_starts_at' => $status === 'pending_payment' ? null : $periodStart,
                'current_period_ends_at' => $status === 'pending_payment' ? null : $periodEnd,
                'trial_starts_at' => $status === 'trialing' ? $periodStart : null,
                'trial_ends_at' => $status === 'trialing' ? $currentStart->modify('+10 days')->format('Y-m-d H:i:s') : null,
                'grace_period_ends_at' => $status === 'past_due' ? $currentStart->modify('+5 days')->format('Y-m-d H:i:s') : null,
                'cancel_at_period_end' => false,
                'cancellation_scheduled_at' => null,
                'canceled_at' => $status === 'canceled' ? $now : null,
                'ended_at' => $status === 'expired' ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($subscriptionRows, 500) as $chunk) {
            DB::table('subscriptions')->insert($chunk);
        }
    }

    private function seedCatalog(int $cafeCount, int $cafeStartId, int $visitorId, string $now): void
    {
        $categoryStartId = (int) DB::table('menu_categories')->max('id') + 1;
        $zoneStartId = (int) DB::table('table_zones')->max('id') + 1;
        $menuStartId = (int) DB::table('menu_items')->max('id') + 1;
        $tableStartId = (int) DB::table('cafe_tables')->max('id') + 1;
        $categories = [];
        $zones = [];
        $menuItems = [];
        $tables = [];

        for ($index = 0; $index < $cafeCount; $index++) {
            $cafeId = $cafeStartId + $index;
            $categoryId = $categoryStartId + $index;
            $zoneId = $zoneStartId + $index;
            $categories[] = ['id' => $categoryId, 'cafe_id' => $cafeId, 'name' => 'Signature', 'slug' => 'signature', 'created_at' => $now, 'updated_at' => $now];
            $zones[] = ['id' => $zoneId, 'cafe_id' => $cafeId, 'name' => 'Indoor', 'created_at' => $now, 'updated_at' => $now];
            for ($item = 0; $item < 2; $item++) {
                $menuItems[] = [
                    'id' => $menuStartId + ($index * 2) + $item,
                    'cafe_id' => $cafeId,
                    'category_id' => $categoryId,
                    'name' => 'Benchmark Menu '.$index.'-'.$item,
                    'description' => 'Benchmark menu description',
                    'price' => '25000.00',
                    'in_stock' => $item === 0,
                    'barista_recommendation' => $item === 0,
                    'serving_temperature' => 'hot',
                    'created_at' => $now,
                    'updated_at' => $now,
                    'archived_at' => null,
                ];
            }
            $tables[] = [
                'id' => $tableStartId + $index,
                'zone_id' => $zoneId,
                'table_number' => 'T1',
                'capacity' => 4,
                'status' => $index % 5 === 0 ? 'occupied' : 'available',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ([[$categories, 'menu_categories'], [$zones, 'table_zones'], [$menuItems, 'menu_items'], [$tables, 'cafe_tables']] as [$rows, $table]) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        $favoriteRows = [];
        for ($index = 0; $index < min($cafeCount, 50); $index++) {
            $favoriteRows[] = [
                'user_id' => $visitorId,
                'cafe_id' => $cafeStartId + $index,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('favorites')->insert($favoriteRows);

        for ($index = 0; $index < min($cafeCount, 20); $index++) {
            $cafeId = $cafeStartId + $index;
            $orderId = DB::table('orders')->insertGetId([
                'cafe_id' => $cafeId,
                'user_id' => $visitorId,
                'table_id' => $tableStartId + $index,
                'order_code' => 'PHASE431-ORDER-'.$index,
                'order_type' => 'dine-in',
                'status' => $index % 2 === 0 ? 'completed' : 'pending',
                'subtotal' => '25000.00',
                'discount_amount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '25000.00',
                'ordered_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('payments')->insert([
                'order_id' => $orderId,
                'method' => 'cash_on_site',
                'status' => $index % 2 === 0 ? 'paid' : 'pending',
                'amount' => '25000.00',
                'paid_at' => $index % 2 === 0 ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($index % 4 === 0) {
                DB::table('reservations')->insert([
                    'cafe_id' => $cafeId,
                    'user_id' => $visitorId,
                    'table_id' => $tableStartId + $index,
                    'booking_code' => 'PHASE431-RESERVATION-'.$index,
                    'reservation_date' => '2026-01-20',
                    'time_slot' => '10:00-12:00',
                    'guests' => 2,
                    'area' => 'Indoor',
                    'status' => $index % 8 === 0 ? 'confirmed' : 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
