<?php

namespace App\Services;

use App\Models\RecruitmentApplicant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Normalizes an applicant's identity and finds-or-creates their profile.
 *
 * A Candidate/Applicant is the person, reusable across campaigns; this is the
 * one place that decides whether two submissions are "the same person" so
 * that rule cannot drift between the public form and any future import or
 * admin-entry path (recruitment-execution-plan-ar.md, Phase 2 Task 1).
 *
 * // TODO (Business Rule): matching is on normalized email only. The plan
 * // explicitly forbids merging on name alone, but says nothing about phone.
 * // Today two submissions with the same phone but different emails become
 * // two separate applicants — safer than a wrong merge, but the business
 * // team may want a "possible duplicate" flag instead once they decide.
 */
class RecruitmentApplicantIdentityService
{
    public function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * Digits and a leading "+" only, after folding Arabic-Indic digits to
     * Western ones — the same normalization the rest of the app uses for
     * Arabic input (see en_digits() in app/Support/helpers.php).
     */
    public function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/[^0-9+]/', '', en_digits($phone));

        return $digits === '' ? null : $digits;
    }

    /**
     * Keyed with app.key, exactly as Team 1's PublicRecruitmentApplicationService
     * does, so an applicant created through either submission path resolves
     * to the same row. A bare sha256 of an email is reversible by dictionary;
     * an HMAC is not without the key.
     */
    public function identityKeyHash(string $emailNormalized): string
    {
        return hash_hmac('sha256', $emailNormalized, (string) config('app.key'));
    }

    /**
     * What a submission may write to an applicant that already exists.
     *
     * The applicant record belongs to a person, not to a submission: it is what
     * HR reads, calls and exports. A public form cannot prove the submitter
     * owns the email they typed, so anyone who knew an address could rewrite
     * that person's name and phone by applying to another campaign with it.
     *
     * Unless the submitter signed in as the person the email belongs to
     * (`$verified`, an internal campaign), they may only fill a field the
     * record has no value for. What they typed is not lost: every application
     * keeps its own answers.
     *
     * @param  array<string, mixed>  $incoming  column => submitted value
     * @return array<string, mixed>
     */
    public function writableFields(RecruitmentApplicant $applicant, array $incoming, bool $verified): array
    {
        if ($verified) {
            return $incoming;
        }

        return array_filter(
            $incoming,
            fn (mixed $value, string $column): bool => filled($value) && blank($applicant->getAttribute($column)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Find the applicant this email already belongs to, or create one.
     *
     * Locked so two submissions racing on the same email cannot each create
     * their own applicant row — the unique index on identity_key_hash is the
     * last net under that, but the lock avoids relying on catching that
     * constraint violation on the common path.
     *
     * @param  array{full_name: string, email: string, phone?: ?string, city_id?: ?int, source: string}  $data
     */
    public function findOrCreate(array $data): RecruitmentApplicant
    {
        $emailNormalized = $this->normalizeEmail($data['email']);
        $phoneNormalized = $this->normalizePhone($data['phone'] ?? null);
        $hash = $this->identityKeyHash($emailNormalized);

        return DB::transaction(function () use ($data, $emailNormalized, $phoneNormalized, $hash) {
            $applicant = RecruitmentApplicant::query()
                ->where('identity_key_hash', $hash)
                ->lockForUpdate()
                ->first();

            if ($applicant !== null) {
                // Nothing here proves the submitter owns this email, so they
                // may only fill in what the profile is still missing.
                $applicant->forceFill([
                    ...$this->writableFields($applicant, [
                        'full_name' => $data['full_name'],
                        'phone_normalized' => $phoneNormalized,
                        'city_id' => $data['city_id'] ?? null,
                    ], verified: false),
                    'last_seen_at' => now(),
                ])->save();

                return $applicant;
            }

            return RecruitmentApplicant::query()->create([
                'full_name' => $data['full_name'],
                'email_normalized' => $emailNormalized,
                'phone_normalized' => $phoneNormalized,
                'identity_key_hash' => $hash,
                'city_id' => $data['city_id'] ?? null,
                'source' => $data['source'],
                'last_seen_at' => now(),
            ]);
        });
    }

    /**
     * M5: the person HR is adding by hand, found or created.
     *
     * With an email, exactly findOrCreate(): the email is the identity, as
     * for every other path. Without one, the phone stands in for it, but only
     * when exactly one applicant already holds that number (the duplicate
     * detector's key: the last nine digits). Families and offices share
     * lines, so two or more holders is not a match: a new person is created
     * and the detector flags them as a possible duplicate, as it does for
     * everyone else. A person created without an email has no identity key;
     * the first email they later apply with starts its own record.
     *
     * Either way an existing record only gets its blanks filled: HR typed
     * what the candidate said, which proves no more than a public form does.
     *
     * @param  array{full_name: string, email?: ?string, phone: string, city_id?: ?int, source: string}  $data
     */
    public function findOrCreateForHr(array $data): RecruitmentApplicant
    {
        $email = $this->normalizeEmail((string) ($data['email'] ?? ''));

        if ($email !== '') {
            return $this->findOrCreate(['email' => $email] + $data);
        }

        $phoneNormalized = $this->normalizePhone($data['phone']);
        $key = app(RecruitmentDuplicateApplicantDetector::class)->phoneMatchKey($phoneNormalized);

        return DB::transaction(function () use ($data, $phoneNormalized, $key): RecruitmentApplicant {
            $holders = $key === null ? collect() : RecruitmentApplicant::query()
                ->where('phone_match_key', $key)
                ->whereNull('anonymized_at')
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($holders->count() === 1) {
                $applicant = $holders->first();
                $applicant->forceFill([
                    ...$this->writableFields($applicant, [
                        'full_name' => $data['full_name'],
                        'phone_normalized' => $phoneNormalized,
                        'city_id' => $data['city_id'] ?? null,
                    ], verified: false),
                    'last_seen_at' => now(),
                ])->save();

                return $applicant;
            }

            return RecruitmentApplicant::query()->create([
                'full_name' => $data['full_name'],
                'email_normalized' => null,
                'phone_normalized' => $phoneNormalized,
                'identity_key_hash' => null,
                'city_id' => $data['city_id'] ?? null,
                'source' => $data['source'],
                'last_seen_at' => now(),
            ]);
        });
    }
}
