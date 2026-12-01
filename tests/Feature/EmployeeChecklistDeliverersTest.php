<?php

namespace Tests\Feature;

use App\Livewire\Employee\EmployeeEdit;
use App\Models\Checklist;
use App\Models\ChecklistItem;
use App\Models\City;
use App\Models\DefaultDeliverable;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * The employee's checklist tab after a hire: the hire already asked IT for the
 * electronics, and the card and "other" items are still requested here. Each
 * item starts with the city's default deliverer when the list names exactly
 * one; with several (two of the Communication team, say) HR picks one, and
 * may pick any colleague of the city's delivering departments. A ticked item
 * is never assigned silently to whoever saved the list.
 */
class EmployeeChecklistDeliverersTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    private City $city;

    private User $hr;

    private Employee $newcomer;

    private ChecklistItem $email;

    private ChecklistItem $card;

    private ChecklistItem $photo;

    private ChecklistItem $mug;

    private ChecklistItem $exit;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();
        $this->travelTo('2026-06-01 10:00:00');

        ChecklistItem::query()->delete();
        $this->email = $this->item('Email', 1, ChecklistItem::GROUP_ELECTRONICS);
        $this->card = $this->item('ID Cartoon', 1, ChecklistItem::GROUP_CARD);
        $this->photo = $this->item('Web photo', 2, ChecklistItem::GROUP_OTHER);
        $this->mug = $this->item('Mug', 2, ChecklistItem::GROUP_AFTER_PROBATION);
        $this->exit = $this->item('Recieve Electronics', 3, ChecklistItem::GROUP_EXIT);

        $this->city = $this->makeCity('LAT', '005');
        $this->hr = $this->makeUser($this->city, 'HR-LAT', ['employees.update', 'employees.view']);
        $this->newcomer = $this->makeEmployee($this->city, 'new.comer');
    }

    public function test_the_card_starts_with_the_one_default_deliverer_even_after_the_hire_asked_it(): void
    {
        $it = $this->staff('it.one', 'IT');
        $comm = $this->staff('comm.one', 'Comm');
        $this->default($this->card, $comm);
        // What the hire leaves behind: the electronics already on IT's list.
        $this->asked($this->email, $it);

        $items = $this->tab()->get('checklistForm.items');

        $this->assertSame($comm->id, $this->row($items, $this->card)['delivered_id']);
        $this->assertSame($it->id, $this->row($items, $this->email)['delivered_id']);
    }

    public function test_with_several_named_none_is_guessed_and_hr_must_pick_one(): void
    {
        $first = $this->staff('comm.one', 'Comm');
        $second = $this->staff('comm.two', 'Comm');
        $this->default($this->card, $first);
        $this->default($this->card, $second);
        $this->asked($this->email, $this->staff('it.one', 'IT'));

        $tab = $this->tab();
        $index = $this->index($tab->get('checklistForm.items'), $this->card);
        $this->assertNull($tab->get("checklistForm.items.{$index}.delivered_id"));

        // Ticked with nobody named: refused, nothing assigned to HR.
        $tab->set("checklistForm.items.{$index}.is_selected", true)
            ->call('saveChecklist')
            ->assertHasErrors(["checklistForm.items.{$index}.delivered_id"]);
        $this->assertFalse(Checklist::query()->where('item_id', $this->card->id)->exists());

        // HR picks the second colleague.
        $tab->set("checklistForm.items.{$index}.delivered_id", $second->id)
            ->call('saveChecklist')
            ->assertHasNoErrors();
        $row = Checklist::query()->where('employee_id', $this->newcomer->id)->where('item_id', $this->card->id)->sole();
        $this->assertSame([$second->id, 'pending'], [(int) $row->delivered_id, $row->delivered_status]);
    }

    public function test_hr_may_pick_any_colleague_of_the_city_teams_but_not_another_city(): void
    {
        $listed = $this->staff('comm.listed', 'Comm');
        $colleague = $this->staff('comm.colleague', 'Comm');
        $it = $this->staff('it.one', 'IT');
        $programs = $this->staff('teacher.one', 'PRG');
        $elsewhere = $this->staff('comm.aleppo', 'Comm', $this->makeCity('ALP', '001'));
        $this->default($this->card, $listed);

        $ids = $this->tab()->viewData('delivereds')->pluck('id');

        $this->assertTrue($ids->contains($listed->id));
        $this->assertTrue($ids->contains($colleague->id));
        $this->assertTrue($ids->contains($it->id));
        $this->assertTrue($ids->contains($this->hr->employee_id), 'HR may name themselves');
        $this->assertFalse($ids->contains($programs->id));
        $this->assertFalse($ids->contains($elsewhere->id));
        $this->assertFalse($ids->contains($this->newcomer->id));
    }

    public function test_a_default_deliverer_who_left_is_not_offered_as_the_default(): void
    {
        $gone = $this->staff('comm.gone', 'Comm');
        $gone->forceFill(['is_active' => false])->save();
        $this->default($this->card, $gone);

        $items = $this->tab()->get('checklistForm.items');

        $this->assertNotSame($gone->id, $this->row($items, $this->card)['delivered_id']);
    }

    public function test_a_new_employee_sees_the_journey_items_but_not_the_mug_or_the_returns(): void
    {
        $names = collect($this->tab()->get('checklistForm.items'))->pluck('item_name');

        $this->assertEqualsCanonicalizing(['Email', 'ID Cartoon', 'Web photo'], $names->all());
        $this->assertNotContains($this->mug->name, $names);
        $this->assertNotContains($this->exit->name, $names);
    }

    public function test_the_communication_team_is_a_delivering_department(): void
    {
        $comm = $this->staff('comm.one', 'Comm');
        $teacher = $this->staff('teacher.one', 'PRG');

        // The older "CT" code is not a delivering department any more.
        $oldCode = $this->staff('old.ct', 'CT');

        $this->assertSame(['IT', 'Comm', 'HR'], \App\Services\OnboardingDeliveries::DELIVERER_DEPARTMENT_CODES);
        $this->assertTrue(Navigation::isDeliverResponsible(User::factory()->create(['employee_id' => $comm->id])));
        $this->assertFalse(Navigation::isDeliverResponsible(User::factory()->create(['employee_id' => $oldCode->id])));
        $this->assertFalse(Navigation::isDeliverResponsible(User::factory()->create(['employee_id' => $teacher->id])));
    }

    private function tab()
    {
        return Livewire::actingAs($this->hr)->test(EmployeeEdit::class, ['employee' => $this->newcomer->fresh()]);
    }

    private function item(string $name, int $order, string $group): ChecklistItem
    {
        return ChecklistItem::query()->create(['name' => $name, 'order' => $order, 'onboarding_group' => $group]);
    }

    /** An active member of a department in a city (the test's city unless named). */
    private function staff(string $username, string $departmentCode, ?City $city = null): Employee
    {
        $city ??= $this->city;
        $department = Department::query()->firstOrCreate(['code' => $departmentCode], ['name' => $departmentCode]);
        $person = $this->makeEmployee($city, $username);
        $this->makeContractFor($person, ['position_id' => $this->makePosition($city, ['department_id' => $department->id])->id]);

        return $person->fresh();
    }

    private function default(ChecklistItem $item, Employee $deliverer): void
    {
        DefaultDeliverable::query()->create(['city_id' => $this->city->id, 'item_id' => $item->id, 'employee_id' => $deliverer->id]);
    }

    private function asked(ChecklistItem $item, Employee $deliverer): void
    {
        Checklist::query()->create([
            'employee_id' => $this->newcomer->id, 'item_id' => $item->id,
            'delivered_id' => $deliverer->id, 'delivered_status' => 'pending',
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function index(array $items, ChecklistItem $item): int
    {
        return (int) collect($items)->search(fn (array $row) => (int) $row['item_id'] === $item->id);
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function row(array $items, ChecklistItem $item): array
    {
        return $items[$this->index($items, $item)];
    }
}
