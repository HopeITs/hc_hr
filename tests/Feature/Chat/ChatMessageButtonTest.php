<?php

namespace Tests\Feature\Chat;

use App\Livewire\Chat\Dock;
use App\Livewire\Position\ProfileDrawer;
use App\Models\City;
use App\Models\Employee;
use App\Services\Chat\ChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * "Message" beside a person anywhere in the app (<x-chat.message-button>):
 * the button is drawn only for someone who can receive messages, and the dock
 * opens their private chat as a tab, checking the same rules again.
 */
class ChatMessageButtonTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        config(['chat.enabled' => true]);
        $this->city = $this->makeCity('ALP', '001');
    }

    public function test_the_dock_opens_the_persons_private_chat_as_an_open_tab(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $colleague = $this->makeUser($this->city, 'employee');

        $dock = Livewire::actingAs($me)->test(Dock::class)
            ->dispatch('chat-start', employeeId: $colleague->employee_id);

        $conversation = app(ChatService::class)->openPrivate($me, $colleague);
        $dock->assertSet('tabs', [['id' => $conversation->id, 'open' => true]])
            ->assertDispatched('chat-tabs-changed')
            ->assertNotDispatched('toast');
    }

    public function test_the_same_chat_is_reused_when_messaging_the_person_again(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $colleague = $this->makeUser($this->city, 'employee');
        $existing = app(ChatService::class)->openPrivate($me, $colleague);

        Livewire::actingAs($me)->test(Dock::class)
            ->dispatch('chat-start', employeeId: $colleague->employee_id)
            ->assertSet('tabs', [['id' => $existing->id, 'open' => true]]);
    }

    public function test_no_chat_opens_with_someone_who_cannot_receive_messages(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $noAccount = $this->makeEmployee($this->city, 'no-account');
        $inactive = $this->makeUser($this->city, 'employee');
        $inactive->profile->forceFill(['is_active' => false])->save();

        foreach ([$noAccount->id, $inactive->employee_id, $me->employee_id, 999999] as $employeeId) {
            Livewire::actingAs($me)->test(Dock::class)
                ->dispatch('chat-start', employeeId: $employeeId)
                ->assertSet('tabs', [])
                ->assertDispatched('toast');
        }
    }

    public function test_the_profile_drawer_offers_a_message_to_a_colleague(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP', ['employees.view']);
        $colleague = $this->makeUser($this->city, 'employee');

        Livewire::actingAs($me)->test(ProfileDrawer::class)
            ->call('openProfile', $colleague->employee_id)
            ->assertSeeHtml('data-chat-with="'.$colleague->employee_id.'"')
            ->assertSeeHtml('x-on:chat-start.window="show = false"');
    }

    public function test_no_button_for_oneself_someone_without_an_account_or_while_the_chat_is_off(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP', ['employees.view']);
        $noAccount = $this->makeEmployee($this->city, 'no-account');
        $colleague = $this->makeUser($this->city, 'employee');

        foreach ([$me->employee_id, $noAccount->id] as $employeeId) {
            Livewire::actingAs($me)->test(ProfileDrawer::class)
                ->call('openProfile', $employeeId)
                ->assertDontSeeHtml('data-chat-with=');
        }

        config(['chat.enabled' => false]);

        Livewire::actingAs($me)->test(ProfileDrawer::class)
            ->call('openProfile', $colleague->employee_id)
            ->assertDontSeeHtml('data-chat-with=');
    }

    public function test_a_deactivated_person_gets_no_button(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $gone = $this->makeUser($this->city, 'employee');
        $gone->profile->forceFill(['is_active' => false])->save();

        $this->actingAs($me);

        $this->assertStringNotContainsString('data-chat-with', $this->button($gone->profile));
    }

    public function test_every_variant_carries_the_person_and_a_name_for_screen_readers(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $colleague = $this->makeUser($this->city, 'employee');
        $this->actingAs($me);

        foreach (['button', 'row', 'icon', 'inline', 'link'] as $variant) {
            $html = $this->button($colleague->profile, $variant);

            $this->assertStringContainsString('data-chat-with="'.$colleague->employee_id.'"', $html, $variant);
            $this->assertStringContainsString('aria-label="'.e(__('chat.ui.message_person_named', ['name' => $colleague->profile->name])).'"', $html, $variant);
        }
    }

    public function test_the_employee_list_rows_offer_a_message(): void
    {
        $me = $this->makeUser($this->city, 'HR-ALP');
        $colleague = $this->makeUser($this->city, 'employee');
        $this->actingAs($me);

        $html = view('livewire.employee.partials.row-actions', [
            'employee' => $colleague->profile, 'canUpdate' => false, 'canDelete' => false,
        ])->render();

        $this->assertStringContainsString('data-chat-with="'.$colleague->employee_id.'"', $html);
    }

    private function button(Employee $employee, string $variant = 'button'): string
    {
        return (string) $this->blade('<x-chat.message-button :employee="$employee" :variant="$variant" />', [
            'employee' => $employee,
            'variant' => $variant,
        ]);
    }
}
