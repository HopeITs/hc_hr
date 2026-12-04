<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "About me": a personal space on the profile (interests and hobbies, a few
 * lines about oneself, what to ask them about). Interests become rows people
 * can share, so colleagues with the same one can find each other.
 *
 * The interests already typed on profiles (employees.interests) are carried
 * over as shared tags. Nobody's existing text becomes public: sharing starts
 * switched off and is the person's own choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interests', function (Blueprint $table) {
            $table->id();
            $table->string('label_en')->nullable();
            $table->string('label_ar')->nullable();
            $table->string('key_en')->nullable()->unique();
            $table->string('key_ar')->nullable()->unique();
            $table->boolean('is_suggested')->default(false);
            $table->timestamps();
        });

        Schema::create('employee_interest', function (Blueprint $table) {
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('interest_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['employee_id', 'interest_id']);
            $table->index('interest_id');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->text('about_me')->nullable();
            $table->string('ask_me_about')->nullable();
            $table->string('fun_fact')->nullable();
            // Colleagues see the space only when the person shares it.
            $table->boolean('about_shared')->default(false);
            // Tell me when a colleague who shares this space has an interest I have.
            $table->boolean('about_notify_matches')->default(false);
        });

        $this->seedSuggestions();
        $this->carryOverInterests();
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['about_me', 'ask_me_about', 'fun_fact', 'about_shared', 'about_notify_matches']);
        });
        Schema::dropIfExists('employee_interest');
        Schema::dropIfExists('interests');
    }

    private function seedSuggestions(): void
    {
        $now = now();

        foreach (require database_path('data/interest-suggestions.php') as $row) {
            DB::table('interests')->insert([
                'label_en' => $row['en'],
                'label_ar' => $row['ar'],
                'key_en' => $this->key($row['en']),
                'key_ar' => $this->key($row['ar']),
                'is_suggested' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function carryOverInterests(): void
    {
        $now = now();

        DB::table('employees')->whereNotNull('interests')->where('interests', '!=', '')
            ->select('id', 'interests')->orderBy('id')->each(function ($row) use ($now): void {
                $decoded = json_decode((string) $row->interests, true);
                $labels = is_array($decoded) ? $decoded : explode(',', (string) $row->interests);
                $attached = [];

                foreach ($labels as $label) {
                    $label = trim((string) $label);
                    $key = $this->key($label);

                    if ($label === '' || $key === '' || mb_strlen($label) > 60) {
                        continue;
                    }

                    $interest = DB::table('interests')->where('key_en', $key)->orWhere('key_ar', $key)->first();
                    $id = $interest?->id;

                    if ($id === null) {
                        $arabic = (bool) preg_match('/\p{Arabic}/u', $label);
                        $id = DB::table('interests')->insertGetId([
                            'label_en' => $arabic ? null : $label,
                            'label_ar' => $arabic ? $label : null,
                            'key_en' => $arabic ? null : $key,
                            'key_ar' => $arabic ? $key : null,
                            'is_suggested' => false,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    if (in_array($id, $attached, true)) {
                        continue;
                    }

                    $attached[] = $id;
                    DB::table('employee_interest')->insert([
                        'employee_id' => $row->id,
                        'interest_id' => $id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            });
    }

    /** Frozen copy of Interest::normalize(): a migration must not change when the model does. */
    private function key(string $label): string
    {
        $text = mb_strtolower(trim($label));
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = trim($text);

        return preg_replace('/^ال(?=\p{Arabic}{3})/u', '', $text) ?? $text;
    }
};
