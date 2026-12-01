<?php

namespace App\Http\Controllers;

use App\Models\RecruitmentJobOffer;
use App\Services\ContractPdfRenderer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The offer letter of a sent offer, as a PDF (scenario P5, finding 3). The
 * offer is reached as on its page (visibleTo + the policy; a guessed id is a
 * 404) and only once a version went to the candidate. The pay line follows
 * the offer's pay gate (viewSalary). Nothing is emailed: HR hands it over.
 */
class RecruitmentJobOfferLetterController extends Controller
{
    public function __invoke(int $offerId, ContractPdfRenderer $renderer)
    {
        $user = auth()->user();
        $offer = RecruitmentJobOffer::query()->visibleTo($user)->findOrFail($offerId);
        Gate::authorize('view', $offer);

        $version = $offer->currentVersion()->with('contractType')->first();
        abort_if($version?->sent_at === null, 404);

        $offer->loadMissing(['application.applicant', 'position']);
        $fileName = 'offer-letter-'.$offer->getKey().'-v'.$version->version_no.'.pdf';
        $previous = app()->getLocale();
        app()->setLocale('ar');

        try {
            $pdf = $renderer->renderHtml(view('pdf.offer-letter', [
                'offer' => $offer,
                'version' => $version,
                'canSeeSalary' => Gate::allows('viewSalary', [$offer, $version]),
                'fileName' => $fileName,
                'inlineAssets' => true,
            ])->render());
        } catch (Throwable) {
            Log::error('Offer letter PDF failed.', ['offer_id' => $offer->getKey(), 'user_id' => $user->id]);

            return redirect()->route('recruitment.offers.show', ['offerId' => $offer->getKey()])
                ->with('toasts', [['type' => 'error', 'message' => __('recruitment-applicant.offers.letter_failed'), 'undo' => null]]);
        } finally {
            app()->setLocale($previous);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }
}
