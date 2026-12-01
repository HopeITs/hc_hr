<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * Who hands items over, by role and department: IT, the Communication team
 * (code CT) and HR staff get the menu link and the hand-over page, and the
 * two always agree, so the link never leads to a refusal. An ordinary
 * employee, or someone in a department still coded "Comm", gets neither.
 */
class DeliveringDepartmentsRolesTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->travelTo('2026-06-01 10:00:00');
        $this->city = $this->makeCity('LAT', '005');
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function departments(): array
    {
        return [
            'IT' => ['IT', true],
            'Communication (CT)' => ['CT', true],
            'HR' => ['HR', true],
            'teacher (programs)' => ['PRG', false],
            'old Communication code (Comm)' => ['Comm', false],
        ];
    }

    #[DataProvider('departments')]
    public function test_the_menu_link_and_the_page_agree_for_each_department(string $code, bool $delivers): void
    {
        $user = $this->member($code);

        $this->assertSame($delivers, Navigation::isDeliverResponsible($user), "menu link for {$code}");
        $this->assertSame($delivers, $user->canHandOutItems(), "hand-over page for {$code}");
    }

    public function test_an_ordinary_employee_named_on_an_item_may_still_open_the_page(): void
    {
        $user = $this->member('PRG');
        \App\Models\DefaultDeliverable::query()->create([
            'city_id' => $this->city->id,
            'item_id' => \App\Models\ChecklistItem::query()->create(['name' => 'Web photo', 'order' => 2])->id,
            'employee_id' => $user->employee_id,
        ]);

        $this->assertTrue($user->fresh()->canHandOutItems());
    }

    /** A user with the employee role, active in a position of the department coded $code. */
    private function member(string $code): User
    {
        $department = Department::query()->firstOrCreate(['code' => $code], ['name' => $code]);
        $person = $this->makeEmployee($this->city, strtolower($code).'.member');
        $this->makeContractFor($person, ['position_id' => $this->makePosition($this->city, ['department_id' => $department->id])->id]);

        return $this->makeUser($this->city, 'employee', [], Employee::query()->find($person->id));
    }
}
