<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class DeliveryRoutePlanner
{
    public function plan(array $origin, array $stops): array
    {
        $coordinates = [[$origin['longitude'], $origin['latitude']]];
        foreach ($stops as $stop) {
            $coordinates[] = [$stop['longitude'], $stop['latitude']];
        }

        $matrix = $this->roadMatrix($coordinates);
        $remaining = array_keys($stops);
        $current = 0;
        $ordered = [];
        $totalDistance = 0.0;
        $totalDuration = 0.0;

        while ($remaining !== []) {
            $next = null;
            $best = INF;
            foreach ($remaining as $index) {
                $destinationIndex = $index + 1;
                $distance = $matrix['distances'][$current][$destinationIndex] ?? null;
                $score = is_numeric($distance)
                    ? (float) $distance
                    : $this->distanceMeters($coordinates[$current], $coordinates[$destinationIndex]);
                if ($score < $best) {
                    $best = $score;
                    $next = $index;
                }
            }

            $destinationIndex = $next + 1;
            $distance = $matrix['distances'][$current][$destinationIndex] ?? $this->distanceMeters($coordinates[$current], $coordinates[$destinationIndex]);
            $duration = $matrix['durations'][$current][$destinationIndex] ?? null;
            $ordered[] = $stops[$next] + [
                'sequence' => count($ordered) + 1,
                'distance_from_previous_km' => round($distance / 1000, 2),
                'estimated_minutes_from_previous' => is_numeric($duration) ? (int) ceil($duration / 60) : null,
            ];
            $totalDistance += $distance;
            if (is_numeric($duration)) {
                $totalDuration += $duration;
            }
            $current = $destinationIndex;
            $remaining = array_values(array_filter($remaining, fn ($value) => $value !== $next));
        }

        return [
            'method' => $matrix['road'] ? 'road_network' : 'straight_line_estimate',
            'stops' => $ordered,
            'total_distance_km' => round($totalDistance / 1000, 2),
            'estimated_duration_minutes' => $matrix['road'] ? (int) ceil($totalDuration / 60) : null,
        ];
    }

    private function roadMatrix(array $coordinates): array
    {
        $baseUrl = trim((string) config('services.routing.base_url'));
        if ($baseUrl === '') {
            return ['road' => false, 'distances' => [], 'durations' => []];
        }

        try {
            $path = implode(';', array_map(fn ($point) => $point[0].','.$point[1], $coordinates));
            $response = Http::timeout(6)->get(rtrim($baseUrl, '/').'/table/v1/driving/'.$path, [
                'annotations' => 'distance,duration',
            ]);
            if ($response->successful()
                && is_array($response->json('distances'))
                && is_array($response->json('durations'))) {
                return [
                    'road' => true,
                    'distances' => $response->json('distances'),
                    'durations' => $response->json('durations'),
                ];
            }
        } catch (\Throwable) {
            // Routing is optional; use a clearly labelled straight-line estimate.
        }

        return ['road' => false, 'distances' => [], 'durations' => []];
    }

    private function distanceMeters(array $from, array $to): float
    {
        $lat1 = deg2rad($from[1]);
        $lat2 = deg2rad($to[1]);
        $latDelta = $lat2 - $lat1;
        $lonDelta = deg2rad($to[0] - $from[0]);
        $a = sin($latDelta / 2) ** 2 + cos($lat1) * cos($lat2) * sin($lonDelta / 2) ** 2;

        return 6371008.8 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
