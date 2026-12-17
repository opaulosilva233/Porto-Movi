<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class StcpRealtimeService
{
    private const STCP_URL = 'https://stcp.pt/api/network/vehicles';

    private const BROKER_URL = 'https://broker.fiware.urbanplatform.portodigital.pt/v2/entities';

    private const CACHE_KEY = 'stcp.realtime.current';

    private const LAST_GOOD_KEY = 'stcp.realtime.last_good';

    private const MAX_POSITION_AGE_SECONDS = 300;

    /**
     * @return array{ok: bool, updatedAt: string, stale: bool, source: string, vehicles: array<int, array<string, mixed>>, error?: string}
     */
    public function vehicles(bool $forceRefresh = false): array
    {
        $now = CarbonImmutable::now('UTC');
        if (! $forceRefresh) {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        }

        foreach (['stcp' => $this->officialVehicles(...), 'fiware' => $this->brokerVehicles(...)] as $source => $fetch) {
            try {
                $vehicles = $fetch($now);
            } catch (Throwable) {
                continue;
            }
            if ($vehicles === []) {
                continue;
            }

            usort($vehicles, fn (array $a, array $b): int => strnatcasecmp($a['line'], $b['line']));
            $payload = [
                'ok' => true,
                'updatedAt' => $now->subSeconds(min(array_column($vehicles, 'ageSec')))->toIso8601String(),
                'stale' => false,
                'source' => $source,
                'vehicles' => $vehicles,
            ];

            Cache::put(self::LAST_GOOD_KEY, $payload, self::MAX_POSITION_AGE_SECONDS);
            Cache::put(self::CACHE_KEY, $payload, 8);

            return $payload;
        }

        $lastGood = Cache::get(self::LAST_GOOD_KEY);
        $vehicles = [];
        foreach ($lastGood['vehicles'] ?? [] as $vehicle) {
            $age = $this->observationAge($vehicle['observedAt'], $now);
            if ($age !== null) {
                $vehicles[] = [...$vehicle, 'ageSec' => $age];
            }
        }

        $payload = [
            'ok' => false,
            'updatedAt' => $vehicles === [] ? $now->toIso8601String() : $lastGood['updatedAt'],
            'stale' => $vehicles !== [],
            'source' => $vehicles === [] ? 'stcp' : $lastGood['source'],
            'vehicles' => $vehicles,
            'error' => $vehicles === []
                ? 'Sem posições GPS recentes da STCP. Os horários programados estão em Paragens.'
                : 'Não foi possível atualizar o feed em tempo real.',
        ];
        Cache::put(self::CACHE_KEY, $payload, 8);

        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    private function officialVehicles(CarbonImmutable $now): array
    {
        $response = Http::acceptJson()->connectTimeout(2)->timeout(4)->get(self::STCP_URL)->throw()->json();
        if (($response['success'] ?? false) !== true || ! is_array($response['vehicles'] ?? null)) {
            return [];
        }

        $vehicles = [];
        $patterns = $this->patterns();
        foreach ($response['vehicles'] as $vehicle) {
            $id = $vehicle['vehicle_id'] ?? null;
            $line = strtoupper(trim((string) ($vehicle['route_id'] ?? '')));
            $lat = $vehicle['latitude'] ?? null;
            $lon = $vehicle['longitude'] ?? null;
            $observedAt = $vehicle['timestamp'] ?? $response['timestamp'] ?? null;
            $age = $this->observationAge($observedAt, $now);
            if (! is_string($id) || $id === '' || preg_match('/^[A-Z0-9]{1,12}$/D', $line) !== 1
                || ! is_numeric($lat) || ! is_numeric($lon) || $age === null) {
                continue;
            }

            $pattern = explode('|', $id, 2)[0];
            $patternInfo = $patterns[$pattern] ?? null;
            $vehicles[$id] = [
                'id' => $id,
                'line' => $line,
                'pattern' => $patternInfo !== null ? $pattern : null,
                'headsign' => $patternInfo['headsign'] ?? null,
                'directionId' => $patternInfo['directionId'] ?? (isset($vehicle['direction_id']) ? (int) $vehicle['direction_id'] : null),
                'shapeId' => $patternInfo['shapeId'] ?? null,
                'lat' => (float) $lat,
                'lon' => (float) $lon,
                'bearing' => (float) ($vehicle['bearing'] ?? 0),
                'speedKmh' => null,
                'observedAt' => $observedAt,
                'ageSec' => $age,
            ];
        }

        return array_values($vehicles);
    }

    /** @return array<int, array<string, mixed>> */
    private function brokerVehicles(CarbonImmutable $now): array
    {
        $entities = Http::acceptJson()->connectTimeout(2)->timeout(4)
            ->get(self::BROKER_URL, ['q' => 'vehicleType==bus', 'limit' => 1000])->throw()->json();

        return is_array($entities) ? $this->normalize($entities, $now) : [];
    }

    /**
     * @param  array<int, mixed>  $entities
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $entities, CarbonImmutable $now): array
    {
        $vehicles = [];
        $patterns = $this->patterns();

        foreach ($entities as $entity) {
            if (! is_array($entity)) {
                continue;
            }

            $coordinates = data_get($entity, 'location.value.coordinates');
            if (! is_array($coordinates) || count($coordinates) < 2) {
                continue;
            }

            $line = null;
            $directionId = null;
            $pattern = null;
            $annotations = data_get($entity, 'annotations.value', []);
            if (is_array($annotations)) {
                foreach ($annotations as $annotation) {
                    if (! is_string($annotation)) {
                        continue;
                    }
                    if (str_starts_with($annotation, 'stcp:route:')) {
                        $line = substr($annotation, strlen('stcp:route:'));
                    } elseif (str_starts_with($annotation, 'stcp:sentido:')) {
                        $directionId = (int) substr($annotation, strlen('stcp:sentido:'));
                    } elseif (str_starts_with($annotation, 'stcp:nr_viagem:')) {
                        $trip = substr($annotation, strlen('stcp:nr_viagem:'));
                        $pattern = trim(explode('|', $trip)[0] ?? '') ?: null;
                    }
                }
            }

            if ($line === null) {
                $name = data_get($entity, 'name.value');
                if (is_string($name) && preg_match('/^STCP\s+(\S+)\s/', $name, $matches) === 1) {
                    $line = $matches[1];
                }
            }
            if ($line === null || ! is_numeric($coordinates[0]) || ! is_numeric($coordinates[1])) {
                continue;
            }

            $observedAt = data_get($entity, 'observationDateTime.value');
            $age = $this->observationAge($observedAt, $now);
            if ($age === null) {
                continue;
            }

            $entityId = (string) ($entity['id'] ?? '');
            $vehicleId = (string) data_get($entity, 'fleetVehicleId.value', preg_replace('/^urn:ngsi-ld:Vehicle:porto:stcp:bus:/', '', $entityId));
            $patternInfo = $pattern !== null ? ($patterns[$pattern] ?? null) : null;
            $vehicles[] = [
                'id' => $vehicleId,
                'line' => strtoupper(trim($line)),
                'pattern' => $pattern,
                'headsign' => $patternInfo['headsign'] ?? null,
                'directionId' => $patternInfo['directionId'] ?? $directionId,
                'shapeId' => $patternInfo['shapeId'] ?? null,
                'lat' => (float) $coordinates[1],
                'lon' => (float) $coordinates[0],
                'bearing' => (float) data_get($entity, 'heading.value', data_get($entity, 'bearing.value', 0)),
                'speedKmh' => round((float) data_get($entity, 'speed.value', 0) * 3.6, 1),
                'observedAt' => $observedAt,
                'ageSec' => $age,
            ];
        }

        return $vehicles;
    }

    private function observationAge(mixed $value, CarbonImmutable $now): ?int
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $seconds = CarbonImmutable::parse($value, 'UTC')->diffInSeconds($now);
        } catch (Throwable) {
            return null;
        }

        return $seconds >= -60 && $seconds <= self::MAX_POSITION_AGE_SECONDS ? max(0, (int) $seconds) : null;
    }

    /**
     * @return array<string, array{headsign: string|null, directionId: int|null, shapeId: string|null}>
     */
    private function patterns(): array
    {
        if (! Schema::hasTable('stcp_trip_patterns')) {
            return [];
        }

        /** @var array<string, array{headsign: string|null, directionId: int|null, shapeId: string|null}> $patterns */
        $patterns = Cache::remember('stcp.gtfs.patterns', 3600, function (): array {
            $result = [];
            foreach (DB::table('stcp_trip_patterns')->get(['pattern', 'headsign', 'direction_id', 'shape_id']) as $row) {
                $result[(string) $row->pattern] = [
                    'headsign' => $row->headsign !== null ? (string) $row->headsign : null,
                    'directionId' => $row->direction_id !== null ? (int) $row->direction_id : null,
                    'shapeId' => $row->shape_id !== null ? (string) $row->shape_id : null,
                ];
            }

            return $result;
        });

        return $patterns;
    }
}
