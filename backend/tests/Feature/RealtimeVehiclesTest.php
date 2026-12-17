<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RealtimeVehiclesTest extends TestCase
{
    public function test_it_prefers_the_stcp_map_and_uses_its_snapshot_timestamp_when_needed(): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'stcp.pt/api/network/vehicles' => Http::response([
                'success' => true,
                'timestamp' => now()->subSeconds(5)->toIso8601String(),
                'vehicles' => [
                    ['vehicle_id' => '107_0_1|352|D6', 'route_id' => '107', 'direction_id' => 0,
                        'latitude' => 41.1593, 'longitude' => -8.5785, 'bearing' => 156, 'timestamp' => null],
                    ['vehicle_id' => '200_0_1|352|D6', 'route_id' => '200', 'direction_id' => 0,
                        'latitude' => 41.16, 'longitude' => -8.579, 'bearing' => 0,
                        'timestamp' => now()->subDay()->toIso8601String()],
                ],
            ]),
        ]);

        $this->getJson('/api/vehicles')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.source', 'stcp')
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.vehicles.0.line', '107')
            ->assertJsonPath('data.vehicles.0.speedKmh', null);
    }

    public function test_it_normalizes_fiware_vehicles(): void
    {
        Cache::flush();
        Http::fake([
            'stcp.pt/api/network/vehicles' => Http::response([], 503),
            'broker.fiware.urbanplatform.portodigital.pt/*' => Http::response([[
                'id' => 'urn:ngsi-ld:Vehicle:porto:stcp:bus:1833',
                'annotations' => ['value' => ['stcp:route:107', 'stcp:sentido:0', 'stcp:nr_viagem:107_0_1|291']],
                'fleetVehicleId' => ['value' => '1833'],
                'location' => ['value' => ['coordinates' => [-8.5785, 41.1593]]],
                'heading' => ['value' => 8],
                'speed' => ['value' => 3.9],
                'observationDateTime' => ['value' => now()->subSeconds(5)->toIso8601String()],
            ]], 200),
        ]);

        $this->getJson('/api/vehicles')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.source', 'fiware')
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.vehicles.0.id', '1833')
            ->assertJsonPath('data.vehicles.0.line', '107')
            ->assertJsonPath('data.vehicles.0.speedKmh', 14);
    }

    public function test_it_reports_when_the_feed_has_no_recent_gps_positions(): void
    {
        Cache::flush();
        Http::fake([
            'stcp.pt/api/network/vehicles' => Http::response([], 503),
            'broker.fiware.urbanplatform.portodigital.pt/*' => Http::response([
                [
                    'annotations' => ['value' => ['stcp:route:107']],
                    'location' => ['value' => ['coordinates' => [-8.5785, 41.1593]]],
                    'observationDateTime' => ['value' => now()->subDays(13)->toIso8601String()],
                ],
                [
                    'annotations' => ['value' => ['stcp:route:200']],
                    'location' => ['value' => ['coordinates' => [-8.579, 41.16]]],
                ],
            ]),
        ]);

        $this->getJson('/api/vehicles')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.count', 0)
            ->assertJsonPath('data.vehicles', []);
    }
}
