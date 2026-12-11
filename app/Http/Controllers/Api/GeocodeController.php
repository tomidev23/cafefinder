<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GeocodeController extends Controller
{
    /**
     * Curated landmarks and hubs in Batam for instant, reliable matching.
     *
     * @var list<array{name: string, display_name: string, lat: float, lng: float, type: string}>
     */
    protected array $batamLandmarks = [
        [
            'name' => 'Grand Batam Mall',
            'display_name' => 'Grand Batam Mall, Jl. Pembangunan, Batu Selicin, Lubuk Baja',
            'lat' => 1.1345,
            'lng' => 104.0090,
            'type' => 'mall',
        ],
        [
            'name' => 'One Batam Mall',
            'display_name' => 'One Batam Mall, Jl. Engku Putri No.1, Batam Center, Teluk Tering',
            'lat' => 1.1310,
            'lng' => 104.0495,
            'type' => 'mall',
        ],
        [
            'name' => 'Mega Mall Batam Centre',
            'display_name' => 'Mega Mall Batam Centre, Jl. Engku Putri, Teluk Tering, Batam Center',
            'lat' => 1.1290,
            'lng' => 104.0545,
            'type' => 'mall',
        ],
        [
            'name' => 'Nagoya Hill Shopping Mall',
            'display_name' => 'Nagoya Hill Shopping Mall, Jl. Teuku Umar No.1, Lubuk Baja',
            'lat' => 1.1448,
            'lng' => 104.0152,
            'type' => 'mall',
        ],
        [
            'name' => 'BCS Mall (Batam City Square)',
            'display_name' => 'Batam City Square (BCS), Jl. Bunga Raya, Penuin, Lubuk Baja',
            'lat' => 1.1385,
            'lng' => 104.0125,
            'type' => 'mall',
        ],
        [
            'name' => 'Batam Centre International Ferry Terminal',
            'display_name' => 'Pelabuhan Ferry Internasional Batam Center, Teluk Tering',
            'lat' => 1.1298,
            'lng' => 104.0570,
            'type' => 'transport',
        ],
        [
            'name' => 'Harbour Bay Ferry Terminal & Downtown',
            'display_name' => 'Pelabuhan Harbour Bay, Jl. Duyung, Sungai Jodoh, Batu Ampar',
            'lat' => 1.1555,
            'lng' => 103.9925,
            'type' => 'transport',
        ],
        [
            'name' => 'Bandara Internasional Hang Nadim',
            'display_name' => 'Bandar Udara Internasional Hang Nadim, Batu Besar, Nongsa',
            'lat' => 1.1215,
            'lng' => 104.1165,
            'type' => 'transport',
        ],
        [
            'name' => 'Alun-Alun Engku Putri Batam Center',
            'display_name' => 'Alun-Alun Engku Putri, Komplek Kantor Walikota Batam Center',
            'lat' => 1.1280,
            'lng' => 104.0515,
            'type' => 'landmark',
        ],
        [
            'name' => 'Kepri Mall & Simpang Kabil',
            'display_name' => 'Kepri Mall, Simpang Kabil, Sukajadi, Batam Kota',
            'lat' => 1.1160,
            'lng' => 104.0380,
            'type' => 'mall',
        ],
        [
            'name' => 'Dermaga Culinary Sukajadi',
            'display_name' => 'Komplek Dermaga Culinary Paradise, Sukajadi, Batam Kota',
            'lat' => 1.1190,
            'lng' => 104.0315,
            'type' => 'landmark',
        ],
        [
            'name' => 'Batam Center (Pusat Kota)',
            'display_name' => 'Kawasan Pemerintahan & Bisnis Batam Center, Teluk Tering',
            'lat' => 1.1305,
            'lng' => 104.0485,
            'type' => 'area',
        ],
        [
            'name' => 'Nagoya / Lubuk Baja',
            'display_name' => 'Kawasan Bisnis & Kuliner Nagoya, Lubuk Baja',
            'lat' => 1.1440,
            'lng' => 104.0160,
            'type' => 'area',
        ],
        [
            'name' => 'Penuin',
            'display_name' => 'Kawasan Kuliner & Pasar Penuin, Lubuk Baja',
            'lat' => 1.1390,
            'lng' => 104.0135,
            'type' => 'area',
        ],
        [
            'name' => 'Batu Aji (Mitra Mall)',
            'display_name' => 'Kawasan Batu Aji & Mitra Mall, Tembesi',
            'lat' => 1.0520,
            'lng' => 103.9870,
            'type' => 'area',
        ],
        [
            'name' => 'Tiban Center',
            'display_name' => 'Tiban Center & Wisata Kuliner Tiban, Sekupang',
            'lat' => 1.1120,
            'lng' => 103.9780,
            'type' => 'area',
        ],
        [
            'name' => 'Bengkong Golden Prawn',
            'display_name' => 'Kawasan Wisata Bahari Bengkong & Golden Prawn',
            'lat' => 1.1580,
            'lng' => 104.0320,
            'type' => 'area',
        ],
        [
            'name' => 'Pasir Putih Ocarina',
            'display_name' => 'Mega Wisata Ocarina & Kawasan Pasir Putih, Batam Kota',
            'lat' => 1.1500,
            'lng' => 104.0410,
            'type' => 'landmark',
        ],
    ];

    /**
     * Search addresses, landmarks, or areas.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['bail', 'nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
        ]);
        $rawQuery = Str::squish($validated['q'] ?? '');

        if (mb_strlen($rawQuery) < 2) {
            return response()->json([
                'status' => 'success',
                'query' => $rawQuery,
                'data' => array_slice($this->batamLandmarks, 0, 8),
            ]);
        }

        $queryLower = mb_strtolower($rawQuery);
        $results = [];

        // 1. Search in local curated landmarks
        foreach ($this->batamLandmarks as $landmark) {
            $nameMatch = str_contains(mb_strtolower($landmark['name']), $queryLower);
            $displayMatch = str_contains(mb_strtolower($landmark['display_name']), $queryLower);

            if ($nameMatch || $displayMatch) {
                $results[] = $landmark;
            }
        }

        // 2. Query Nominatim OpenStreetMap API with cache
        $providerUrl = config('services.nominatim.url');
        $cacheKey = 'geocode_osm_v2_'.hash('sha256', $providerUrl.'|'.$queryLower);
        $osmResults = Cache::get($cacheKey);

        if ($osmResults === null) {
            if (! Cache::add('nominatim_request_cooldown', true, 2)) {
                return response()->json(['message' => 'Terlalu banyak permintaan pencarian. Silakan coba lagi.'], 429, ['Retry-After' => '2']);
            }

            $osmResults = $this->fetchResults($providerUrl, $rawQuery);

            if ($osmResults !== null) {
                Cache::put($cacheKey, $osmResults, now()->addHours(12));
            }
        }

        // Combine local results first, then OSM results
        foreach ($osmResults ?? [] as $item) {
            // Avoid duplicate coordinates
            $isDuplicate = false;
            foreach ($results as $existing) {
                if (abs($existing['lat'] - $item['lat']) < 0.001 && abs($existing['lng'] - $item['lng']) < 0.001) {
                    $isDuplicate = true;
                    break;
                }
            }

            if (! $isDuplicate) {
                $results[] = $item;
            }
        }

        return response()->json([
            'status' => 'success',
            'query' => $rawQuery,
            'data' => array_slice($results, 0, 10),
        ]);
    }

    /** @return list<array{name: string, display_name: string, lat: float, lng: float, type: string}>|null */
    private function fetchResults(string $providerUrl, string $query): ?array
    {
        try {
            $response = Http::acceptJson()->withHeaders([
                'User-Agent' => 'CafeFinder/1.0 (contact@cafefinder.id)',
                'Accept-Language' => 'id,en',
            ])->withoutRedirecting()->connectTimeout(2)->timeout(3)->get($providerUrl, [
                'q' => $query.', Batam',
                'format' => 'json',
                'addressdetails' => 1,
                'limit' => 5,
                'countrycodes' => 'id',
                'viewbox' => '103.85,1.25,104.25,1.00',
                'bounded' => 0,
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $data = $response->successful() ? $response->json() : null;

        if (! is_array($data) || ! array_is_list($data)) {
            return null;
        }

        $results = [];

        foreach (array_slice($data, 0, 5) as $item) {
            if (! is_array($item) || ! is_numeric($item['lat'] ?? null) || ! is_numeric($item['lon'] ?? null)
                || abs((float) $item['lat']) > 90 || abs((float) $item['lon']) > 180
                || ! is_string($item['display_name'] ?? null)) {
                continue;
            }

            $results[] = [
                'name' => is_string($item['name'] ?? null) && $item['name'] !== ''
                    ? $item['name']
                    : explode(',', $item['display_name'])[0],
                'display_name' => $item['display_name'],
                'lat' => (float) $item['lat'],
                'lng' => (float) $item['lon'],
                'type' => is_string($item['type'] ?? null) ? $item['type'] : 'address',
            ];
        }

        return $data !== [] && $results === [] ? null : $results;
    }
}
