<?php

namespace App\Http\Controllers;

use App\Services\LegacyStudentPaymentReview;
use App\Services\StudentRollover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TeacherHistoricalPaymentController extends Controller
{
    public function preview(Request $request, LegacyStudentPaymentReview $review, StudentRollover $rollover): View
    {
        $request->validate(['payment_csv' => ['required', 'file', 'mimes:csv,txt']]);
        $path = $request->file('payment_csv')->getRealPath();
        [$rows, $errors] = $review->readCsv($path);
        $plan = $review->plan($rows, $errors);
        $payload = ['mode' => 'historical_payments', 'admin' => $request->user()->id, 'expires' => now()->addMinutes(10)->timestamp,
            'file_hash' => hash_file('sha256', $path), 'database_hash' => $rollover->fingerprint()];
        $encoded = base64_encode(json_encode($payload));

        return view('teacher.reconcile', [
            'preview' => null, 'previewToken' => null,
            'historyPreview' => $plan,
            'historyToken' => $encoded.'.'.hash_hmac('sha256', $encoded, (string) config('app.key')),
        ]);
    }

    public function apply(Request $request, LegacyStudentPaymentReview $review, StudentRollover $rollover): RedirectResponse
    {
        $validated = $request->validate([
            'preview_token' => ['required', 'string'],
            'payment_csv' => ['required', 'file', 'mimes:csv,txt'],
            'confirm' => ['required', 'accepted'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
        ]);
        $parts = explode('.', $validated['preview_token'], 2);
        $signed = count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[0], (string) config('app.key')), $parts[1]);
        $payload = $signed ? json_decode(base64_decode($parts[0], true) ?: '', true) : null;
        $path = $request->file('payment_csv')->getRealPath();
        if (! is_array($payload) || ($payload['mode'] ?? null) !== 'historical_payments' || ($payload['admin'] ?? null) !== $request->user()->id
            || ($payload['expires'] ?? 0) < now()->timestamp || ! hash_equals((string) ($payload['file_hash'] ?? ''), hash_file('sha256', $path))
            || ! hash_equals((string) ($payload['database_hash'] ?? ''), $rollover->fingerprint())) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => 'Payment preview expired or data changed. Preview the CSV again.']);
        }
        [$rows, $errors] = $review->readCsv($path);
        $plan = $review->plan($rows, $errors);
        if ($plan['errors']) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => 'Payment history conflicts remain. Preview again.']);
        }
        try {
            $created = $review->apply($plan, $rollover, $payload['database_hash']);
        } catch (\RuntimeException $exception) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => $exception->getMessage()]);
        }
        logger()->info('historical_payments.imported', [
            'admin_id' => $request->user()->id, 'created' => $created, 'backup_reference' => $validated['backup_reference'],
        ]);

        return to_route('teacher.reconcile.index')->with('status', "Historical paid rows imported: {$created}. Existing amounts and family bills were not changed.");
    }
}
