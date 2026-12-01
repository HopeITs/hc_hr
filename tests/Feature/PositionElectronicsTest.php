<?php

namespace Tests\Feature;

use App\Livewire\Position\PositionEdit;
use App\Models\ChecklistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * A position names the electronics its new holders are asked for at
 * onboarding: every item until someone unticks one, stored as null then so an
 * item added later is asked for too.
 */
class PositionElectronicsTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    public function test_the_edit_form_ticks_every_item_and_saves_what_is_unticked(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        ChecklistItem::query()->where('onboarding_group', ChecklistItem::GROUP_ELECTRONICS)->delete();
        $email = ChecklistItem::query()->create(['name' => 'Email', 'order' => 1, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);
        $laptop = ChecklistItem::query()->create(['name' => 'Laptop', 'order' => 2, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);
        $city = $this->makeCity('ALP', '001');
        $position = $this->makePosition($city);
        $position->forceFill(['responsibilities' => 'Teach', 'qualifications' => 'Degree'])->save();
        $hr = $this->makeUser($city, 'HR-ALP', ['positions.update']);

        Livewire::actingAs($hr)->test(PositionEdit::class, ['position' => $position])
            ->assertSet('form.onboarding_electronics', [(string) $email->id, (string) $laptop->id])
            ->assertSee('Laptop')
            ->set('form.onboarding_electronics', [(string) $email->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$email->id], $position->fresh()->onboarding_electronics);

        Livewire::actingAs($hr)->test(PositionEdit::class, ['position' => $position->fresh()])
            ->assertSet('form.onboarding_electronics', [(string) $email->id])
            ->set('form.onboarding_electronics', [(string) $email->id, (string) $laptop->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($position->fresh()->onboarding_electronics);
    }
}
