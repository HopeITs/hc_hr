<?php

namespace Tests\Feature\Recruitment;

use App\Livewire\Recruitment\Indicators\EvaluationCatalogue;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\RecruitmentEvaluationIndicator;
use App\Services\RecruitmentEvaluationIndicators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

class RecruitmentEvaluationIndicatorsTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    public function test_center_keeper_fallback_gives_way_to_the_m5_title_list(): void
    {
        $position = new Position(['title_en' => ' CENTER KEEPER ', 'title_ar' => 'مدبرة مركز']);
        $position->setRelation('jobLevel', null);

        $this->assertContains('safety', $this->keys($position));

        config(['recruitment.no_application_position_titles' => []]);
        $this->assertNotContains('safety', $this->keys($position));

        config(['recruitment.no_application_position_titles' => ['Site Steward']]);
        $this->assertNotContains('safety', $this->keys($position));

        $position->title_en = 'site steward';
        $this->assertContains('safety', $this->keys($position));
    }

    public function test_scope_resolution_combines_only_active_applicable_indicators(): void
    {
        $position = new Position(['title_en' => 'Officer', 'department_id' => 1]);
        $position->setRelation('jobLevel', (new JobLevel)->forceFill(['grade' => 3]));
        $this->assertContains('leadership', $this->keys($position));
        $this->assertContains('confidentiality', $this->keys($position));

        foreach (['T1' => 'test_child_protection', 'T2' => 'test_field_work', 'T3' => 'test_mentoring'] as $slug => $key) {
            $programId = DB::table('programs')->insertGetId(['name' => $slug, 'slug' => $slug, 'code' => $slug]);
            RecruitmentEvaluationIndicator::query()->create([
                'key' => $key,
                'scope' => 'programme',
                'program_id' => $programId,
                'label_en' => 'Programme indicator',
                'label_ar' => 'مؤشر البرنامج',
                'sort_order' => 100,
            ]);

            $position->program_id = $programId;
            $keys = $this->keys($position);
            $this->assertContains($key, $keys);
            $this->assertNotContains('confidentiality', $keys);
            $this->assertCount(7, $keys);
        }

        $position->program_id = null;
        $position->department_id = null;
        $position->setRelation('jobLevel', null);
        RecruitmentEvaluationIndicator::query()->where('key', 'availability')->update(['is_active' => false]);
        $this->assertSame(
            ['mission_alignment', 'effective_communication', 'willingness_to_learn', 'technical_skills'],
            $this->keys($position),
        );
    }

    public function test_catalogue_requires_matching_rules_permission(): void
    {
        $city = $this->makeCity('HMS', '002');
        $withoutPermission = $this->makeUser($city, 'HR-HMS');
        $manager = $this->makeUser($city, 'HR-HMS', ['recruitment-indicators.manage']);

        $this->actingAs($withoutPermission);
        Livewire::test(EvaluationCatalogue::class)->assertForbidden();

        $this->actingAs($manager);
        Livewire::test(EvaluationCatalogue::class)
            ->set('labelEn', 'Test indicator')
            ->set('labelAr', 'مؤشر اختبار')
            ->set('sortOrder', 42)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('recruitment_evaluation_indicators', [
            'label_en' => 'Test indicator',
            'scope' => 'general',
            'sort_order' => 42,
        ]);
    }

    private function keys(Position $position): array
    {
        return app(RecruitmentEvaluationIndicators::class)->forPosition($position)->pluck('key')->all();
    }
}
