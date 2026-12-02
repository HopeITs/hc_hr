<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_evaluation_indicators', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('scope');
            $table->foreignId('program_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('label_en');
            $table->string('label_ar');
            $table->unsignedInteger('sort_order');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $catalogue = [
            'general' => [
                ['mission_alignment', 'Mission alignment', 'الانسجام مع رسالة المؤسسة'],
                ['effective_communication', 'Effective communication', 'التواصل الفعّال'],
                ['availability', 'Availability', 'التفرّغ'],
                ['willingness_to_learn', 'Willingness to learn', 'الاستعداد للتعلّم'],
                ['technical_skills', 'Technical skills', 'مهارات تقنية'],
            ],
            'leadership' => [
                ['leadership', 'Leadership', 'القيادة'],
            ],
            'CU' => [
                ['child_protection', 'Child protection', 'حماية الطفل'],
                ['interactive_teaching', 'Interactive teaching', 'التعليم التفاعلي'],
                ['manage_children', 'Managing a group of children', 'إدارة مجموعة أطفال'],
                ['parent_communication', 'Effective communication with parents', 'تواصل فعال مع الأهل'],
                ['study_support', 'Study support and progress tracking', 'الدعم الدراسي وتتبع التطور'],
            ],
            'MP' => [
                ['field_work', 'Field work', 'عمل ميداني'],
                ['financial_sense', 'Financial and commercial sense', 'حس مالي وتجاري'],
                ['follow_up', 'Follow-up and documentation', 'المتابعة والتوثيق'],
                ['fairness', 'Neutrality and fairness', 'الحياد والعدالة'],
            ],
            'LEAP' => [
                ['mentoring', 'Mentoring and accompaniment', 'إرشاد ومرافقة'],
                ['labour_market', 'Labour-market knowledge', 'معرفة سوق العمل'],
                ['session_facilitation', 'Session facilitation', 'تيسير جلسات'],
                ['entrepreneurship', 'Entrepreneurial thinking', 'تفكير ريادي'],
            ],
            'department' => [
                ['confidentiality', 'Confidentiality and data protection', 'السرية وحماية البيانات'],
                ['accuracy', 'Accuracy', 'الدقة'],
                ['analysis', 'Analysis and documentation', 'تحليل وتوثيق'],
            ],
            'position_title' => [
                ['safety', 'Safety', 'السلامة'],
                ['cleanliness', 'Cleanliness', 'النظافة'],
                ['honesty', 'Honesty', 'الأمانة'],
            ],
        ];

        $programIds = DB::table('programs')->whereIn('slug', ['CU', 'MP', 'LEAP'])->pluck('id', 'slug');
        $sortOrder = 0;
        $now = now();

        foreach ($catalogue as $group => $indicators) {
            $isProgram = in_array($group, ['CU', 'MP', 'LEAP'], true);
            $programId = $programIds->get($group);

            if ($isProgram && $programId === null) {
                Log::warning('Recruitment evaluation indicators were skipped for a missing programme.', ['slug' => $group]);

                continue;
            }

            foreach ($indicators as [$key, $labelEn, $labelAr]) {
                DB::table('recruitment_evaluation_indicators')->insert([
                    'key' => $key,
                    'scope' => $isProgram ? 'programme' : $group,
                    'program_id' => $programId,
                    'label_en' => $labelEn,
                    'label_ar' => $labelAr,
                    'sort_order' => ++$sortOrder,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_evaluation_indicators');
    }
};
