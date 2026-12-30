<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * How a tower's coordinates were captured, as reported by the registration form.
 */
class TowerLocation
{
    /** gps_adjusted: read by GPS, then the pin was moved a little on the map. */
    public const SOURCES = ['gps', 'gps_adjusted', 'map', 'typed'];

    /** A phone reaches this in the open; anything worse deserves another try. */
    public const GOOD_ACCURACY_METERS = 10;

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'location_source' => ['nullable', Rule::in(self::SOURCES)],
            'location_accuracy_m' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    /**
     * Accuracy only means something for a GPS reading.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{location_source: ?string, location_accuracy_m: ?int}
     */
    public static function capture(array $attributes): array
    {
        $source = $attributes['location_source'] ?? null;
        $accuracy = $attributes['location_accuracy_m'] ?? null;

        return [
            'location_source' => $source,
            'location_accuracy_m' => self::isGps($source) && $accuracy !== null ? (int) $accuracy : null,
        ];
    }

    public static function label(?string $source, ?int $accuracy): string
    {
        return __('app.towers.location_sources.'.($source ?? 'unknown'), ['meters' => $accuracy ?? '?']);
    }

    public static function needsCheck(?string $source, ?int $accuracy): bool
    {
        return ! self::isGps($source) || $accuracy === null || $accuracy > self::GOOD_ACCURACY_METERS;
    }

    private static function isGps(?string $source): bool
    {
        return in_array($source, ['gps', 'gps_adjusted'], true);
    }
}
