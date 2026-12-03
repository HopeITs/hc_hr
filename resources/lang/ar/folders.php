<?php

// مشاركة المجلدات على طريقة Google Drive (App\Services\Folders\FolderAccess).
return [
    'roles' => [
        'viewer' => 'عارض',
        'editor' => 'محرّر',
        'owner' => 'المالك',
    ],
    'roles-help' => 'العارض: يفتح وينزّل. المحرّر: يرفع أيضاً، وينشئ مجلدات فرعية، ويغيّر الأسماء، ويشارك. الحذف للمالك وحده.',

    'share' => [
        'groups-title' => 'مشاركة مع مجموعة',
        'groups-hint' => 'كل من في المجموعة الآن يصل إلى المجلد، وكذلك من ينضم إليها لاحقاً. ومن يغادرها يفقد الوصول.',
        'group-type' => 'نوع المجموعة',
        'group-value' => 'المجموعة',
        'role' => 'الدور',
        'add-group' => 'إضافة المجموعة',
        'remove-group' => 'إزالة :group',
        'pick-group' => 'اختر مجموعة أولاً.',
        'no-groups' => 'غير مشارك مع أي مجموعة.',
        'members-now' => '{0} لا أحد فيها الآن|{1} شخص واحد فيها الآن|{2} شخصان فيها الآن|[3,10] :count أشخاص فيها الآن|[11,*] :count شخصاً فيها الآن',
        'people-title' => 'مشاركة مع أشخاص محدّدين',
        'people-hint' => 'حدّد الأشخاص الذين تريدهم: لا حاجة لمجموعة. الفلتر يساعدك على إيجادهم فقط، ولا يشارك المجموعة كلها.',
        'people-any' => 'يمكنك اختيار أي شخص في المؤسسة، مهما كان قسمه أو مدينته.',
        'people-in-group' => 'الأشخاص في :group',
        'through-group' => 'لديه الوصول عبر: :group',
        'role-of' => 'دور :name',
        'inherits' => 'من يستطيع فتح المجلد الأعلى يستطيع فتح هذا أيضاً.',
    ],

    'shared-root-hint' => 'هذه مجلدات شاركها آخرون معك. لمشاركة ملفاتك، أنشئ مجلداً في «مجلداتي» ثم شاركه.',

    // Upload messages of the folders page.
    'upload' => [
        'too_many_uploads' => 'عمليات رفع كثيرة. انتظر قليلاً ثم حاول مرة أخرى.',
        'no_folder' => 'اختر مجلداً قبل رفع الملفات.',
    ],

    // Why a file was refused (App\Livewire\Concerns\ValidatesArchiveUploads), after its name.
    'upload-rejected' => [
        'empty_or_too_large' => 'الملف فارغ أو يتجاوز الحد الأقصى 10 ميغابايت.',
        'type_not_listed' => 'يُسمح فقط بملفات JPG وJPEG وPNG وSVG وPDF وDOCX وXLSX وPPTX وTXT.',
        'type_not_allowed' => 'نوع هذا الملف غير مسموح.',
        'blocked_extension' => 'اسم الملف يحوي امتداداً محظوراً لملف تنفيذي أو ماكرو.',
        'unsafe_name' => 'اسم الملف يحوي أحرفاً غير آمنة.',
        'not_inspected' => 'تعذّر فحص الملف بأمان.',
        'php_code' => 'الملف يحوي كود PHP قابلاً للتنفيذ.',
        'invalid_jpeg' => 'الملف ليس صورة JPEG صالحة.',
        'invalid_png' => 'الملف ليس صورة PNG صالحة.',
        'dimensions_unknown' => 'تعذّر التحقق من أبعاد الصورة.',
        'dimensions_too_large' => 'أبعاد الصورة كبيرة جداً.',
        'svg_empty' => 'ملف SVG فارغ.',
        'svg_active_content' => 'ملف SVG يحوي محتوى نشطاً أو خارجياً.',
        'svg_event_handlers' => 'ملف SVG يحوي خصائص تشغّل أوامر (event handlers).',
        'invalid_svg' => 'الملف ليس صورة SVG صالحة.',
        'invalid_pdf' => 'الملف ليس مستند PDF صالحاً.',
        'invalid_text' => 'الملف ليس مستنداً نصياً صالحاً بترميز UTF-8.',
        'office_unavailable' => 'فحص ملفات Office غير متاح على هذا الخادم.',
        'office_not_zip' => 'ملف Office ليس مستند Office مضغوطاً صالحاً.',
        'office_too_many_entries' => 'ملف Office يحوي عدداً كبيراً جداً من الأجزاء.',
        'office_invalid_structure' => 'بنية ملف Office غير صالحة.',
        'office_not_inspected' => 'تعذّر فحص ملف Office بأمان.',
        'office_expansion' => 'ملف Office يتجاوز حدود فك الضغط الآمنة أو أنه مشفّر.',
        'office_unsafe_paths' => 'ملف Office يحوي مسارات غير آمنة.',
        'office_macros' => 'ملف Office يحوي ماكرو أو كائنات مضمّنة أو محتوى غير آمن.',
        'office_external' => 'ملف Office يحوي روابط خارجية أو محتوى من مصدر بعيد.',
    ],

    // Drop area and dialog buttons of the folders page.
    'drop' => [
        'title' => 'أفلت الملفات هنا لرفعها',
        'types' => 'الصيغ المدعومة: JPG وPNG وSVG وPDF وDOCX وXLSX وPPTX وTXT',
    ],
    'close' => 'إغلاق',
    'remove-filter' => 'إزالة الفلتر',
];
