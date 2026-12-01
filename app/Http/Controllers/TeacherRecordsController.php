<?php

namespace App\Http\Controllers;

use App\Models\FamilyBilling;
use App\Models\FamilyPaymentTransaction;
use App\Models\LegacyStudentPayment;
use App\Models\ParentLoginAudit;
use App\Models\ParentLoginOtp;
use App\Models\SiteSetting;
use App\Models\SocialTag;
use App\Models\Student;
use App\Models\StudentClassChange;
use App\Models\StudentNameChange;
use App\Models\User;
use App\Services\ParentProfileSyncFromPaymentsService;
use App\Services\PaymentReportingService;
use App\Services\SocialTagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TeacherRecordsController extends Controller
{
    public function __construct(
        private readonly SocialTagService $socialTagService,
        private readonly PaymentReportingService $paymentReportingService
    ) {}

    public function index(Request $request): View
    {
        $billingYear = \App\Models\SiteSetting::billingYear();
        $recordFilter = (string) $request->string('record_filter')->toString();
        $selectedClass = trim((string) $request->string('class_name')->toString());
        $selectedSocialTag = trim((string) $request->string('social_tag')->toString());
        $selectedStudentSocialTag = trim((string) $request->string('student_social_tag')->toString());
        $familyCodeQuery = trim((string) $request->string('family_code')->toString());
        $studentNameQuery = trim((string) $request->string('student_name')->toString());
        $studentStatusFilter = trim((string) $request->string('student_status', Student::STATUS_ACTIVE)->toString());
        $includeTransferred = $request->boolean('include_transferred');
        $sortBy = trim((string) $request->string('sort_by', 'paid_latest')->toString());
        $requestedSortDir = trim((string) $request->string('sort_dir')->toString());
        $studentNameSearchQuery = mb_strlen($studentNameQuery) >= 3 ? $studentNameQuery : '';
        $studentNameTooShort = $studentNameQuery !== '' && mb_strlen($studentNameQuery) < 3;
        if (! in_array($studentStatusFilter, array_merge(array_keys(Student::statusOptions()), ['all']), true)) {
            $studentStatusFilter = Student::STATUS_ACTIVE;
        }
        if ($includeTransferred && $studentStatusFilter === Student::STATUS_ACTIVE) {
            $studentStatusFilter = 'all';
        }
        if (! in_array($sortBy, ['paid_latest', 'name', 'class'], true)) {
            $sortBy = 'paid_latest';
        }
        $sortDir = in_array($requestedSortDir, ['asc', 'desc'], true)
            ? $requestedSortDir
            : ($sortBy === 'paid_latest' ? 'desc' : 'asc');

        $studentsQuery = Student::query()
            ->with('socialTags')
            ->where('billing_year', $billingYear);

        if ($studentStatusFilter === Student::STATUS_ACTIVE) {
            $studentsQuery->active();
        } elseif ($studentStatusFilter !== 'all') {
            $studentsQuery->where('status', $studentStatusFilter);
        }

        $students = $studentsQuery
            ->orderBy('family_code')
            ->orderBy('full_name')
            ->get();

        $activeFamilyCodes = Student::activeFamilyCodesForYear($billingYear);

        $onboardedParentUserIds = ParentLoginOtp::query()
            ->whereNotNull('user_id')
            ->whereNotNull('used_at')
            ->distinct()
            ->pluck('user_id');

        $onboardedParentUsers = User::query()
            ->withRole('parent')
            ->whereIn('id', $onboardedParentUserIds)
            ->get(['email', 'phone']);

        $onboardedParentEmails = $onboardedParentUsers
            ->pluck('email')
            ->filter()
            ->map(fn ($email) => mb_strtolower(trim((string) $email)))
            ->unique();

        $onboardedParentPhones = $onboardedParentUsers
            ->pluck('phone')
            ->filter()
            ->map(fn ($phone) => $this->normalizePhoneForMatch((string) $phone))
            ->filter()
            ->unique();

        $availableClasses = Student::query()
            ->where('billing_year', $billingYear)
            ->whereNotNull('class_name')
            ->where('class_name', '!=', '')
            ->distinct()
            ->orderBy('class_name')
            ->pluck('class_name')
            ->values();

        $socialTagLabels = $this->socialTagService->tagFilterOptions();
        $selectedSocialTag = $this->socialTagService->resolveFilterKey($selectedSocialTag);
        if ($selectedSocialTag !== '' && ! array_key_exists($selectedSocialTag, $socialTagLabels)) {
            $selectedSocialTag = '';
        }
        $selectedStudentSocialTag = $this->socialTagService->resolveFilterKey($selectedStudentSocialTag);
        if ($selectedStudentSocialTag !== '' && ! array_key_exists($selectedStudentSocialTag, $socialTagLabels)) {
            $selectedStudentSocialTag = '';
        }

        $familyBillingsByCode = FamilyBilling::query()
            ->where('billing_year', $billingYear)
            ->whereIn('family_code', $activeFamilyCodes->all())
            ->with('socialTags')
            ->get()
            ->keyBy(fn (FamilyBilling $billing): string => (string) $billing->family_code);
        $currentYearMetrics = $this->paymentReportingService->familyMetricsForYear($billingYear)->keyBy('family_code');

        $allStudentParentEmails = $students
            ->pluck('parent_email')
            ->filter()
            ->map(fn ($email) => mb_strtolower(trim((string) $email)))
            ->filter()
            ->unique()
            ->values();

        $allStudentParentPhones = $students
            ->pluck('parent_phone')
            ->filter()
            ->values();

        $allStudentParentPhoneVariants = $allStudentParentPhones
            ->flatMap(fn ($phone) => $this->buildPhoneMatchVariants((string) $phone))
            ->filter()
            ->unique()
            ->values();

        $linkedParentUsers = ($allStudentParentEmails->isEmpty() && $allStudentParentPhoneVariants->isEmpty())
            ? collect()
            : User::query()
                ->where('role', 'parent')
                ->where(function ($query) use ($allStudentParentEmails, $allStudentParentPhoneVariants): void {
                    if ($allStudentParentEmails->isNotEmpty()) {
                        $query->orWhereIn('email', $allStudentParentEmails->all());
                    }

                    if ($allStudentParentPhoneVariants->isNotEmpty()) {
                        $query->orWhereIn('phone', $allStudentParentPhoneVariants->all());
                    }
                })
                ->orderBy('name')
                ->get(['name', 'email', 'phone']);

        $parentNameByEmail = collect();
        $parentNameByPhone = collect();

        foreach ($linkedParentUsers as $parentUser) {
            $parentName = trim((string) ($parentUser->name ?? ''));

            if ($parentName === '' || $this->isPlaceholderParentName($parentName)) {
                continue;
            }

            $emailKey = mb_strtolower(trim((string) ($parentUser->email ?? '')));
            if ($emailKey !== '' && ! $parentNameByEmail->has($emailKey)) {
                $parentNameByEmail->put($emailKey, $parentName);
            }

            $phoneKey = $this->normalizePhoneForMatch((string) ($parentUser->phone ?? ''));
            if ($phoneKey !== '' && ! $parentNameByPhone->has($phoneKey)) {
                $parentNameByPhone->put($phoneKey, $parentName);
            }
        }

        $familyCodesWithResolvedParent = $students
            ->filter(function (Student $student) use ($parentNameByEmail, $parentNameByPhone): bool {
                if (! filled($student->family_code)) {
                    return false;
                }

                $studentParentName = trim((string) ($student->parent_name ?? ''));
                if ($studentParentName !== '' && ! $this->isPlaceholderParentName($studentParentName)) {
                    return true;
                }

                $studentEmail = mb_strtolower(trim((string) ($student->parent_email ?? '')));
                if ($studentEmail !== '' && $parentNameByEmail->has($studentEmail)) {
                    return true;
                }

                $studentPhone = $this->normalizePhoneForMatch((string) ($student->parent_phone ?? ''));

                return $studentPhone !== '' && $parentNameByPhone->has($studentPhone);
            })
            ->pluck('family_code')
            ->filter()
            ->map(fn ($familyCode) => (string) $familyCode)
            ->unique()
            ->values();

        $paidThisYearFamilyCodes = FamilyBilling::query()
            ->where('billing_year', $billingYear)
            ->where(function ($query): void {
                $query->where('status', 'paid')
                    ->orWhereColumn('paid_amount', '>=', 'fee_amount');
            })
            ->pluck('family_code')
            ->filter()
            ->map(fn ($familyCode) => (string) $familyCode)
            ->unique()
            ->values();

        $lastYear = $billingYear - 1;
        $paidLastYearFamilyCodes = FamilyBilling::query()
            ->where('billing_year', $lastYear)
            ->where(function ($query): void {
                $query->where('status', 'paid')
                    ->orWhereColumn('paid_amount', '>=', 'fee_amount');
            })
            ->pluck('family_code')
            ->filter()
            ->map(fn ($familyCode) => (string) $familyCode)
            ->merge(
                LegacyStudentPayment::query()
                    ->where('source_year', $lastYear)
                    ->where('payment_status', 'paid')
                    ->pluck('family_code')
                    ->filter()
                    ->map(fn ($familyCode) => (string) $familyCode)
            )
            ->unique()
            ->values();

        $latestPaidTimestampByFamily = FamilyPaymentTransaction::query()
            ->selectRaw('family_billings.family_code as family_code, MAX(COALESCE(family_payment_transactions.paid_at, family_payment_transactions.created_at)) as latest_paid_at')
            ->join('family_billings', 'family_billings.id', '=', 'family_payment_transactions.family_billing_id')
            ->where('family_billings.billing_year', $billingYear)
            ->where('family_payment_transactions.status', 'success')
            ->groupBy('family_billings.family_code')
            ->pluck('latest_paid_at', 'family_code');

        $filteredStudents = $students
            ->when($recordFilter === 'duplicates', fn ($collection) => $collection->filter(fn (Student $student) => $student->is_duplicate))
            ->when($recordFilter === 'paid-this-year', fn ($collection) => $collection->filter(
                fn (Student $student) => filled($student->family_code) && $paidThisYearFamilyCodes->contains((string) $student->family_code)
            ))
            ->when($recordFilter === 'paid-incomplete-parent', fn ($collection) => $collection->filter(
                fn (Student $student) => filled($student->family_code)
                    && $paidThisYearFamilyCodes->contains((string) $student->family_code)
                    && ! $familyCodesWithResolvedParent->contains((string) $student->family_code)
            ))
            ->when($recordFilter === 'paid-last-year', fn ($collection) => $collection->filter(
                fn (Student $student) => filled($student->family_code) && $paidLastYearFamilyCodes->contains((string) $student->family_code)
            ))
            ->when($recordFilter === 'registered-parent', function ($collection) use ($onboardedParentEmails, $onboardedParentPhones) {
                return $collection->filter(function (Student $student) use ($onboardedParentEmails, $onboardedParentPhones): bool {
                    $studentEmail = mb_strtolower(trim((string) ($student->parent_email ?? '')));
                    $studentPhone = $this->normalizePhoneForMatch((string) ($student->parent_phone ?? ''));

                    if ($studentEmail !== '' && $onboardedParentEmails->contains($studentEmail)) {
                        return true;
                    }

                    if ($studentPhone !== '' && $onboardedParentPhones->contains($studentPhone)) {
                        return true;
                    }

                    return false;
                });
            })
            ->when($recordFilter === 'registered-parent-profile-unpaid', function ($collection) use ($onboardedParentEmails, $onboardedParentPhones, $paidThisYearFamilyCodes, $familyCodesWithResolvedParent) {
                return $collection->filter(function (Student $student) use ($onboardedParentEmails, $onboardedParentPhones, $paidThisYearFamilyCodes, $familyCodesWithResolvedParent): bool {
                    $isPaidThisYear = filled($student->family_code) && $paidThisYearFamilyCodes->contains((string) $student->family_code);

                    if ($isPaidThisYear) {
                        return false;
                    }

                    $hasParentFile = filled($student->family_code)
                        && $familyCodesWithResolvedParent->contains((string) $student->family_code);
                    if (! $hasParentFile) {
                        return false;
                    }

                    $studentEmail = mb_strtolower(trim((string) ($student->parent_email ?? '')));
                    $studentPhone = $this->normalizePhoneForMatch((string) ($student->parent_phone ?? ''));

                    if ($studentEmail !== '' && $onboardedParentEmails->contains($studentEmail)) {
                        return true;
                    }

                    if ($studentPhone !== '' && $onboardedParentPhones->contains($studentPhone)) {
                        return true;
                    }

                    return false;
                });
            })
            ->when($selectedSocialTag !== '', fn ($collection) => $collection->filter(
                fn (Student $student) => $this->socialTagService->familyMatchesFilter(
                    $familyBillingsByCode->get((string) $student->family_code),
                    $student,
                    $selectedSocialTag
                )
            ))
            ->when($selectedStudentSocialTag !== '', fn ($collection) => $collection->filter(
                fn (Student $student) => $this->socialTagService->studentMatchesFilter($student, $selectedStudentSocialTag)
            ))
            ->when($selectedClass !== '', fn ($collection) => $collection->filter(fn (Student $student) => (string) $student->class_name === $selectedClass))
            ->when($familyCodeQuery !== '', function ($collection) use ($familyCodeQuery) {
                $needle = mb_strtolower($familyCodeQuery);

                return $collection->filter(function (Student $student) use ($needle): bool {
                    return str_contains(mb_strtolower((string) ($student->family_code ?? '')), $needle);
                });
            })
            ->when($studentNameSearchQuery !== '', function ($collection) use ($studentNameSearchQuery) {
                $needle = mb_strtolower($studentNameSearchQuery);

                return $collection->filter(function (Student $student) use ($needle): bool {
                    return str_contains(mb_strtolower((string) ($student->full_name ?? '')), $needle);
                });
            })
            ->values();

        $studentsWithResolvedParents = $filteredStudents
            ->map(function (Student $student) use ($parentNameByEmail, $parentNameByPhone, $latestPaidTimestampByFamily): Student {
                $studentEmail = mb_strtolower(trim((string) ($student->parent_email ?? '')));
                $studentPhone = $this->normalizePhoneForMatch((string) ($student->parent_phone ?? ''));

                $resolvedParentName = null;
                $studentParentName = trim((string) ($student->parent_name ?? ''));
                $studentParentNameIsPlaceholder = $this->isPlaceholderParentName($studentParentName);

                if ($studentParentName !== '' && ! $studentParentNameIsPlaceholder) {
                    $resolvedParentName = $studentParentName;
                } elseif ($studentEmail !== '' && $parentNameByEmail->has($studentEmail)) {
                    $resolvedParentName = $parentNameByEmail->get($studentEmail);
                } elseif ($studentPhone !== '' && $parentNameByPhone->has($studentPhone)) {
                    $resolvedParentName = $parentNameByPhone->get($studentPhone);
                }

                $student->setAttribute('resolved_parent_name', $resolvedParentName ?: $student->parent_name);
                $student->setAttribute(
                    'latest_paid_yuran_at',
                    filled($student->family_code)
                        ? $latestPaidTimestampByFamily->get((string) $student->family_code)
                        : null
                );

                return $student;
            })
            ->values();

        $studentsWithResolvedParents = $studentsWithResolvedParents
            ->sort(function (Student $a, Student $b) use ($sortBy, $sortDir): int {
                if ($sortBy === 'name') {
                    $aName = mb_strtolower(trim((string) ($a->full_name ?? '')));
                    $bName = mb_strtolower(trim((string) ($b->full_name ?? '')));

                    if ($aName !== $bName) {
                        return $sortDir === 'asc'
                            ? strcmp($aName, $bName)
                            : strcmp($bName, $aName);
                    }
                } elseif ($sortBy === 'class') {
                    $aClass = mb_strtolower(trim((string) ($a->class_name ?? '')));
                    $bClass = mb_strtolower(trim((string) ($b->class_name ?? '')));

                    if ($aClass !== $bClass) {
                        return $sortDir === 'asc'
                            ? strcmp($aClass, $bClass)
                            : strcmp($bClass, $aClass);
                    }

                    $aName = mb_strtolower(trim((string) ($a->full_name ?? '')));
                    $bName = mb_strtolower(trim((string) ($b->full_name ?? '')));
                    if ($aName !== $bName) {
                        return strcmp($aName, $bName);
                    }
                } else {
                    $aTs = $a->latest_paid_yuran_at ? strtotime((string) $a->latest_paid_yuran_at) : 0;
                    $bTs = $b->latest_paid_yuran_at ? strtotime((string) $b->latest_paid_yuran_at) : 0;

                    if ($aTs !== $bTs) {
                        return $sortDir === 'asc'
                            ? ($aTs <=> $bTs)
                            : ($bTs <=> $aTs);
                    }
                }

                $aFamily = mb_strtolower((string) ($a->family_code ?? ''));
                $bFamily = mb_strtolower((string) ($b->family_code ?? ''));

                if ($aFamily !== $bFamily) {
                    return strcmp($aFamily, $bFamily);
                }

                $aName = mb_strtolower(trim((string) ($a->full_name ?? '')));
                $bName = mb_strtolower(trim((string) ($b->full_name ?? '')));

                return strcmp($aName, $bName);
            })
            ->values();

        $familyBillings = FamilyBilling::query()
            ->where('billing_year', $billingYear)
            ->whereIn('family_code', $activeFamilyCodes->all())
            ->withCount('students')
            ->orderBy('family_code')
            ->get();

        $outstandingByFamilyCode = $familyBillings
            ->mapWithKeys(fn (FamilyBilling $billing): array => [
                (string) $billing->family_code => (float) $billing->outstanding_amount,
            ]);

        $studentsWithResolvedParents = $studentsWithResolvedParents
            ->map(function (Student $student) use ($outstandingByFamilyCode, $familyBillingsByCode, $currentYearMetrics): Student {
                $familyCode = (string) ($student->family_code ?? '');
                $currentMetric = $familyCode !== '' ? $currentYearMetrics->get($familyCode) : null;

                if (! $student->isActiveStatus() && $currentMetric === null) {
                    $student->setAttribute('current_year_outstanding_balance', 0.0);
                } elseif ($familyCode !== '' && $outstandingByFamilyCode->has($familyCode)) {
                    $student->setAttribute('current_year_outstanding_balance', (float) $outstandingByFamilyCode->get($familyCode));
                } else {
                    $student->setAttribute('current_year_outstanding_balance', max(0, (float) $student->outstanding_balance));
                }

                $student->setAttribute(
                    'resolved_social_tags',
                    $familyCode !== ''
                        ? $this->socialTagService->resolveFamilyTagNames(
                            $familyBillingsByCode->get($familyCode) ?? new FamilyBilling([
                                'family_code' => $familyCode,
                                'billing_year' => $student->billing_year,
                            ]),
                            $student
                        )->values()->all()
                        : []
                );
                $student->setAttribute(
                    'resolved_student_social_tags',
                    $this->socialTagService->resolveStudentTagNames($student)->values()->all()
                );
                $student->setAttribute(
                    'current_year_payment_status',
                    (string) ($currentMetric['status_label'] ?? (! $student->isActiveStatus() ? 'Dikecualikan' : 'Belum Mula'))
                );
                $student->setAttribute(
                    'current_year_payment_status_key',
                    (string) ($currentMetric['status_key'] ?? (! $student->isActiveStatus() ? (string) $student->status : 'not_started'))
                );
                $student->setAttribute('current_year_payment_plan_label', (string) ($currentMetric['plan_label'] ?? '-'));
                $student->setAttribute('current_year_paid_amount', (float) ($currentMetric['paid_amount'] ?? 0));
                $student->setAttribute('current_year_installment_summary', (string) ($currentMetric['paid_installments_summary'] ?? '-'));
                $student->setAttribute('current_year_donation_total', (float) ($currentMetric['donation_total'] ?? 0));

                return $student;
            })
            ->values();

        $filteredFamilyCodes = $filteredStudents
            ->pluck('family_code')
            ->filter()
            ->unique()
            ->values();

        $filtersActive = $recordFilter !== ''
            || $selectedSocialTag !== ''
            || $selectedStudentSocialTag !== ''
            || $selectedClass !== ''
            || $familyCodeQuery !== ''
            || $studentNameQuery !== ''
            || $studentStatusFilter !== Student::STATUS_ACTIVE;
        $filteredFamilyBillings = $filtersActive
            ? $familyBillings
                ->filter(fn (FamilyBilling $billing) => $filteredFamilyCodes->contains($billing->family_code))
                ->values()
            : $familyBillings;

        $studentCount = $students->count();
        $familiesCount = $filteredFamilyCodes->count();
        $studentsWithoutFamily = $students->filter(fn (Student $student) => blank($student->family_code))->count();
        $duplicateCount = $students->filter(fn (Student $student) => $student->is_duplicate)->count();
        $totalBilled = (float) $filteredFamilyBillings->sum('fee_amount');
        $totalCollected = (float) $filteredFamilyBillings->sum('paid_amount');
        $totalOutstanding = (float) $filteredFamilyBillings->sum(fn (FamilyBilling $billing): float => $billing->outstanding_amount);
        $familiesPaid = $filteredFamilyBillings->filter(fn (FamilyBilling $billing): bool => $billing->outstanding_amount <= 0)->count();

        return view('teacher.records', [
            'billingYear' => $billingYear,
            'lastYear' => $lastYear,
            'students' => $studentsWithResolvedParents,
            'paidThisYearFamilyCodes' => $paidThisYearFamilyCodes,
            'familyBillings' => $filteredFamilyBillings,
            'studentCount' => $studentCount,
            'familiesCount' => $familiesCount,
            'studentsWithoutFamily' => $studentsWithoutFamily,
            'duplicateCount' => $duplicateCount,
            'totalBilled' => $totalBilled,
            'totalCollected' => $totalCollected,
            'totalOutstanding' => $totalOutstanding,
            'familiesPaid' => $familiesPaid,
            'availableClasses' => $availableClasses,
            'recordFilter' => $recordFilter,
            'selectedSocialTag' => $selectedSocialTag,
            'selectedStudentSocialTag' => $selectedStudentSocialTag,
            'selectedClass' => $selectedClass,
            'familyCodeQuery' => $familyCodeQuery,
            'studentNameQuery' => $studentNameQuery,
            'studentStatusFilter' => $studentStatusFilter,
            'includeTransferred' => $includeTransferred,
            'studentNameTooShort' => $studentNameTooShort,
            'studentStatusOptions' => Student::statusOptions(),
            'filtersActive' => $filtersActive,
            'paidLastYearFamilyCodes' => $paidLastYearFamilyCodes,
            'sortBy' => $sortBy,
            'sortDir' => $sortDir,
            'socialTagLabels' => $socialTagLabels,
        ]);
    }

    public function reviewDuplicate(Student $student): View
    {
        abort_unless($student->is_duplicate, 404);

        $matchingStudents = Student::query()
            ->whereRaw('LOWER(full_name) = ?', [strtolower($student->full_name)])
            ->whereRaw('LOWER(COALESCE(class_name, "")) = ?', [strtolower((string) $student->class_name)])
            ->orderBy('family_code')
            ->orderBy('student_no')
            ->get();

        $selectedFamilyStudents = filled($student->family_code)
            ? Student::query()
                ->where('family_code', $student->family_code)
                ->orderBy('student_no')
                ->get()
            : collect([$student]);

        $keptFamilyCodes = $matchingStudents
            ->filter(function (Student $match) use ($student): bool {
                if (filled($student->family_code)) {
                    return filled($match->family_code) && $match->family_code !== $student->family_code;
                }

                return ! $match->is($student) && filled($match->family_code);
            })
            ->pluck('family_code')
            ->filter()
            ->unique()
            ->values();

        $keptFamilyStudents = $keptFamilyCodes->isNotEmpty()
            ? Student::query()
                ->whereIn('family_code', $keptFamilyCodes)
                ->orderBy('family_code')
                ->orderBy('student_no')
                ->get()
            : $matchingStudents
                ->filter(fn (Student $match): bool => ! $match->is($student))
                ->values();

        return view('teacher.review-duplicate', [
            'student' => $student,
            'matchingStudents' => $matchingStudents,
            'selectedFamilyStudents' => $selectedFamilyStudents,
            'keptFamilyStudents' => $keptFamilyStudents,
        ]);
    }

    public function syncParentProfilesFromPayments(
        Request $request,
        ParentProfileSyncFromPaymentsService $syncService
    ): RedirectResponse {
        Gate::authorize('manageStudentRecords');

        $result = $syncService->run();

        $status = sprintf(
            'Parent profile sync selesai: %d families dipadankan, %d rekod murid dikemas kini, %d akaun parent dikemas kini.',
            (int) ($result['families_matched'] ?? 0),
            (int) ($result['students_updated'] ?? 0),
            (int) ($result['users_updated'] ?? 0)
        );

        return redirect()
            ->route('teacher.records')
            ->with('status', $status);
    }

    public function destroyDuplicate(Student $student): RedirectResponse
    {
        Gate::authorize('manageStudentRecords');

        abort_unless($student->is_duplicate, 404);

        DB::transaction(function () use ($student): void {
            $matchingStudents = Student::query()
                ->whereRaw('LOWER(full_name) = ?', [strtolower($student->full_name)])
                ->whereRaw('LOWER(COALESCE(class_name, "")) = ?', [strtolower((string) $student->class_name)])
                ->orderBy('id')
                ->get();

            if (filled($student->family_code)) {
                FamilyBilling::query()
                    ->where('family_code', $student->family_code)
                    ->delete();

                Student::query()
                    ->where('family_code', $student->family_code)
                    ->delete();
            } else {
                $student->delete();
            }

            if ($matchingStudents->count() <= 2) {
                Student::query()
                    ->whereRaw('LOWER(full_name) = ?', [strtolower($student->full_name)])
                    ->whereRaw('LOWER(COALESCE(class_name, "")) = ?', [strtolower((string) $student->class_name)])
                    ->update(['is_duplicate' => false]);
            }
        });

        return redirect()
            ->route('teacher.records')
            ->with('status', filled($student->family_code)
                ? 'Duplicate family group and its students were removed after review.'
                : 'Duplicate student record removed after review.');
    }

    public function familyDetail(string $familyCode): View
    {
        $students = Student::query()
            ->with('socialTags')
            ->where('family_code', $familyCode)
            ->orderBy('full_name')
            ->get();

        abort_if($students->isEmpty(), 404);

        $familyBillings = FamilyBilling::query()
            ->where('family_code', $familyCode)
            ->with([
                'phones' => fn ($query) => $query->orderBy('id'),
                'socialTags',
            ])
            ->orderByDesc('billing_year')
            ->get();

        $paymentFilter = $this->normalizePaymentFilter((string) request()->query('payment_status', 'all'));

        $paymentHistory = FamilyPaymentTransaction::query()
            ->with(['familyBilling', 'user'])
            ->whereIn('family_billing_id', $familyBillings->pluck('id'))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (FamilyPaymentTransaction $payment): bool => $this->paymentMatchesFilter($payment, $paymentFilter))
            ->values();
        $portalDonationByPaymentId = $paymentHistory
            ->mapWithKeys(fn (FamilyPaymentTransaction $payment): array => [
                $payment->id => $this->isPaymentSuccessful($payment)
                    ? $this->resolvePortalDonationAmount($payment)
                    : 0.0,
            ]);

        $parentRawPhones = $students
            ->pluck('parent_phone')
            ->filter()
            ->unique();

        $parentPhoneVariants = $parentRawPhones
            ->flatMap(fn ($phone) => $this->buildPhoneMatchVariants((string) $phone))
            ->filter()
            ->unique()
            ->values();

        $parentNormalizedPhones = $parentRawPhones
            ->map(fn ($phone) => $this->normalizePhoneForMatch((string) $phone))
            ->filter()
            ->unique()
            ->values();

        $parentEmails = $students
            ->pluck('parent_email')
            ->filter()
            ->map(fn ($email) => mb_strtolower(trim((string) $email)))
            ->filter()
            ->unique();

        $linkedParents = User::query()
            ->where('role', 'parent')
            ->orderBy('name')
            ->get()
            ->filter(function (User $user) use ($parentEmails, $parentNormalizedPhones, $parentPhoneVariants): bool {
                $userEmail = mb_strtolower(trim((string) ($user->email ?? '')));
                $userPhone = trim((string) ($user->phone ?? ''));
                $userNormalizedPhone = $this->normalizePhoneForMatch($userPhone);

                return ($userEmail !== '' && $parentEmails->contains($userEmail))
                    || ($userPhone !== '' && $parentPhoneVariants->contains($userPhone))
                    || ($userNormalizedPhone !== '' && $parentNormalizedPhones->contains($userNormalizedPhone));
            })
            ->values();

        $successfulPayerName = FamilyPaymentTransaction::query()
            ->whereIn('family_billing_id', $familyBillings->pluck('id'))
            ->where('status', 'success')
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->pluck('payer_name')
            ->map(fn ($name): string => trim((string) $name))
            ->first(fn (string $name): bool => $name !== '' && preg_match('/^parent\s+'.preg_quote(strtolower(SiteSetting::schoolCode()), '/').'-/i', $name) !== 1);

        $anyPayerName = FamilyPaymentTransaction::query()
            ->whereIn('family_billing_id', $familyBillings->pluck('id'))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->pluck('payer_name')
            ->map(fn ($name): string => trim((string) $name))
            ->first(fn (string $name): bool => $name !== '' && preg_match('/^parent\s+'.preg_quote(strtolower(SiteSetting::schoolCode()), '/').'-/i', $name) !== 1);

        $linkedParentName = $linkedParents
            ->pluck('name')
            ->map(fn ($name): string => trim((string) $name))
            ->first(fn (string $name): bool => $name !== '' && preg_match('/^parent\s+'.preg_quote(strtolower(SiteSetting::schoolCode()), '/').'-/i', $name) !== 1);

        $familyResolvedParentName = (string) ($successfulPayerName ?: $anyPayerName ?: $linkedParentName ?: '');

        $students = $students
            ->map(function (Student $student) use ($familyResolvedParentName): Student {
                $studentParentName = trim((string) ($student->parent_name ?? ''));
                $resolvedParentName = $studentParentName;

                if ($resolvedParentName === '' || preg_match('/^parent\s+'.preg_quote(strtolower(SiteSetting::schoolCode()), '/').'-/i', $resolvedParentName) === 1) {
                    $resolvedParentName = $familyResolvedParentName;
                }

                $student->setAttribute('resolved_parent_name', $resolvedParentName);
                $student->setAttribute(
                    'resolved_student_social_tags',
                    $this->socialTagService->resolveStudentTagNames($student)->values()->all()
                );

                return $student;
            })
            ->values();

        $accessLogsQuery = ParentLoginOtp::query();
        $linkedParentIds = $linkedParents->pluck('id')->filter()->values();

        if ($linkedParentIds->isNotEmpty() || $parentPhoneVariants->isNotEmpty()) {
            $accessLogsQuery->where(function ($query) use ($linkedParentIds, $parentPhoneVariants) {
                if ($linkedParentIds->isNotEmpty()) {
                    $query->orWhereIn('user_id', $linkedParentIds->all());
                }

                if ($parentPhoneVariants->isNotEmpty()) {
                    $query->orWhereIn('phone', $parentPhoneVariants->all());
                }
            });
        } else {
            $accessLogsQuery->whereRaw('1 = 0');
        }

        $accessLogs = $accessLogsQuery
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $successfulLogins = $accessLogs->filter(fn (ParentLoginOtp $log): bool => $log->used_at !== null)->count();
        $latestAccessAt = $accessLogs->first()?->created_at;
        $isOnboarded = $linkedParents->isNotEmpty() && $successfulLogins > 0;

        $attachedFamilyPhones = $familyBillings
            ->flatMap(fn (FamilyBilling $billing) => $billing->phones->pluck('phone'))
            ->map(fn ($phone) => trim((string) $phone))
            ->filter()
            ->unique()
            ->values();

        $attachedFamilyNormalizedPhones = $attachedFamilyPhones
            ->map(fn (string $phone) => $this->normalizePhoneForMatch($phone))
            ->filter()
            ->unique()
            ->values();

        $latestFamilyPhoneLoginByNormalized = $attachedFamilyNormalizedPhones->isEmpty()
            ? collect()
            : ParentLoginAudit::query()
                ->selectRaw('normalized_phone, MAX(logged_in_at) as latest_logged_in_at')
                ->whereIn('normalized_phone', $attachedFamilyNormalizedPhones->all())
                ->groupBy('normalized_phone')
                ->get()
                ->keyBy('normalized_phone');

        $familyPhoneAccess = $attachedFamilyPhones
            ->map(function (string $phone) use ($latestFamilyPhoneLoginByNormalized): array {
                $normalized = $this->normalizePhoneForMatch($phone);
                $latestLogin = $normalized !== ''
                    ? $latestFamilyPhoneLoginByNormalized->get($normalized)?->latest_logged_in_at
                    : null;

                return [
                    'phone' => $phone,
                    'latest_login_at' => $latestLogin ? now()->parse((string) $latestLogin) : null,
                ];
            })
            ->values();

        $currentBilling = $familyBillings->first();
        $currentFamilySocialTags = $currentBilling
            ? $this->socialTagService->resolveFamilyTagNames($currentBilling)
            : collect();
        $availableSocialTags = $this->socialTagService->activeTags();
        $totalPaid = (float) $familyBillings->sum('paid_amount');
        $totalBilled = (float) $familyBillings->sum('fee_amount');
        $totalOutstanding = max(0, $totalBilled - $totalPaid);
        $parentProfileName = (string) ($students->pluck('parent_name')->filter()->first() ?? '');
        $parentProfileEmail = (string) ($students->pluck('parent_email')->filter()->first() ?? '');
        $studentIds = $students->pluck('id')->filter()->values();
        $studentNameChangesByStudentId = StudentNameChange::tableIsAvailable()
            ? StudentNameChange::query()
                ->with('changedBy:id,name,email')
                ->whereIn('student_id', $studentIds->all())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('student_id')
            : collect();
        $studentClassChangesByStudentId = StudentClassChange::tableIsAvailable()
            ? StudentClassChange::query()
                ->with('changedBy:id,name,email')
                ->whereIn('student_id', $studentIds->all())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('student_id')
            : collect();
        $availableClasses = Student::query()
            ->whereNotNull('class_name')
            ->where('class_name', '!=', '')
            ->distinct()
            ->orderBy('class_name')
            ->pluck('class_name')
            ->map(fn ($className): string => trim((string) $className))
            ->filter()
            ->unique()
            ->values();
        $studentNames = $students
            ->pluck('full_name')
            ->map(fn ($name) => $this->normalizeNameForLegacyMatch((string) $name))
            ->filter()
            ->unique();

        $legacyPaymentCandidates = LegacyStudentPayment::query()
            ->where(function ($query) use ($familyCode, $studentIds) {
                $query->where('family_code', $familyCode);

                if ($studentIds->isNotEmpty()) {
                    $query->orWhereIn('student_id', $studentIds->all());
                }
            })
            ->where('payment_status', 'paid')
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        $legacyPayments = $legacyPaymentCandidates
            ->filter(function (LegacyStudentPayment $payment) use ($familyCode, $studentIds, $studentNames): bool {
                if ($payment->student_id !== null && $studentIds->contains((int) $payment->student_id)) {
                    return true;
                }

                if ((string) $payment->family_code !== $familyCode) {
                    return false;
                }

                $legacyName = $this->normalizeNameForLegacyMatch((string) $payment->student_name);

                return $legacyName !== '' && $studentNames->contains($legacyName);
            })
            ->values();

        $legacyPayments = $legacyPayments
            ->groupBy(function (LegacyStudentPayment $payment): string {
                $reference = trim((string) $payment->payment_reference);
                if ($reference !== '') {
                    // Normalize reference key so mixed case/spacing from legacy imports still collapse to one payer detail.
                    $normalizedReference = preg_replace('/\s+/', '', mb_strtoupper($reference)) ?? '';

                    return $normalizedReference !== '' ? $normalizedReference : $reference;
                }

                return sprintf(
                    'NOREF:%s:%s:%0.2f:%d',
                    (string) $payment->family_code,
                    optional($payment->paid_at)->format('Y-m-d H:i:s') ?? '-',
                    (float) $payment->amount_paid,
                    (int) $payment->id
                );
            })
            ->map(function (Collection $group): object {
                /** @var LegacyStudentPayment $first */
                $first = $group->first();

                return (object) [
                    'paid_at' => $group->pluck('paid_at')->filter()->sort()->first() ?? $first->paid_at,
                    'payment_reference' => $first->payment_reference,
                    'amount_paid' => (float) $group->max('amount_paid'),
                    'donation_amount' => (float) $group->max('donation_amount'),
                    'source_year' => (int) ($first->source_year ?? now()->year),
                ];
            })
            ->sortByDesc(fn (object $row) => $row->paid_at ? $row->paid_at->timestamp : 0)
            ->values();

        $legacyPaidTotal = (float) $legacyPayments->sum(fn (object $row): float => (float) $row->amount_paid);
        $legacyDonationTotal = (float) $legacyPayments->sum(fn (object $row): float => (float) $row->donation_amount);

        return view('teacher.family-profile', [
            'familyCode' => $familyCode,
            'students' => $students,
            'linkedParents' => $linkedParents,
            'familyBillings' => $familyBillings,
            'paymentHistory' => $paymentHistory,
            'accessLogs' => $accessLogs,
            'currentBilling' => $currentBilling,
            'totalPaid' => $totalPaid,
            'totalBilled' => $totalBilled,
            'totalOutstanding' => $totalOutstanding,
            'parentProfileName' => $parentProfileName,
            'parentProfileEmail' => $parentProfileEmail,
            'paymentFilter' => $paymentFilter,
            'isOnboarded' => $isOnboarded,
            'successfulLogins' => $successfulLogins,
            'latestAccessAt' => $latestAccessAt,
            'familyPhoneAccess' => $familyPhoneAccess,
            'portalDonationByPaymentId' => $portalDonationByPaymentId,
            'legacyPayments' => $legacyPayments,
            'legacyPaidTotal' => $legacyPaidTotal,
            'legacyDonationTotal' => $legacyDonationTotal,
            'availableSocialTags' => $availableSocialTags,
            'currentFamilySocialTags' => $currentFamilySocialTags,
            'socialTagLabels' => $this->enabledSocialTagLabels(),
            'studentNameChangesByStudentId' => $studentNameChangesByStudentId,
            'studentClassChangesByStudentId' => $studentClassChangesByStudentId,
            'availableClasses' => $availableClasses,
            'studentStatusOptions' => Student::statusOptions(),
        ]);
    }

    public function updateFamilyParentProfile(Request $request, string $familyCode): RedirectResponse
    {
        Gate::authorize('manageStudentRecords');

        $students = Student::query()
            ->where('family_code', $familyCode)
            ->get();

        abort_if($students->isEmpty(), 404);

        $validated = $request->validate([
            'parent_name' => ['nullable', 'string', 'max:255', 'required_without:parent_email'],
            'parent_email' => ['nullable', 'email', 'max:255', 'required_without:parent_name'],
        ]);

        $parentName = array_key_exists('parent_name', $validated)
            ? trim((string) $validated['parent_name'])
            : null;
        $parentEmail = array_key_exists('parent_email', $validated)
            ? mb_strtolower(trim((string) $validated['parent_email']))
            : null;

        $updates = [];
        if ($parentName !== null && $parentName !== '') {
            $updates['parent_name'] = $parentName;
        }
        if ($parentEmail !== null && $parentEmail !== '') {
            $updates['parent_email'] = $parentEmail;
        }

        if ($updates === []) {
            return redirect()
                ->route('teacher.records.family', ['familyCode' => $familyCode])
                ->withErrors(['parent_name' => 'Sila isi sekurang-kurangnya nama atau email untuk dikemas kini.']);
        }

        Student::query()
            ->where('family_code', $familyCode)
            ->update($updates);

        return redirect()
            ->route('teacher.records.family', ['familyCode' => $familyCode])
            ->with('status', 'Family parent profile updated successfully.');
    }

    public function updateFamilySocialTags(Request $request, string $familyCode): RedirectResponse
    {
        Gate::authorize('manageStudentRecords');

        $students = Student::query()
            ->where('family_code', $familyCode)
            ->get();

        abort_if($students->isEmpty(), 404);

        $currentBilling = FamilyBilling::query()
            ->where('family_code', $familyCode)
            ->with('socialTags')
            ->orderByDesc('billing_year')
            ->first();

        abort_if(! $currentBilling, 404);

        $validated = $request->validate([
            'target_type' => ['nullable', 'string', Rule::in(['family'])],
            'social_tag_ids' => ['nullable', 'array'],
            'social_tag_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('social_tags', 'id')->where('is_active', true),
            ],
            'new_social_tag_name' => ['nullable', 'string', 'max:255'],
        ]);

        $selectedTags = SocialTag::query()
            ->whereIn('id', collect($validated['social_tag_ids'] ?? [])->map(fn ($id): int => (int) $id)->all())
            ->where('is_active', true)
            ->get();

        $newTag = $this->socialTagService->findOrCreateByName((string) ($validated['new_social_tag_name'] ?? ''), $request->user()?->id);
        if ($newTag && $newTag->is_active) {
            $selectedTags = $selectedTags->push($newTag)->unique('id')->values();
        }

        $currentBilling->socialTags()->sync($selectedTags->pluck('id')->all());
        $currentBilling->load('socialTags');
        $this->socialTagService->syncFamilyPrimarySocialTag($currentBilling);
        $this->syncLegacyStudentTagsForBilling($currentBilling, $selectedTags);

        return redirect()
            ->route('teacher.records.family', ['familyCode' => $familyCode])
            ->with('status', 'Family social tags updated successfully.');
    }

    public function updateStudentTags(Request $request, Student $student): RedirectResponse|JsonResponse
    {
        Gate::authorize('manageStudentRecords');

        if ($request->has('social_tag_ids') || $request->input('target_type') === 'student') {
            $validated = $request->validate([
                'target_type' => ['nullable', 'string', Rule::in(['student'])],
                'family_code' => ['required', 'string', 'max:255'],
                'social_tag_ids' => ['nullable', 'array'],
                'social_tag_ids.*' => [
                    'integer',
                    'distinct',
                    Rule::exists('social_tags', 'id')->where('is_active', true),
                ],
                'new_social_tag_name' => ['nullable', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);

            if ((string) $student->family_code !== (string) $validated['family_code']) {
                throw ValidationException::withMessages([
                    'family_code' => 'Murid ini tidak berada dalam family yang dipilih.',
                ]);
            }

            $tagIds = collect($validated['social_tag_ids'] ?? [])
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->values();
            $newTag = $this->socialTagService->findOrCreateByName((string) ($validated['new_social_tag_name'] ?? ''), $request->user()?->id);
            if ($newTag && $newTag->is_active) {
                $tagIds->push((int) $newTag->id);
            }

            $selectedTags = $this->socialTagService->syncStudentTags(
                $student,
                $tagIds->unique()->values()->all(),
                $request->user()?->id,
                filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null
            );

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Tag murid berjaya dikemaskini.',
                    'student_id' => $student->id,
                    'updated_tags' => $selectedTags->pluck('name')->values()->all(),
                ]);
            }

            return redirect()
                ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-tags-'.$student->id)
                ->with('status', 'Tag murid berjaya dikemaskini.');
        }

        $enabledTagFields = collect(array_keys($this->enabledSocialTagLabels()));

        if ($enabledTagFields->isEmpty()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'No social tags configured. Please set social tags in System Admin settings first.',
                ], 422);
            }

            return redirect()
                ->route('teacher.records.family', ['familyCode' => (string) $student->family_code])
                ->withErrors(['tags' => 'No social tags configured. Please set social tags in System Admin settings first.']);
        }

        $validated = $request->validate(
            $enabledTagFields
                ->mapWithKeys(fn (string $field): array => [$field => ['nullable', 'boolean']])
                ->all()
        );

        $updates = $enabledTagFields
            ->mapWithKeys(fn (string $field): array => [$field => array_key_exists($field, $validated)])
            ->all();

        $student->update($updates);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => 'Student social tags updated successfully.',
                'student_id' => $student->id,
                'updated_tags' => $updates,
            ]);
        }

        return redirect()
            ->route('teacher.records.family', ['familyCode' => (string) $student->family_code])
            ->with('status', 'Student social tags updated successfully.');
    }

    public function updateStudentStatus(Request $request, Student $student): RedirectResponse
    {
        Gate::authorize('manageStudentRecords');

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(array_keys(Student::statusOptions()))],
            'transfer_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $newStatus = (string) $validated['status'];
        $oldStatus = (string) ($student->status ?: Student::STATUS_ACTIVE);
        $note = trim((string) ($validated['transfer_note'] ?? ''));

        if ($oldStatus !== $newStatus || $note !== trim((string) ($student->transfer_note ?? ''))) {
            $updates = [
                'status' => $newStatus,
                'transfer_note' => $note !== '' ? $note : null,
            ];

            if ($newStatus === Student::STATUS_TRANSFERRED) {
                $updates['transferred_at'] = $student->transferred_at ?? now();
                $updates['transferred_by'] = $request->user()?->id;
            } else {
                $updates['transferred_at'] = null;
                $updates['transferred_by'] = null;
            }

            $student->update($updates);

            DB::table('student_status_audits')->insert([
                'student_id' => $student->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'changed_by' => $request->user()?->id,
                'changed_at' => now(),
                'note' => $note !== '' ? $note : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return redirect()
            ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-status-'.$student->id)
            ->with('status', 'Student status updated successfully.');
    }

    public function updateStudentName(Request $request, Student $student): RedirectResponse
    {
        Gate::authorize('manageStudentIdentity');

        if (! StudentNameChange::tableIsAvailable()) {
            return redirect()
                ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-info-'.$student->id)
                ->withErrors(['full_name' => 'Jadual audit perubahan nama belum tersedia. Sila jalankan migrasi pangkalan data.']);
        }

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'min:3', 'max:255'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $oldName = $this->normalizeNameForLegacyMatch((string) $student->getRawOriginal('full_name'));
        $newName = $this->normalizeNameForLegacyMatch((string) $validated['full_name']);
        $reason = trim((string) $validated['reason']);

        if ($oldName === $newName) {
            return redirect()
                ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-info-'.$student->id)
                ->withErrors(['full_name' => 'Nama murid baharu sama seperti nama semasa.']);
        }

        DB::transaction(function () use ($student, $oldName, $newName, $reason, $request): void {
            $student->update([
                'full_name' => $newName,
            ]);

            StudentNameChange::query()->create([
                'student_id' => $student->id,
                'old_name' => $oldName,
                'new_name' => $newName,
                'reason' => $reason,
                'changed_by_user_id' => $request->user()?->id,
            ]);
        });

        return redirect()
            ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-info-'.$student->id)
            ->with('status', 'Nama murid berjaya dikemaskini.');
    }

    public function updateStudentClass(Request $request, Student $student): RedirectResponse
    {
        Gate::authorize('manageStudentRecords');

        if (! StudentClassChange::tableIsAvailable()) {
            return redirect()
                ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-class-'.$student->id)
                ->withInput([
                    'class_student_id' => $student->id,
                    'class_name' => $request->input('class_name'),
                    'reason' => $request->input('reason'),
                ])
                ->withErrors(['class_name' => 'Jadual audit pertukaran kelas belum tersedia. Sila jalankan migrasi pangkalan data.']);
        }

        $validated = $request->validate([
            'class_name' => ['required', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldClassName = $this->normalizeClassName((string) $student->getRawOriginal('class_name'));
        $newClassName = $this->normalizeClassName((string) $validated['class_name']);
        $reason = trim((string) ($validated['reason'] ?? ''));

        if ($oldClassName === $newClassName) {
            return redirect()
                ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-class-'.$student->id)
                ->withInput([
                    'class_student_id' => $student->id,
                    'class_name' => $newClassName,
                    'reason' => $reason,
                ])
                ->withErrors(['class_name' => 'Kelas baharu sama seperti kelas semasa.']);
        }

        DB::transaction(function () use ($student, $oldClassName, $newClassName, $reason, $request): void {
            $student->update([
                'class_name' => $newClassName,
            ]);

            StudentClassChange::query()->create([
                'student_id' => $student->id,
                'old_class_name' => $oldClassName !== '' ? $oldClassName : null,
                'new_class_name' => $newClassName,
                'reason' => $reason !== '' ? $reason : null,
                'changed_by_user_id' => $request->user()?->id,
            ]);
        });

        return redirect()
            ->to(route('teacher.records.family', ['familyCode' => (string) $student->family_code]).'#student-class-'.$student->id)
            ->with('status', 'Kelas murid berjaya dikemaskini dan direkodkan.');
    }

    public function exportFamilyPayments(Request $request, string $familyCode): StreamedResponse
    {
        $students = Student::query()
            ->where('family_code', $familyCode)
            ->get();

        abort_if($students->isEmpty(), 404);

        $familyBillings = FamilyBilling::query()
            ->where('family_code', $familyCode)
            ->with(['phones' => fn ($query) => $query->orderBy('id')])
            ->orderByDesc('billing_year')
            ->get();

        $paymentFilter = $this->normalizePaymentFilter((string) $request->query('payment_status', 'all'));

        $payments = FamilyPaymentTransaction::query()
            ->with(['familyBilling', 'user'])
            ->whereIn('family_billing_id', $familyBillings->pluck('id'))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (FamilyPaymentTransaction $payment): bool => $this->paymentMatchesFilter($payment, $paymentFilter))
            ->values();

        $filename = sprintf(
            'family-payments-%s-%s.csv',
            strtolower($familyCode),
            now()->format('Ymd-His')
        );

        return response()->streamDownload(function () use ($payments): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Date',
                'Order ID',
                'Bill Code',
                'Amount (RM)',
                'Sumbangan (RM)',
                'Status',
                'Return Status',
                'Payer Name',
                'Payer Email',
                'Payer Phone',
            ]);

            foreach ($payments as $payment) {
                fputcsv($handle, [
                    optional($payment->paid_at ?? $payment->created_at)->format('Y-m-d H:i:s'),
                    (string) $payment->external_order_display,
                    (string) ($payment->provider_bill_code ?? ''),
                    number_format((float) $payment->amount, 2, '.', ''),
                    number_format($this->isPaymentSuccessful($payment) ? $this->resolvePortalDonationAmount($payment) : 0, 2, '.', ''),
                    (string) $payment->status,
                    (string) ($payment->return_status ?? ''),
                    (string) ($payment->payer_name ?? ''),
                    (string) ($payment->payer_email ?? ''),
                    (string) ($payment->payer_phone ?? ''),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function configuredSocialTagLabels(): array
    {
        $settings = SiteSetting::getMany([
            'social_tag_label_b40' => 'B40',
            'social_tag_label_kwap' => 'KWAP',
            'social_tag_label_rmt' => 'RMT',
        ]);

        return [
            'is_b40' => trim((string) ($settings['social_tag_label_b40'] ?? '')),
            'is_kwap' => trim((string) ($settings['social_tag_label_kwap'] ?? '')),
            'is_rmt' => trim((string) ($settings['social_tag_label_rmt'] ?? '')),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function enabledSocialTagLabels(): array
    {
        return collect($this->configuredSocialTagLabels())
            ->filter(fn (string $label): bool => $label !== '')
            ->map(fn (string $label): string => mb_strtoupper($label))
            ->all();
    }

    private function syncLegacyStudentTagsForBilling(FamilyBilling $familyBilling, Collection $selectedTags): void
    {
        $legacyUpdates = collect($this->enabledSocialTagLabels())
            ->mapWithKeys(fn (string $label, string $field): array => [$field => false])
            ->all();

        foreach ($selectedTags as $socialTag) {
            if (! $socialTag instanceof SocialTag) {
                continue;
            }

            $legacyField = $this->socialTagService->legacyFieldForTag($socialTag);

            if ($legacyField !== null) {
                $legacyUpdates[$legacyField] = true;
            }
        }

        if ($legacyUpdates === []) {
            return;
        }

        Student::query()
            ->where('family_code', $familyBilling->family_code)
            ->where('billing_year', (int) $familyBilling->billing_year)
            ->update(array_merge($legacyUpdates, [
                'updated_at' => now(),
            ]));
    }

    private function normalizePhoneForMatch(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '60')) {
            return $digits;
        }

        if (str_starts_with($digits, '0')) {
            return '6'.$digits;
        }

        if (str_starts_with($digits, '1')) {
            return '60'.$digits;
        }

        return $digits;
    }

    private function buildPhoneMatchVariants(string $phone): Collection
    {
        $raw = trim($phone);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $normalized = $this->normalizePhoneForMatch($raw);

        $variants = collect([$raw, $digits, $normalized])
            ->filter()
            ->values();

        if ($digits !== '' && str_starts_with($digits, '60')) {
            $withoutCountry = substr($digits, 2);
            if ($withoutCountry !== '') {
                $variants->push($withoutCountry);
                $variants->push('0'.$withoutCountry);
            }
        }

        if ($digits !== '' && str_starts_with($digits, '0')) {
            $variants->push('6'.$digits);
            $variants->push('60'.substr($digits, 1));
        }

        return $variants
            ->filter()
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();
    }

    private function normalizePaymentFilter(string $filter): string
    {
        $normalized = strtolower(trim($filter));

        return in_array($normalized, ['all', 'successful', 'pending', 'cancelled'], true)
            ? $normalized
            : 'all';
    }

    private function paymentMatchesFilter(FamilyPaymentTransaction $payment, string $filter): bool
    {
        if ($filter === 'all') {
            return true;
        }

        $status = strtolower(trim((string) $payment->status));
        $returnStatus = strtolower(trim((string) ($payment->return_status ?? '')));

        if ($filter === 'successful') {
            return in_array($status, ['success', 'successful', 'paid'], true)
                || $returnStatus === 'successful';
        }

        if ($filter === 'pending') {
            return in_array($status, ['pending', 'processing'], true)
                || in_array($returnStatus, ['pending completion', 'pending'], true);
        }

        return in_array($status, ['failed', 'cancelled', 'canceled', 'superseded'], true)
            || in_array($returnStatus, ['parent cancel', 'not enough fund', 'not successful', 'cancelled'], true);
    }

    private function isPaymentSuccessful(FamilyPaymentTransaction $payment): bool
    {
        $status = strtolower(trim((string) $payment->status));
        $returnStatus = strtolower(trim((string) ($payment->return_status ?? '')));

        return in_array($status, ['success', 'successful', 'paid'], true)
            || $returnStatus === 'successful';
    }

    private function resolvePortalDonationAmount(FamilyPaymentTransaction $payment): float
    {
        $storedDonation = (float) ($payment->donation_amount ?? 0);
        if ($storedDonation > 0) {
            return round($storedDonation, 2);
        }

        return round(max(0, (float) $payment->amount - (float) ($payment->fee_amount_paid ?? 0)), 2);
    }

    private function normalizeNameForLegacyMatch(string $name): string
    {
        $value = mb_strtoupper(trim($name));
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim((string) $value);
    }

    private function normalizeClassName(string $className): string
    {
        $value = preg_replace('/\s+/', ' ', trim($className)) ?? $className;

        return trim((string) $value);
    }

    private function isPlaceholderParentName(string $name): bool
    {
        $value = trim($name);

        if ($value === '' || $value === '-') {
            return true;
        }

        return preg_match('/^parent\s+'.preg_quote(strtolower(SiteSetting::schoolCode()), '/').'-/i', $value) === 1;
    }
}
