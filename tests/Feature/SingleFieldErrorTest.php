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
}
