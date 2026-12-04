<?php

namespace Tests\Feature;

use App\Livewire\Auth\RoleSwitcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * The account menu lists the roles at once (no "Switch" button to open them):
 * the active one first, ticked and not pressable, every other one a row that
 * makes it active.
 */
class AccountMenuRolesTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    public function test_the_active_role_is_listed_first_and_marked_and_the_others_switch(): void
    {
        $user = $this->makeUser($this->makeCity('ALP', '001'), 'HR-ALP');
        $staff = Role::findOrCreate('staff', 'web');
        $user->assignRole($staff);
        $user->roles()->updateExistingPivot($staff->id, ['is_active' => false]);

        $html = Livewire::actingAs($user)
            ->test(RoleSwitcher::class, ['onlySwitchables' => true, 'showCurrent' => true])
            ->html();

        $current = strpos($html, 'data-current-role');
        $this->assertNotFalse($current);
        $this->assertStringContainsString('aria-current="true"', $html);
        $this->assertStringContainsString(role_label('HR-ALP'), substr($html, $current, 1200));
        $this->assertStringNotContainsString("switchTo('HR-ALP')", $html);

        $this->assertStringContainsString("switchTo('staff')", $html);
        $this->assertLessThan(strpos($html, "switchTo('staff')"), $current);
    }

    public function test_without_show_current_only_the_other_roles_are_listed(): void
    {
        $user = $this->makeUser($this->makeCity('ALP', '001'), 'HR-ALP');
        $staff = Role::findOrCreate('staff', 'web');
        $user->assignRole($staff);
        $user->roles()->updateExistingPivot($staff->id, ['is_active' => false]);

        $html = Livewire::actingAs($user)->test(RoleSwitcher::class, ['onlySwitchables' => true])->html();

        $this->assertStringNotContainsString('data-current-role', $html);
        $this->assertStringContainsString("switchTo('staff')", $html);
    }
}
