<?php

namespace Tests\Feature\Api;

use App\Models\Cafe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MapAndRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_cafes_api_returns_list_with_coordinates(): void
    {
        Cafe::factory()->create([
            'name' => 'Kopi Batam Test',
            'slug' => 'kopi-batam-test',
            'latitude' => 1.1305,
            'longitude' => 104.0485,
        ]);

        $response = $this->getJson('/api/cafes');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'count',
                'data' => [
                    '*' => ['id', 'name', 'latitude', 'longitude', 'lat', 'lng'],
                ],
            ]);
    }

    public function test_geocode_places_search_returns_matches(): void
    {
        Http::fake(['https://nominatim.openstreetmap.org/*' => Http::response([])]);

        $response = $this->getJson('/api/places/search?q=Grand');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'query',
                'data' => [
                    '*' => ['name', 'display_name', 'lat', 'lng'],
                ],
            ]);
    }

    public function test_route_api_returns_calculated_route_and_instructions(): void
    {
        Http::fake(['https://router.project-osrm.org/*' => Http::response($this->routePayload())]);

        $response = $this->getJson('/api/route?from_lat=1.1305&from_lng=104.0485&to_lat=1.1345&to_lng=104.0090&profile=driving-car');

        $response->assertStatus(200)
            ->assertJsonPath('source', 'osrm')
            ->assertJsonStructure([
                'status',
                'distance',
                'distance_formatted',
                'duration',
                'duration_formatted',
                'coordinates',
                'steps' => [
                    '*' => ['index', 'instruction', 'distance', 'duration'],
                ],
            ]);
    }

    #[TestWith(['/api/cafes?q[]=invalid', 'q'])]
    #[TestWith(['/api/cafes?wifi=unexpected', 'wifi'])]
    #[TestWith(['/api/cafes?radius=-1', 'radius'])]
    #[TestWith(['/api/cafes?from_lat=1.13', 'from_lng'])]
    #[TestWith(['/api/cafes?from_lat=91&from_lng=104', 'from_lat'])]
    #[TestWith(['/api/geocode?q[]=invalid', 'q'])]
    #[TestWith(['/api/route?from_lat=91&from_lng=104&to_lat=1&to_lng=104', 'from_lat'])]
    #[TestWith(['/api/route?from_lat=1&from_lng=181&to_lat=1&to_lng=104', 'from_lng'])]
    #[TestWith(['/api/route?from_lat=1&from_lng=104&to_lat=-91&to_lng=104', 'to_lat'])]
    #[TestWith(['/api/route?from_lat=1&from_lng=104&to_lat=1&to_lng=-181', 'to_lng'])]
    #[TestWith(['/api/route?from_lat=1&from_lng=104&to_lat=1&to_lng=104&profile[]=car', 'profile'])]
    public function test_invalid_api_queries_are_rejected_without_an_external_request(string $url, string $field): void
    {
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field);
        Http::assertNothingSent();
    }

    public function test_invalid_cafe_id_and_overlong_geocode_query_are_rejected(): void
    {
        $this->getJson('/api/cafes/invalid')->assertNotFound();
        $this->getJson('/api/geocode?q='.str_repeat('a', 121))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
        Http::assertNothingSent();
    }

    public function test_cafe_filters_accept_existing_boolean_values_and_zero_radius(): void
    {
        $cafe = Cafe::factory()->create(['coworking' => true, 'latitude' => 1.13, 'longitude' => 104.05]);
        Cafe::factory()->create(['coworking' => true, 'latitude' => 1.14, 'longitude' => 104.06]);

        $this->getJson('/api/cafes?coworking=yes&from_lat=1.13&from_lng=104.05&radius=0')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $cafe->id);
    }

    public function test_geocode_aliases_share_cache_and_provider_cooldown(): void
    {
        $this->freezeTime();
        Http::fake(['https://nominatim.openstreetmap.org/*' => Http::response($this->geocodePayload())]);

        $this->getJson('/api/geocode?q=Kopi+Example')->assertOk()
            ->assertJsonPath('data.0.name', 'Example Coffee');
        $this->getJson('/api/places/search?q=KOPI%20%20EXAMPLE')->assertOk()
            ->assertJsonPath('data.0.name', 'Example Coffee');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->getJson('/api/places/search?q=Other+Query')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '2');
        Http::assertSentCount(1);

        $this->travel(3)->seconds();
        $this->getJson('/api/places/search?q=Other+Query')->assertOk();
        Http::assertSentCount(2);
    }

    #[TestWith(['timeout'])]
    #[TestWith(['provider error'])]
    #[TestWith(['provider redirect'])]
    public function test_geocode_failure_uses_local_results_without_caching_an_outage(string $failure): void
    {
        $this->freezeTime();
        $sequence = Http::sequence();
        if ($failure === 'timeout') {
            $sequence->pushFailedConnection('provider-secret');
        } elseif ($failure === 'provider redirect') {
            $sequence->push('', 302, ['Location' => 'http://outside.example/']);
        } else {
            $sequence->push(['detail' => 'provider-secret'], 503);
        }
        Http::fake(['https://nominatim.openstreetmap.org/*' => $sequence->push($this->geocodePayload())]);

        $url = '/api/places/search?q=Grand';
        $this->getJson($url)->assertOk()->assertJsonFragment(['name' => 'Grand Batam Mall'])
            ->assertDontSee('provider-secret');
        $this->travel(3)->seconds();
        $this->getJson($url)->assertOk()->assertJsonFragment(['name' => 'Example Coffee']);
        Http::assertSentCount(2);
    }

    #[TestWith(['timeout'])]
    #[TestWith(['provider error'])]
    #[TestWith(['malformed data'])]
    public function test_routes_cache_fallback_briefly_and_retry_after_provider_failure(string $failure): void
    {
        $this->freezeTime();
        $sequence = Http::sequence();
        if ($failure === 'timeout') {
            $sequence->pushFailedConnection('provider-secret');
        } elseif ($failure === 'provider error') {
            $sequence->push(['detail' => 'provider-secret'], 503);
        } else {
            $sequence->push(['code' => 'Ok', 'routes' => [['geometry' => ['coordinates' => [['bad']]]]]]);
        }
        Http::fake(['https://router.project-osrm.org/*' => $sequence->push($this->routePayload())]);

        $url = '/api/route?from_lat=1.13&from_lng=104.05&to_lat=1.14&to_lng=104.06';
        $this->getJson($url)->assertOk()->assertJsonPath('source', 'direct-fallback')->assertDontSee('provider-secret');
        $this->getJson($url)->assertOk()->assertJsonPath('source', 'direct-fallback');
        Http::assertSentCount(1);

        $this->travel(31)->seconds();
        $this->getJson($url)->assertOk()->assertJsonPath('source', 'osrm');
        $this->getJson($url.'&profile=car')->assertOk()->assertJsonPath('source', 'osrm');
        Http::assertSentCount(2);
    }

    public function test_named_geocoding_limit_is_shared_by_both_aliases(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->getJson('/api/geocode?q=x')->assertOk();
        }

        $this->getJson('/api/places/search?q=x')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])->getJson('/api/geocode?q=x')->assertOk();
        Http::assertNothingSent();
    }

    public function test_routing_rate_limits_even_when_results_are_cached(): void
    {
        Http::fake(['https://router.project-osrm.org/*' => Http::response($this->routePayload())]);
        $url = '/api/route?from_lat=1.13&from_lng=104.05&to_lat=1.14&to_lng=104.06';

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->getJson($url)->assertOk();
        }

        $this->getJson($url)->assertTooManyRequests()->assertHeader('Retry-After');
        Http::assertSentCount(1);
    }

    public function test_public_cafe_list_and_detail_share_a_rate_limit(): void
    {
        $cafe = Cafe::factory()->create();

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->getJson(route('api.cafes.show', $cafe->id))->assertOk();
        }

        $this->getJson(route('api.cafes.index'))->assertTooManyRequests()->assertHeader('Retry-After');
        Http::assertNothingSent();
    }

    /** @return list<array{name: string, display_name: string, lat: string, lon: string}> */
    private function geocodePayload(): array
    {
        return [[
            'name' => 'Example Coffee',
            'display_name' => 'Example Coffee, Batam',
            'lat' => '1.11',
            'lon' => '104.11',
        ]];
    }

    /** @return array<string, mixed> */
    private function routePayload(): array
    {
        return [
            'code' => 'Ok',
            'routes' => [[
                'distance' => 1000,
                'duration' => 120,
                'geometry' => ['coordinates' => [[104.05, 1.13], [104.06, 1.14]]],
                'legs' => [['steps' => [[
                    'distance' => 1000,
                    'duration' => 120,
                    'maneuver' => ['type' => 'depart'],
                ]]]],
            ]],
        ];
    }
}
