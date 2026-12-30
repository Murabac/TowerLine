<?php

namespace Tests\Unit;

use App\Models\Operator;
use App\Models\Region;
use App\Models\Tower;
use App\Support\TowerNameGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class TowerNameGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_number_runs_per_region_across_operators(): void
    {
        $maroodi = $this->region('Maroodi Jeex');
        $sahil = $this->region('Sahil');
        $telesom = $this->operator('Telesom');
        $somtel = $this->operator('Somtel');

        $this->assertSame('SL-MAR-TEL-0001', $this->tower($maroodi, $telesom)->name);
        $this->assertSame('SL-MAR-SMT-0002', $this->tower($maroodi, $somtel)->name);
        $this->assertSame('SL-SAH-TEL-0001', $this->tower($sahil, $telesom)->name);
    }

    public function test_deleted_id_is_never_given_out_again(): void
    {
        $region = $this->region('Sool');
        $operator = $this->operator('Telesom');

        $this->tower($region, $operator)->delete();

        $this->assertSame('SL-SOO-TEL-0002', $this->tower($region, $operator)->name);
    }

    public function test_id_survives_a_new_operator_and_region_and_cannot_be_edited(): void
    {
        $tower = $this->tower($this->region('Awdal'), $this->operator('Telesom'));

        $tower->update(['operator_id' => $this->operator('Astaan')->id, 'region_id' => $this->region('Sanaag')->id]);
        $this->assertSame('SL-AWD-TEL-0001', $tower->fresh()->name);

        $this->expectException(LogicException::class);
        $tower->update(['name' => 'SL-SAN-AST-0001']);
    }

    public function test_operators_never_share_a_code(): void
    {
        $this->assertSame('SMT', $this->operator('Somtel')->code);
        $this->assertSame('SMC', $this->operator('Somcable')->code);
        $this->assertSame('TEL', $this->operator('Telesom')->code);
        $this->assertSame('TEA', $this->operator('Telecom Plus')->code);
        $this->assertSame('TEB', TowerNameGenerator::operatorCode('Telenet', ['TEL', 'TEA']));
    }

    private function region(string $name): Region
    {
        return Region::query()->create(['name_en' => $name, 'name_so' => $name]);
    }

    private function operator(string $name): Operator
    {
        return Operator::query()->create(['name' => $name, 'category' => 'telecom', 'color' => '#0F766E']);
    }

    private function tower(Region $region, Operator $operator): Tower
    {
        return Tower::query()->create([
            'latitude' => 9.56,
            'longitude' => 44.07,
            'region_id' => $region->id,
            'operator_id' => $operator->id,
            'type' => 'monopole',
            'height_m' => 40,
            'status' => 'active',
        ]);
    }
}
