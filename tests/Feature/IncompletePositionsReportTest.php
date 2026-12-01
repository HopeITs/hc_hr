<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * positions:incomplete lists the positions the form cannot save (no
 * responsibilities or qualifications), reads only, and exports the list.
 */
class IncompletePositionsReportTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    public function test_it_lists_only_active_positions_missing_a_field_and_writes_nothing(): void
    {
        $city = $this->makeCity('LAT', '005');
        $complete = $this->makePosition($city, ['title_en' => 'Complete', 'responsibilities' => 'Teach', 'qualifications' => 'Degree']);
        $empty = $this->makePosition($city, ['title_en' => 'Empty both']);
        $blank = $this->makePosition($city, ['title_en' => 'Blank duties', 'responsibilities' => '   ', 'qualifications' => 'Degree']);
        $inactive = $this->makePosition($city, ['title_en' => 'Old', 'is_active' => false]);
        $before = $empty->fresh()->updated_at;

        $this->artisan('positions:incomplete')
            ->expectsOutputToContain('Empty both')
            ->expectsOutputToContain('Blank duties')
            ->doesntExpectOutputToContain('Complete')
            ->doesntExpectOutputToContain('Old')
            ->expectsOutputToContain('2 position(s)')
            ->assertSuccessful();

        $this->artisan('positions:incomplete --inactive')->expectsOutputToContain('Old')->assertSuccessful();
        $this->assertEquals($before, $empty->fresh()->updated_at);
        $this->assertNotNull($complete->fresh());
        $this->assertSame('   ', $blank->fresh()->responsibilities);
        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_it_exports_the_list_and_says_so_when_nothing_is_missing(): void
    {
        Excel::fake();
        $city = $this->makeCity('LAT', '005');
        $this->makePosition($city, ['title_en' => 'Empty both']);

        $this->artisan('positions:incomplete --export=reports/incomplete.xlsx')->assertSuccessful();
        Excel::assertStored('reports/incomplete.xlsx', fn ($export) => $export->collection()->count() === 1
            && $export->collection()->first()[7] === 'responsibilities, qualifications');

        \App\Models\Position::query()->update(['responsibilities' => 'Teach', 'qualifications' => 'Degree']);
        $this->artisan('positions:incomplete')->expectsOutputToContain('Every position has')->assertSuccessful();
    }
}
