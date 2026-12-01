<?php

namespace Tests\Feature;

use App\Livewire\Position\PositionEdit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * Labels that reached the page untranslated: a plural string printed whole
 * ("الموظفين|الموظف" as a column header) and the position form's fields named
 * by their column in the validation messages ("حقل responsibilities مطلوب.").
 */
class TranslatedLabelsTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    /** A plural string (one|many) is read with trans_choice(); __() prints both forms with the bar. */
    public function test_no_view_prints_a_plural_string_of_the_general_file_with_double_underscore(): void
    {
        $plural = collect(require lang_path('ar/general.php'))
            ->filter(fn ($value) => is_string($value) && str_contains($value, '|'))
            ->keys();

        $offenders = collect(File::allFiles(resource_path('views')))
            ->flatMap(function ($file) use ($plural) {
                $source = $file->getContents();

                return $plural
                    ->filter(fn (string $key) => preg_match("/(__|@lang|trans)\\(\\s*'general\\.".preg_quote($key, '/')."'\\s*\\)/", $source) === 1)
                    ->map(fn (string $key) => $file->getRelativePathname().': general.'.$key);
            })
            ->values()
            ->all();

        $this->assertSame([], $offenders);
    }

    public function test_the_pending_lists_name_the_employee_column_in_one_word(): void
    {
        app()->setLocale('ar');

        foreach (['pending', 'pending-returns'] as $view) {
            $source = File::get(resource_path("views/livewire/checklist-items/{$view}.blade.php"));
            $this->assertStringContainsString("trans_choice('general.employee', 1)", $source, $view);
        }

        $this->assertSame('الموظف', trans_choice('general.employee', 1));
    }

    public function test_the_position_form_names_its_fields_in_arabic(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->setLocale('ar');
        $city = $this->makeCity('ALP', '001');
        $position = $this->makePosition($city);
        $hr = $this->makeUser($city, 'HR-ALP', ['positions.update']);

        $errors = Livewire::actingAs($hr)->test(PositionEdit::class, ['position' => $position])
            ->set('form.responsibilities', '')
            ->set('form.qualifications', '')
            ->call('save')
            ->assertHasErrors(['form.responsibilities', 'form.qualifications'])
            ->errors();

        $messages = implode(' ', [...$errors->get('form.responsibilities'), ...$errors->get('form.qualifications')]);

        $this->assertStringContainsString('المسؤوليات', $messages);
        $this->assertStringContainsString('المؤهلات الوظيفية', $messages);
        $this->assertStringNotContainsString('responsibilities', $messages);
        $this->assertStringNotContainsString('qualifications', $messages);
    }
}
