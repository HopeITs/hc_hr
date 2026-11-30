@php
    use App\Support\Recruitment\OfferTerms;

    /**
     * The job offer letter (خطاب عرض عمل), Arabic RTL on A4 (scenario P5,
     * finding 3): the terms of the version that was sent, for the candidate to
     * read and sign. The pay line is printed only for a viewer who may see the
     * offer's pay; for anyone else it says the figure is withheld, so a copy
     * never carries a figure its reader could not see on screen.
     *
     * @var \App\Models\RecruitmentJobOffer $offer
     * @var \App\Models\RecruitmentJobOfferVersion $version
     * @var bool $canSeeSalary
     */
    $inlineAssets ??= false;
    $font = function (string $path) use ($inlineAssets) {
        if (! $inlineAssets || ! is_file(public_path($path))) {
            return asset($path);
        }

        return 'data:font/truetype;charset=utf-8;base64,'.base64_encode(file_get_contents(public_path($path)));
    };
    $date = fn ($value) => $value ? $value->format('d/m/Y') : '—';
    $terms = $version->terms_json ?? [];
    $rows = [
        'المنصب' => (string) ($offer->position?->title_ar ?: $offer->position?->title),
        'نوع العقد' => (string) ($version->contractType?->name_ar ?: $version->contractType?->name),
        'نوع الدوام' => OfferTerms::employmentType(isset($terms['employment_type']) ? (int) $terms['employment_type'] : null),
        'مكان العمل' => OfferTerms::place(isset($terms['place']) ? (int) $terms['place'] : null),
        'تاريخ البدء' => $date($version->start_date),
        'تاريخ الانتهاء' => $date($version->end_date),
        'ساعات العمل الأسبوعية' => (string) $version->weekly_hours,
        'فترة التجربة' => $version->probation_days === null ? '—' : $version->probation_days.' يوماً',
        'المكافأة المالية' => OfferTerms::salary($version, $canSeeSalary),
    ];
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>{{ $fileName }}</title>
    <style>
        @font-face { font-family: 'somar'; src: url('{{ $font('fonts/SomarSans/SomarSans-Regular.ttf') }}') format('truetype'); font-weight: 400; }
        @font-face { font-family: 'somar'; src: url('{{ $font('fonts/SomarSans/SOMARSANS-BOLD.ttf') }}') format('truetype'); font-weight: 700; }
        @page { size: A4 portrait; margin: 20mm 18mm; }
        * { box-sizing: border-box; }
        body { font-family: 'somar', 'DejaVu Sans', sans-serif; margin: 0; color: #414042; font-size: 13pt; line-height: 1.7; }
        h1 { text-align: center; font-size: 20pt; margin: 0 0 8mm; }
        .meta { display: flex; justify-content: space-between; margin-bottom: 6mm; }
        table { width: 100%; border-collapse: collapse; margin: 4mm 0 6mm; }
        th, td { border: 1px solid #BCBEC0; padding: 2.5mm 3mm; text-align: right; vertical-align: top; }
        th { width: 38%; background: #F3F3F4; font-weight: 700; }
        .signatures { display: flex; justify-content: space-between; margin-top: 16mm; }
        .signatures div { width: 45%; border-top: 1px solid #414042; padding-top: 2mm; text-align: center; }
        .num { direction: ltr; unicode-bidi: embed; }
    </style>
</head>
<body>
    <h1>خطاب عرض عمل</h1>

    <div class="meta">
        <span>إلى: <strong>{{ $offer->application?->applicant?->full_name }}</strong></span>
        <span>التاريخ: <span class="num">{{ $date($version->sent_at ?? now()) }}</span></span>
    </div>

    <p>يسرّ مركز الرجاء المسيحي أن يقدّم لك عرض العمل التالي:</p>

    <table>
        @foreach ($rows as $label => $value)
            <tr><th>{{ $label }}</th><td>{{ $value }}</td></tr>
        @endforeach
        @if (filled($terms['notes'] ?? null))
            <tr><th>شروط أخرى</th><td>{!! nl2br(e($terms['notes'])) !!}</td></tr>
        @endif
    </table>

    @if ($offer->expires_at)
        <p>هذا العرض صالح حتى <span class="num">{{ $date($offer->expires_at) }}</span>.</p>
    @endif
    <p>يُرجى التوقيع أدناه بالموافقة على هذه الشروط. يُكتب العقد بعد القبول بالشروط نفسها.</p>

    <div class="signatures">
        <div>عن مركز الرجاء المسيحي<br>الاسم والتوقيع</div>
        <div>المرشّح<br>الاسم والتوقيع والتاريخ</div>
    </div>
</body>
</html>
