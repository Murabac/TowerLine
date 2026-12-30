<?php

namespace App\Support;

use App\Models\Operator;
use App\Models\Region;
use Illuminate\Support\Facades\DB;

class TowerNameGenerator
{
    /**
     * The next official tower ID, e.g. "SL-MAR-TEL-0001": Somaliland, region, operator at
     * registration, number. The number runs per region across all operators, so region and
     * number alone identify a tower even after it is sold. The region's counter only goes up,
     * so the ID of a deleted tower is never given out again.
     *
     * shortcut: regions are told apart by their first three letters, give them a code column
     * if a new region ever shares them.
     */
    public static function generate(int $operatorId, int $regionId): string
    {
        return DB::transaction(function () use ($operatorId, $regionId) {
            $region = Region::query()->lockForUpdate()->findOrFail($regionId);
            $region->increment('tower_sequence');

            return sprintf(
                'SL-%s-%s-%04d',
                self::codeSegment($region->name_en),
                Operator::query()->findOrFail($operatorId)->code,
                $region->tower_sequence,
            );
        });
    }

    public static function codeSegment(string $label): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $label) ?? '');

        return str_pad(substr($letters, 0, 3), 3, 'X');
    }

    /**
     * A three-letter operator code that is not in $taken.
     *
     * @param  list<string>  $taken
     */
    public static function operatorCode(string $name, array $taken): string
    {
        $base = self::codeSegment($name);
        $candidates = [
            // Both would be "SOM".
            match (strtolower(trim($name))) {
                'somtel' => 'SMT',
                'somcable' => 'SMC',
                default => $base,
            },
            ...array_map(fn (string $letter) => substr($base, 0, 2).$letter, range('A', 'Z')),
        ];

        return array_values(array_diff($candidates, $taken))[0]
            ?? throw new \RuntimeException("No free three-letter code for operator [{$name}].");
    }
}
