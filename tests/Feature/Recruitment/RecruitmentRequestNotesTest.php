<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentCommentType;
use App\Enums\RecruitmentEventType;
use App\Enums\RecruitmentRequestStatus as Status;
use App\Livewire\Recruitment\Requests\Details;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\Program;
use App\Models\RecruitmentRequestComment;
use App\Models\User;
use App\Notifications\RecruitmentNoteAdded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M3: the accountants open their city's requests by position and add notes;
 * notes are append-only and tell the requester and the current approver.
 */
class RecruitmentRequestNotesTest extends TestCase
{
    use BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Notification::fake();
    }

    public function test_an_accountant_reads_the_request_and_adds_a_note_without_any_recruitment_permission(): void
    {
        ['request' => $request] = $this->workflow();
        $accountant = $this->accountant($request->scopeCity);

        $this->assertFalse($accountant->hasActivePermission('recruitment-requests.view'));
        $this->assertTrue(Gate::forUser($accountant)->allows('view', $request));
        $this->assertTrue(Gate::forUser($accountant)->allows('comment', $request));

        $this->actingAs($accountant)->get(route('recruitment.requests.show', $request->id))
            ->assertOk()->assertSee($request->request_number);

        Livewire::actingAs($accountant)->test(Details::class, ['requestId' => $request->id])
            ->assertSee('wire:submit="addComment"', false)
            ->set('noteBody', '  Budget line 4 covers this.  ')
            ->call('addComment')
            ->assertHasNoErrors()
            ->assertSet('noteBody', '')
            ->assertSee('Budget line 4 covers this.');

        $note = RecruitmentRequestComment::query()->where('request_id', $request->id)->sole();
        $this->assertSame('Budget line 4 covers this.', $note->body);
        $this->assertSame('employee', $note->author_role);
        $this->assertSame(RecruitmentCommentType::General, (int) $note->comment_type);
        $this->assertSame((int) $request->versions()->value('id'), (int) $note->request_version_id);
        $this->assertSame(1, $request->events()->where('event_type', RecruitmentEventType::CommentAdded)
            ->where('actor_user_id', $accountant->id)->count());
    }

    public function test_an_accountant_cannot_decide_the_request(): void
    {
        ['request' => $request, 'instance' => $instance] = $this->workflow();
        $accountant = $this->accountant($request->scopeCity);

        foreach (['approve', 'reject', 'requestChanges', 'review', 'update', 'export'] as $ability) {
            $this->assertFalse(Gate::forUser($accountant)->allows($ability, $request), "{$ability} should be refused.");
        }

        Livewire::actingAs($accountant)->test(Details::class, ['requestId' => $request->id])
            ->call('decide', 'approve')
            ->assertHasErrors('step');

        $this->assertSame(0, $instance->steps()->whereNotNull('acted_by_user_id')->count());
    }

    public function test_an_outsider_neither_opens_the_request_nor_adds_a_note(): void
    {
        ['request' => $request] = $this->workflow();
        $note = $request->comments()->create([
            'user_id' => $request->requester_user_id, 'body' => 'Private note', 'comment_type' => RecruitmentCommentType::General,
        ]);

        // A finance employee of another city, and a plain employee of this one.
        foreach ([$this->accountant($this->makeCity('ALP', '001')), $this->makeUser($request->scopeCity, 'employee')] as $outsider) {
            $this->assertFalse(Gate::forUser($outsider)->allows('view', $request));
            $this->assertFalse(Gate::forUser($outsider)->allows('comment', $request));

            $this->actingAs($outsider)->get(route('recruitment.requests.show', $request->id))->assertDontSee($note->body);
        }

        Livewire::actingAs($this->accountant($this->makeCity('LAT', '004')))
            ->test(Details::class, ['requestId' => $request->id])
            ->assertNotFound();
        $this->assertSame(1, RecruitmentRequestComment::query()->count());
    }

    public function test_a_draft_stays_out_of_the_accountants_reach(): void
    {
        ['request' => $request] = $this->workflow();
        $request->forceFill(['status' => Status::Draft])->save();

        Livewire::actingAs($this->accountant($request->scopeCity))
            ->test(Details::class, ['requestId' => $request->id])
            ->assertNotFound();
    }

    public function test_note_text_is_escaped(): void
    {
        ['request' => $request] = $this->workflow();

        Livewire::actingAs($this->accountant($request->scopeCity))
            ->test(Details::class, ['requestId' => $request->id])
            ->set('noteBody', '<script>alert(1)</script>')
            ->call('addComment')
            ->assertHasNoErrors()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_a_note_must_have_words_and_stay_short(): void
    {
        ['request' => $request] = $this->workflow();

        Livewire::actingAs($this->accountant($request->scopeCity))
            ->test(Details::class, ['requestId' => $request->id])
            ->set('noteBody', '   ')
            ->call('addComment')
            ->assertHasErrors(['noteBody' => 'required'])
            ->set('noteBody', str_repeat('a', 2001))
            ->call('addComment')
            ->assertHasErrors(['noteBody' => 'max']);

        $this->assertSame(0, RecruitmentRequestComment::query()->count());
    }

    public function test_a_note_tells_the_requester_and_the_current_approver_but_not_its_author(): void
    {
        ['request' => $request, 'requester' => $requester, 'manager' => $manager] = $this->workflow();
        $accountant = $this->accountant($request->scopeCity);

        Livewire::actingAs($accountant)->test(Details::class, ['requestId' => $request->id])
            ->set('noteBody', 'Checked against the budget.')
            ->call('addComment')
            ->assertHasNoErrors();

        Notification::assertSentTo([$requester, $manager], RecruitmentNoteAdded::class);
        Notification::assertNotSentTo($accountant, RecruitmentNoteAdded::class);
    }

    public function test_the_requester_writing_a_note_tells_the_approver_only(): void
    {
        ['request' => $request, 'requester' => $requester, 'manager' => $manager] = $this->workflow();

        Livewire::actingAs($requester)->test(Details::class, ['requestId' => $request->id])
            ->set('noteBody', 'Start date is flexible.')
            ->call('addComment')
            ->assertHasNoErrors();

        Notification::assertSentTo($manager, RecruitmentNoteAdded::class);
        Notification::assertNotSentTo($requester, RecruitmentNoteAdded::class);
    }

    /** An employee (no recruitment permission) holding an active finance position in the city. */
    private function accountant(City $city): User
    {
        $user = $this->makeUser($city, 'employee');
        $position = Position::query()->forceCreate([
            'program_id' => Program::query()->forceCreate([
                'name' => 'Program '.uniqid(), 'code' => strtoupper(uniqid('P')),
                'slug' => 'program-'.uniqid(), 'start_date' => now()->subYear(), 'is_active' => true,
            ])->id,
            'city_id' => $city->id,
            'department_id' => Department::query()->firstOrCreate(['code' => 'Fin'], ['name' => 'Finance'])->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'موظف', 'grade' => 2])->id,
            'title_en' => 'Accountant '.uniqid(), 'title_ar' => 'محاسب',
            'max_emp' => 5, 'exist_emp' => 0, 'is_active' => true,
        ]);
        Contract::query()->forceCreate([
            'employee_id' => $user->employee_id, 'position_id' => $position->id,
            'contract_type_id' => ContractType::query()->firstOrCreate(['name_en' => 'Annual'], ['name_ar' => 'سنوي'])->id,
            'start_date' => now()->subMonth(), 'end_date' => now()->addYear(),
            'currency' => 2, 'salary_per' => 1, 'weekly_hours' => 40, 'is_active' => true,
        ]);

        return $user->fresh();
    }
}
