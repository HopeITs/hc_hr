<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A field's validation message is printed once. <x-forms.password-input> and
 * <x-forms.radio-group error="…"> print their own; a page that added another
 * line for the same key showed "The Password field is required." twice.
 */
class SingleFieldErrorTest extends TestCase
{
    public function test_sign_in_shows_the_missing_password_once(): void
    {
        $html = Livewire::test(Login::class)
            ->set('email', 'someone@example.test')
            ->set('password', '')
            ->call('login')
            ->assertHasErrors('password')
            ->html();

        $this->assertSame(1, substr_count($html, 'data-error-for="password"'));
        $this->assertSame(1, substr_count($html, 'id="password-error"'));
    }

    public function test_no_view_prints_a_second_message_for_a_component_that_prints_its_own(): void
    {
        $doubled = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $src = $file->getContents();

            $own = [];
            preg_match_all('/<x-forms\.password-input\b(.*?)\/?>/s', $src, $m);
            foreach ($m[1] as $attrs) {
                if (preg_match('/error-key="([^"]+)"/', $attrs, $k) || preg_match('/\bmodel="([^"]+)"/', $attrs, $k)) {
                    $own[] = $k[1];
                }
            }
            preg_match_all('/<x-forms\.radio-group\b[^>]*?\berror="([^"]+)"/s', $src, $m);
            array_push($own, ...$m[1]);

            foreach (array_unique($own) as $key) {
                $q = preg_quote($key, '/');
                if (preg_match('/<x-forms\.input-error\b[^>]*\bfield="'.$q.'"|\$errors->first\([\'"]'.$q.'[\'"]\)/', $src)) {
                    $doubled[] = $file->getRelativePathname()." [{$key}]";
                }
            }
        }

        $this->assertSame([], $doubled, 'These fields print their validation message twice.');
    }

    /**
     * <x-forms.errors-validation-list> lists only the messages it cannot see on screen,
     * and it sees a message by its data-inline-error mark. An @error block of such a form
     * (or of a partial it includes) printed without the mark is shown twice.
     */
    public function test_a_form_with_an_error_summary_marks_every_inline_message(): void
    {
        $views = resource_path('views');
        $unmarked = [];

        foreach (File::allFiles($views) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || $file->getFilename() === 'errors-validation-list.blade.php') {
                continue;
            }
            if (! str_contains($file->getContents(), '<x-forms.errors-validation-list')) {
                continue;
            }

            $queue = [$file->getPathname()];
            $seen = [];
            while ($queue) {
                $path = array_shift($queue);
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $src = file_get_contents($path);

                preg_match_all('/@error\([^)]*\)(.*?)@enderror/s', $src, $blocks);
                foreach ($blocks[1] as $block) {
                    // <x-error-span> carries the mark itself.
                    $marked = str_contains($block, 'data-inline-error') || str_contains($block, '<x-error-span');
                    if (preg_match('/\{\{\s*\$message\s*\}\}/', $block) && ! $marked) {
                        $unmarked[] = str_replace($views.DIRECTORY_SEPARATOR, '', $path).': '.trim(substr($block, 0, 80));
                    }
                }

                preg_match_all("/@include(?:If|When|Unless)?\\(\\s*'([^']+)'/", $src, $includes);
                foreach ($includes[1] as $name) {
                    $included = $views.'/'.str_replace('.', '/', $name).'.blade.php';
                    if (is_file($included)) {
                        $queue[] = $included;
                    }
                }
            }
        }

        $this->assertSame([], $unmarked, 'These messages would also appear in the form\'s error summary.');
    }
}
