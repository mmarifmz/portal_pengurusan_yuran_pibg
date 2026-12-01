<?php

namespace App\Http\Controllers;

use App\Models\FamilyBilling;
use App\Models\FamilyPaymentTransaction;
use App\Models\LegacyStudentPayment;
use App\Models\SchoolCalendarEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\PaymentReportingService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly PaymentReportingService $paymentReportingService
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $activeSpace = (string) $request->session()->get('active_portal_space', '');

        if ($user?->isParentOnly()) {
            $request->session()->put('active_portal_space', 'parent');

            return redirect()->route('parent.dashboard');
        }

        if ($user?->isParent() && $user->isStaff()) {
            if ($activeSpace === 'parent') {
                return redirect()->route('parent.dashboard');
            }

            if (! in_array($activeSpace, ['teacher', 'staff'], true)) {
                return view('dashboard-role-switcher', [
                    'roleCards' => $this->buildRoleCards($user),
                ]);
            }
        }

        $role = $user?->isParent() ? 'parent' : 'staff';
        $billingYear = \App\Models\SiteSetting::billingYear();

        $currentYear = \App\Models\SiteSetting::billingYear();

        $yearOptions = collect()
            ->merge(FamilyBilling::query()->distinct()->pluck('billing_year'))
            ->merge(LegacyStudentPayment::query()->distinct()->pluck('source_year'))
            ->merge([$currentYear])
            ->filter(fn ($year) => is_numeric($year))
            ->map(fn ($year) => (int) $year)
            ->filter(fn (int $year): bool => $year <= $currentYear)
            ->unique()
            ->sortDesc()
            ->values();

        if ($yearOptions->isEmpty()) {
            $yearOptions = collect([$currentYear]);
        }

        $selectedDashboardYear = (int) $request->integer('dashboard_year', (int) $yearOptions->first());
        if (! $yearOptions->contains($selectedDashboardYear)) {
            $selectedDashboardYear = (int) $yearOptions->first();
        }
        $activeFamilyCodes = Student::activeFamilyCodesForYear($selectedDashboardYear);
        $selectedClassYearFilter = trim((string) $request->query('class_tahun', 'all'));
        $selectedWeekKey = trim((string) $request->query('week_key', ''));

        $familyBillingsQuery = FamilyBilling::with('students')
            ->where('billing_year', $selectedDashboardYear);

        if ($activeFamilyCodes->isEmpty()) {
            $familyBillingsQuery->whereRaw('1 = 0');
        } else {
            $familyBillingsQuery->whereIn('family_code', $activeFamilyCodes->all());
        }

        $familyBillings = $familyBillingsQuery
            ->orderBy('family_code')
            ->get();

        $students = Student::query()
            ->active()
            ->where('billing_year', $selectedDashboardYear)
            ->orderBy('family_code')
            ->orderBy('class_name')
            ->orderBy('full_name')
            ->get();

        $legacyPayments = LegacyStudentPayment::query()
            ->where('source_year', $selectedDashboardYear)
            ->where('payment_status', 'paid')
            ->get();

        $useLegacyKpiSource = $familyBillings->isEmpty() && $legacyPayments->isNotEmpty();
        $legacyPaymentTransactions = collect();
        $selectedYearTransactions = collect();
        if ($legacyPayments->isNotEmpty()) {
            $legacyPaymentTransactions = $legacyPayments
                ->groupBy(function (LegacyStudentPayment $payment): string {
                    $reference = trim((string) $payment->payment_reference);
                    if ($reference !== '') {
                        return $reference;
                    }

                    return sprintf(
                        'FAM:%s|PAID:%s|PAIDAMT:%0.2f',
                        (string) $payment->family_code,
                        optional($payment->paid_at)->format('Y-m-d H:i:s') ?? '-',
                        (float) $payment->amount_paid
                    );
                })
                ->map(function ($group) {
                    /** @var Collection<int, LegacyStudentPayment> $group */
                    $first = $group->first();
                    $className = (string) ($group->pluck('class_name')
                        ->filter()
                        ->countBy()
                        ->sortDesc()
                        ->keys()
                        ->first() ?? ($first?->class_name ?: 'Unassigned'));

                    return [
                        'paid_at' => $group->pluck('paid_at')->filter()->sort()->first() ?? $first?->paid_at,
                        'amount_paid' => (float) $group->max('amount_paid'),
                        'amount_due' => (float) $group->max('amount_due'),
                        'donation_amount' => (float) $group->max('donation_amount'),
                        'family_code' => (string) ($first?->family_code ?? ''),
                        'class_name' => $className !== '' ? $className : 'Unassigned',
                    ];
                })
                ->values();
        }
        if (! $useLegacyKpiSource) {
            $selectedYearTransactions = FamilyPaymentTransaction::query()
                ->with('familyBilling:id,family_code')
                ->where('status', 'success')
                ->whereYear('paid_at', $selectedDashboardYear)
                ->whereNotNull('paid_at')
                ->get();
        }

        $yuranThreshold = 100.0;

        $dominantClassByFamily = $students
            ->filter(fn (Student $student): bool => filled($student->family_code))
            ->groupBy(fn (Student $student) => (string) $student->family_code)
            ->map(function ($familyStudents): string {
                /** @var Collection<int, Student> $familyStudents */
                return (string) ($familyStudents
                    ->pluck('class_name')
                    ->map(fn ($className) => trim((string) $className))
                    ->filter()
                    ->countBy()
                    ->sortDesc()
                    ->keys()
                    ->first() ?? 'Unassigned');
            });

        // Aggregate paid portal transactions per family, then cap yuran at each recorded family bill.
        // This prevents yuran overcount when the same family pays in multiple transactions.
        $portalFamilyTransactionTotals = collect();
        if (! $useLegacyKpiSource) {
            $portalFamilyTransactionTotals = $selectedYearTransactions
                ->values()
                ->map(function (FamilyPaymentTransaction $transaction, int $index) use ($dominantClassByFamily): array {
                    $familyCode = (string) ($transaction->familyBilling?->family_code ?? '');
                    $className = (string) ($dominantClassByFamily->get($familyCode, 'Unassigned') ?: 'Unassigned');

                    return [
                        'family_key' => $familyCode !== '' ? $familyCode : 'tx-'.$index,
                        'family_code' => $familyCode,
                        'class_name' => $className,
                        'amount' => (float) $transaction->amount,
                    ];
                })
                ->groupBy('family_key')
                ->map(function ($group): array {
                    $first = $group->first();

                    return [
                        'family_code' => (string) ($first['family_code'] ?? ''),
                        'class_name' => (string) ($first['class_name'] ?? 'Unassigned'),
                        'amount' => (float) $group->sum('amount'),
                    ];
                })
                ->values()
                ->map(function (array $row) use ($yuranThreshold): array {
                    $amount = (float) ($row['amount'] ?? 0);
                    $yuran = min($amount, $yuranThreshold);
                    $sumbangan = max(0, $amount - $yuranThreshold);

                    return [
                        'family_code' => (string) ($row['family_code'] ?? ''),
                        'class_name' => (string) ($row['class_name'] ?? 'Unassigned'),
                        'amount' => $amount,
                        'yuran' => $yuran,
                        'sumbangan' => $sumbangan,
                    ];
                });
        }

        $totalStudents = $students->count();
        $dashboardStats = $this->paymentReportingService->dashboardStats($selectedDashboardYear);
        $previousPayerCohort = $this->paymentReportingService->previousYearPayerCohort($currentYear);
        $collectionWindowComparison = $this->paymentReportingService->collectionWindowComparison($currentYear);
        $totalFamilies = (int) ($dashboardStats['total_families'] ?? $familyBillings->count());
        $familiesPaid = (int) ($dashboardStats['fully_paid_families'] ?? 0);
        $familiesPartial = (int) ($dashboardStats['partial_paid_families'] ?? 0);
        $familiesUnpaid = (int) ($dashboardStats['unpaid_families'] ?? 0);
        $tuitionCollected = $useLegacyKpiSource
            ? (float) $legacyPaymentTransactions->sum(fn (array $payment): float => min((float) ($payment['amount_paid'] ?? 0), $yuranThreshold))
            : (float) ($dashboardStats['total_yuran_collected'] ?? 0);
        $donationCollected = $useLegacyKpiSource
            ? (float) $legacyPaymentTransactions->sum(fn (array $payment): float => max(0, (float) ($payment['amount_paid'] ?? 0) - $yuranThreshold))
            : (float) ($dashboardStats['total_sumbangan_tambahan_collected'] ?? 0);
        $totalCollected = $tuitionCollected + $donationCollected;
        $totalBilled = $useLegacyKpiSource
            ? (float) $legacyPaymentTransactions->sum('amount_due')
            : (float) $familyBillings->sum('fee_amount');
        $totalOutstanding = $useLegacyKpiSource
            ? max(0, $totalBilled - $tuitionCollected)
            : (float) ($dashboardStats['total_outstanding_balance'] ?? 0);

        if ($useLegacyKpiSource) {
            $totalFamilies = (int) $legacyPaymentTransactions->pluck('family_code')->filter()->unique()->count();
            $totalStudents = (int) $legacyPayments->pluck('student_name')->filter()->unique()->count();
            $familiesPaid = (int) $legacyPaymentTransactions
                ->groupBy(fn (array $payment): string => (string) ($payment['family_code'] ?? ''))
                ->filter(fn ($group, string $familyCode): bool => $familyCode !== '')
                ->map(fn ($group): float => (float) $group->sum('amount_paid'))
                ->filter(fn (float $paid): bool => $paid >= $yuranThreshold)
                ->count();
        }

        $paymentCompletion = $totalFamilies > 0 ? (int) round(($familiesPaid / $totalFamilies) * 100) : 0;

        if ($useLegacyKpiSource) {
            $classCollection = $legacyPaymentTransactions
                ->groupBy(fn (array $payment) => (string) ($payment['class_name'] ?? 'Unassigned'))
                ->map(function ($group, string $className) use ($yuranThreshold) {
                    $yuran = (float) $group->sum(fn (array $payment): float => min((float) ($payment['amount_paid'] ?? 0), $yuranThreshold));
                    $sumbangan = (float) $group->sum(fn (array $payment): float => max(0, (float) ($payment['amount_paid'] ?? 0) - $yuranThreshold));

                    return [
                        'class_name' => $className,
                        'yuran' => round($yuran, 2),
                        'sumbangan' => round($sumbangan, 2),
                        'collected' => round($yuran + $sumbangan, 2),
                    ];
                })
                ->sortByDesc('collected')
                ->values();
        } else {
            $classCollection = $this->paymentReportingService->classLeaderboard($selectedDashboardYear)
                ->map(fn (array $row): array => [
                    'class_name' => (string) $row['class_name'],
                    'yuran' => round((float) ($row['yuran_collected'] ?? 0), 2),
                    'sumbangan' => round((float) ($row['sumbangan_tambahan_collected'] ?? 0), 2),
                    'collected' => round((float) ($row['jumlah_kutipan'] ?? 0), 2),
                ])
                ->values();
        }

        $weeklyTransactionRows = $useLegacyKpiSource
            ? $legacyPaymentTransactions
                ->filter(fn (array $payment): bool => ($payment['paid_at'] ?? null) !== null)
                ->map(function (array $payment): array {
                    $paidAt = Carbon::parse((string) $payment['paid_at'])->timezone(config('app.timezone', 'Asia/Kuala_Lumpur'));

                    return [
                        'paid_at' => $paidAt,
                        'class_name' => (string) ($payment['class_name'] ?? 'Unassigned'),
                        'collected' => (float) ($payment['amount_paid'] ?? 0),
                    ];
                })
                ->values()
            : $selectedYearTransactions
                ->map(function (FamilyPaymentTransaction $transaction) use ($dominantClassByFamily): array {
                    $familyCode = (string) ($transaction->familyBilling?->family_code ?? '');
                    $className = (string) ($dominantClassByFamily->get($familyCode, 'Unassigned') ?: 'Unassigned');
                    $paidAt = $transaction->paid_at
                        ? Carbon::parse((string) $transaction->paid_at)->timezone(config('app.timezone', 'Asia/Kuala_Lumpur'))
                        : null;

                    return [
                        'paid_at' => $paidAt,
                        'class_name' => $className,
                        'collected' => (float) $transaction->amount,
                    ];
                })
                ->filter(fn (array $row): bool => $row['paid_at'] !== null)
                ->values();

        $weeklyRowsByWeek = $weeklyTransactionRows
            ->groupBy(fn (array $row): string => $row['paid_at']->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d'));

        $weekOptions = $weeklyRowsByWeek
            ->map(function ($rows, string $weekStart): array {
                $start = Carbon::parse($weekStart)->startOfWeek(Carbon::MONDAY);
                $end = $start->copy()->endOfWeek(Carbon::SUNDAY);

                return [
                    'key' => $weekStart,
                    'label' => sprintf(
                        'Minggu %d (%s - %s)',
                        (int) $start->isoWeek(),
                        $start->format('d M'),
                        $end->format('d M Y')
                    ),
                    'total' => round((float) collect($rows)->sum('collected'), 2),
                ];
            })
            ->sortByDesc('key')
            ->values();

        if ($selectedWeekKey === '' || ! $weeklyRowsByWeek->has($selectedWeekKey)) {
            $selectedWeekKey = (string) ($weekOptions->first()['key'] ?? '');
        }

        $selectedWeekRows = $selectedWeekKey !== ''
            ? collect($weeklyRowsByWeek->get($selectedWeekKey, collect()))
            : collect();

        $selectedWeekMeta = $weekOptions->firstWhere('key', $selectedWeekKey);
        $selectedWeekLabel = (string) ($selectedWeekMeta['label'] ?? 'Tiada data minggu');
        $selectedWeekTotalCollection = (float) ($selectedWeekMeta['total'] ?? 0);

        $weeklyClassTotals = $selectedWeekRows
            ->groupBy(fn (array $row): string => (string) ($row['class_name'] ?? 'Unassigned'))
            ->map(function ($rows, string $className): array {
                return [
                    'class_name' => $className,
                    'class_year' => $this->extractClassYear($className),
                    'collected' => round((float) collect($rows)->sum('collected'), 2),
                ];
            })
            ->values();

        $tahap1TopClasses = $weeklyClassTotals
            ->filter(fn (array $row): bool => ($row['class_year'] ?? null) !== null && (int) $row['class_year'] >= 1 && (int) $row['class_year'] <= 3)
            ->sortByDesc('collected')
            ->take(3)
            ->values();

        $tahap2TopClasses = $weeklyClassTotals
            ->filter(fn (array $row): bool => ($row['class_year'] ?? null) !== null && (int) $row['class_year'] >= 4 && (int) $row['class_year'] <= 6)
            ->sortByDesc('collected')
            ->take(3)
            ->values();

        $classYearOptions = collect(range(1, 6));
        $isValidClassYearFilter = $selectedClassYearFilter === 'all'
            || $classYearOptions->map(fn (int $year) => (string) $year)->contains($selectedClassYearFilter);
        if (! $isValidClassYearFilter) {
            $selectedClassYearFilter = 'all';
        }

        $filteredClassCollection = $classCollection
            ->filter(function (array $row) use ($selectedClassYearFilter): bool {
                if ($selectedClassYearFilter === 'all') {
                    return true;
                }

                $classYear = $this->extractClassYear((string) ($row['class_name'] ?? ''));

                return $classYear !== null && (string) $classYear === $selectedClassYearFilter;
            })
            ->sortBy([
                ['collected', 'desc'],
                ['class_name', 'asc'],
            ])
            ->values();

        $classChartLabels = $filteredClassCollection->pluck('class_name')->map(fn ($label) => (string) $label)->toArray();
        $classChartCollected = $filteredClassCollection->pluck('collected')->toArray();
        $classChartYuran = $filteredClassCollection->pluck('yuran')->toArray();
        $classChartSumbangan = $filteredClassCollection->pluck('sumbangan')->toArray();

        if ($useLegacyKpiSource) {
            $dailyPaidRows = $legacyPaymentTransactions
                ->filter(fn (array $payment) => ($payment['paid_at'] ?? null) !== null)
                ->map(function (array $payment): array {
                    $paidAt = Carbon::parse((string) $payment['paid_at'])->timezone(config('app.timezone', 'Asia/Kuala_Lumpur'));

                    return [
                        'paid_at' => $paidAt,
                        'amount' => (float) ($payment['amount_paid'] ?? 0),
                    ];
                })
                ->values();

            $firstPaidAt = $dailyPaidRows
                ->pluck('paid_at')
                ->filter()
                ->sort()
                ->first();

            $dailyPaid = $dailyPaidRows
                ->groupBy(fn (array $row) => $row['paid_at']->format('Y-m-d'))
                ->map(fn ($group) => (float) collect($group)->sum('amount'));

            $calendarPaidCountByDate = $legacyPaymentTransactions
                ->filter(fn (array $payment) => ($payment['paid_at'] ?? null) !== null)
                ->groupBy(fn (array $payment) => $payment['paid_at']->format('Y-m-d'))
                ->map(fn ($group) => $group->count())
                ->toArray();
        } else {
            $dailyPaidRows = $selectedYearTransactions
                ->map(function (FamilyPaymentTransaction $transaction): array {
                    $paidAt = $transaction->paid_at
                        ? Carbon::parse((string) $transaction->paid_at)->timezone(config('app.timezone', 'Asia/Kuala_Lumpur'))
                        : null;

                    return [
                        'paid_at' => $paidAt,
                        'amount' => (float) $transaction->amount,
                    ];
                })
                ->filter(fn (array $row): bool => $row['paid_at'] !== null)
                ->values();

            $firstPaidAt = $dailyPaidRows
                ->pluck('paid_at')
                ->filter()
                ->sort()
                ->first();

            $dailyPaid = $dailyPaidRows
                ->groupBy(fn (array $row) => $row['paid_at']->format('Y-m-d'))
                ->map(fn ($group) => (float) collect($group)->sum('amount'));

            $calendarPaidCountByDate = $selectedYearTransactions
                ->groupBy(fn (FamilyPaymentTransaction $transaction) => $transaction->paid_at->format('Y-m-d'))
                ->map(fn ($group) => $group->count())
                ->toArray();
        }

        if ($firstPaidAt instanceof Carbon) {
            $trendStart = $firstPaidAt->copy()->startOfDay();
            $trendEnd = $trendStart->copy()->addMonthsNoOverflow(4)->endOfDay();
            $yearEnd = Carbon::create($selectedDashboardYear, 12, 31)->endOfDay();
            if ($trendEnd->gt($yearEnd)) {
                $trendEnd = $yearEnd;
            }
        } else {
            $trendStart = Carbon::create($selectedDashboardYear, 1, 1)->startOfDay();
            $trendEnd = Carbon::create($selectedDashboardYear, 4, 30)->endOfDay();
        }

        $dailyTrendDates = collect();
        for ($cursor = $trendStart->copy(); $cursor->lte($trendEnd); $cursor->addDay()) {
            $dailyTrendDates->push($cursor->copy());
        }

        $dailyTrendLabels = $dailyTrendDates
            ->map(fn (Carbon $date): string => $date->format('d M'))
            ->toArray();
        $dailyTrendValues = $dailyTrendDates
            ->map(fn (Carbon $date): float => round((float) $dailyPaid->get($date->toDateString(), 0), 2))
            ->values()
            ->toArray();

        $dailyTickerRows = $dailyTrendDates
            ->map(function (Carbon $date) use ($dailyPaid): array {
                $value = round((float) $dailyPaid->get($date->toDateString(), 0), 2);

                return [
                    'date' => $date->format('d M Y'),
                    'amount' => $value,
                ];
            })
            ->filter(fn (array $row): bool => $row['amount'] > 0)
            ->values()
            ->take(-60)
            ->values()
            ->toArray();
        $dailyTrendRangeLabel = $trendStart->format('d M Y').' - '.$trendEnd->format('d M Y');

        $familyBillingsAllYears = FamilyBilling::query()
            ->with('students')
            ->where('billing_year', '<=', $currentYear)
            ->orderByDesc('billing_year')
            ->get();

        $familyStatusByYearClass = [];
        foreach ($familyBillingsAllYears as $billing) {
            $yearKey = (string) $billing->billing_year;
            $isPaid = (float) $billing->outstanding_amount <= 0;
            $statusKey = $isPaid ? 'paid' : 'unpaid';

            $familyClasses = $billing->students
                ->pluck('class_name')
                ->filter()
                ->unique()
                ->values();

            if ($familyClasses->isEmpty()) {
                $familyClasses = collect(['Unassigned']);
            }

            if (! isset($familyStatusByYearClass[$yearKey]['All'])) {
                $familyStatusByYearClass[$yearKey]['All'] = ['paid' => 0, 'unpaid' => 0];
            }
            $familyStatusByYearClass[$yearKey]['All'][$statusKey]++;

            foreach ($familyClasses as $className) {
                $classKey = (string) $className;
                if (! isset($familyStatusByYearClass[$yearKey][$classKey])) {
                    $familyStatusByYearClass[$yearKey][$classKey] = ['paid' => 0, 'unpaid' => 0];
                }
                $familyStatusByYearClass[$yearKey][$classKey][$statusKey]++;
            }
        }

        $statusFilterYears = collect($familyBillingsAllYears->pluck('billing_year'))
            ->map(fn ($year) => (string) $year)
            ->unique()
            ->sortDesc()
            ->values()
            ->toArray();

        if (empty($statusFilterYears)) {
            $statusFilterYears = [(string) $billingYear];
        }

        $legacyStatusByClassByYear = [];
        $legacyStatusYears = $legacyPayments
            ->pluck('source_year')
            ->filter(fn ($year): bool => is_numeric($year) && (int) $year <= $currentYear)
            ->map(fn ($year) => (string) $year)
            ->unique()
            ->values()
            ->toArray();

        foreach ($legacyStatusYears as $legacyYear) {
            $rows = LegacyStudentPayment::query()
                ->where('source_year', (int) $legacyYear)
                ->where('payment_status', 'paid')
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $allFamilies = $rows->pluck('family_code')->filter()->unique()->count();
            $legacyStatusByClassByYear[$legacyYear]['All'] = ['paid' => (int) $allFamilies, 'unpaid' => 0];

            $rowsByClass = $rows->groupBy(fn (LegacyStudentPayment $row) => (string) ($row->class_name ?: 'Unassigned'));
            foreach ($rowsByClass as $className => $classRows) {
                $legacyStatusByClassByYear[$legacyYear][$className] = [
                    'paid' => (int) $classRows->pluck('family_code')->filter()->unique()->count(),
                    'unpaid' => 0,
                ];
            }
        }

        foreach ($legacyStatusByClassByYear as $yearKey => $legacyClassStatus) {
            if (! isset($familyStatusByYearClass[$yearKey])) {
                $familyStatusByYearClass[$yearKey] = $legacyClassStatus;
            }
        }

        $statusFilterClasses = Student::query()
            ->whereNotNull('class_name')
            ->where('class_name', '!=', '')
            ->pluck('class_name')
            ->merge(
                LegacyStudentPayment::query()
                    ->whereNotNull('class_name')
                    ->where('class_name', '!=', '')
                    ->pluck('class_name')
            )
            ->map(fn ($class) => (string) $class)
            ->unique()
            ->sort()
            ->values()
            ->prepend('All')
            ->toArray();

        $defaultStatusFilterYear = in_array((string) $billingYear, $statusFilterYears, true)
            ? (string) $billingYear
            : $statusFilterYears[0];

        $selectedStatusFilterYear = (string) $selectedDashboardYear;
        if (! in_array($selectedStatusFilterYear, $statusFilterYears, true)) {
            $statusFilterYears[] = $selectedStatusFilterYear;
            rsort($statusFilterYears);
        }

        $transactionsForParent = $this->parentTransactions($user);
        $transactionsByYear = $transactionsForParent
            ->filter(fn (FamilyPaymentTransaction $transaction) => $transaction->status === 'success')
            ->groupBy(fn (FamilyPaymentTransaction $transaction) => $transaction->paid_at?->year ?? now()->year);

        $calendarEvents = SchoolCalendarEvent::query()
            ->orderBy('start_date')
            ->orderBy('sort_order')
            ->get();

        $recentPaymentToasts = $role === 'parent'
            ? $this->buildRecentPaymentToasts()
            : collect();

        return view('dashboard', [
            'role' => $role,
            'dashboardYearOptions' => $yearOptions->toArray(),
            'selectedDashboardYear' => $selectedDashboardYear,
            'useLegacyKpiSource' => $useLegacyKpiSource,
            'totalFamilies' => $totalFamilies,
            'familiesPaid' => $familiesPaid,
            'familiesPartial' => $familiesPartial,
            'familiesUnpaid' => $familiesUnpaid,
            'previousPayerCohort' => $previousPayerCohort,
            'collectionWindowComparison' => $collectionWindowComparison,
            'totalStudents' => $totalStudents,
            'tuitionCollected' => $tuitionCollected,
            'donationCollected' => $donationCollected,
            'totalCollected' => $totalCollected,
            'totalOutstanding' => $totalOutstanding,
            'totalBilled' => $totalBilled,
            'paymentCompletion' => $paymentCompletion,
            'classChartLabels' => $classChartLabels,
            'classChartCollected' => $classChartCollected,
            'classChartYuran' => $classChartYuran,
            'classChartSumbangan' => $classChartSumbangan,
            'classYearOptions' => $classYearOptions->toArray(),
            'selectedClassYearFilter' => $selectedClassYearFilter,
            'weekOptions' => $weekOptions,
            'selectedWeekKey' => $selectedWeekKey,
            'selectedWeekLabel' => $selectedWeekLabel,
            'selectedWeekTotalCollection' => $selectedWeekTotalCollection,
            'tahap1TopClasses' => $tahap1TopClasses,
            'tahap2TopClasses' => $tahap2TopClasses,
            'dailyTrendLabels' => $dailyTrendLabels,
            'dailyTrendValues' => $dailyTrendValues,
            'dailyTickerRows' => $dailyTickerRows,
            'dailyTrendRangeLabel' => $dailyTrendRangeLabel,
            'calendarPaidCountByDate' => $calendarPaidCountByDate,
            'familyStatusByYearClass' => $familyStatusByYearClass,
            'statusFilterYears' => $statusFilterYears,
            'statusFilterClasses' => $statusFilterClasses,
            'defaultStatusFilterYear' => $defaultStatusFilterYear,
            'selectedStatusFilterYear' => $selectedStatusFilterYear,
            'transactions' => $transactionsForParent,
            'transactionsByYear' => $transactionsByYear,
            'calendarEvents' => $calendarEvents,
            'recentPaymentToasts' => $recentPaymentToasts,
        ]);
    }

    public function submitParentMessage(Request $request): RedirectResponse
    {
        $request->validate([
            'message' => ['required', 'string', 'max:1000'],
        ]);

        $treasuryPhone = $this->normalizeWaPhone((string) config('services.treasury_whatsapp_phone', ''));

        if ($treasuryPhone === '') {
            return back()->with('error', 'Nombor WhatsApp bendahari belum dikonfigurasi.');
        }

        $user = $request->user();
        $entry = sprintf(
            '[%s] %s (%s): %s\\n',
            now()->format('Y-m-d H:i:s'),
            $user?->name ?? 'Guest',
            $user?->email ?? 'anonymous',
            $request->input('message')
        );

        File::append(storage_path('logs/parent_messages.log'), $entry);

        $portalUrl = route('home');

        $waText = 'Assalamualaikum Bendahari PIBG,

'
            .$request->input('message')
            .'

Daripada:
'
            .($user?->name ?? 'Guest')
            .' ('.($user?->email ?? 'anonymous').')'
            .'

Portal Sumbangan:
'
            .$portalUrl;

        return redirect()->away('https://wa.me/'.$treasuryPhone.'?text='.rawurlencode($waText));
    }

    private function parentTransactions($user)
    {
        $query = FamilyPaymentTransaction::query()->with('familyBilling')->latest('paid_at');

        if ($user) {
            $query->where(function ($builder) use ($user) {
                $builder->where('user_id', $user->id);

                if ($user->phone) {
                    $builder->orWhere('payer_phone', $user->phone);
                }

                if ($user->email) {
                    $builder->orWhere('payer_email', $user->email);
                }
            });
        }

        $transactions = $query->limit(5)->get();

        if ($transactions->isEmpty()) {
            $transactions = FamilyPaymentTransaction::query()
                ->with('familyBilling')
                ->latest('paid_at')
                ->limit(5)
                ->get();
        }

        return $transactions;
    }

    private function normalizeWaPhone(string $phone): string
    {
        $digits = preg_replace('/\\D+/', '', $phone) ?? '';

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

    private function buildRecentPaymentToasts()
    {
        $recentTransactions = FamilyPaymentTransaction::query()
            ->with('familyBilling:id,family_code,billing_year')
            ->where('status', 'success')
            ->whereNotNull('paid_at')
            ->orderByDesc('paid_at')
            ->limit(20)
            ->get();

        $familyCodes = $recentTransactions
            ->pluck('familyBilling.family_code')
            ->filter()
            ->unique()
            ->values();

        $dominantClassByFamily = Student::query()
            ->active()
            ->whereIn('family_code', $familyCodes)
            ->select(['family_code', 'class_name'])
            ->get()
            ->groupBy('family_code')
            ->map(function ($familyStudents): string {
                return (string) ($familyStudents
                    ->pluck('class_name')
                    ->map(fn ($className) => trim((string) $className))
                    ->filter()
                    ->countBy()
                    ->sortDesc()
                    ->keys()
                    ->first() ?? 'Unknown Class');
            });

        return $recentTransactions
            ->map(function (FamilyPaymentTransaction $transaction) use ($dominantClassByFamily): ?string {
                $familyCode = (string) ($transaction->familyBilling?->family_code ?? '');
                if ($familyCode === '') {
                    return null;
                }

                $className = (string) ($dominantClassByFamily->get($familyCode) ?: 'Unknown Class');
                $donation = (float) ($transaction->donation_amount ?? 0);

                if ($donation <= 0) {
                    $donation = max(0, (float) $transaction->amount - (float) ($transaction->fee_amount_paid ?? 0));
                }

                if ($donation > 0) {
                    return "Parent in {$className} just paid Sumbangan PIBG + Sumbangan Tambahan";
                }

                return "Parent in {$className} just paid Sumbangan PIBG";
            })
            ->filter()
            ->unique()
            ->take(10)
            ->values();
    }

    private function extractClassYear(string $className): ?int
    {
        if (preg_match('/^\s*(\d{1,2})\b/', $className, $matches) !== 1) {
            return null;
        }

        $year = (int) ($matches[1] ?? 0);

        return $year > 0 ? $year : null;
    }

    /**
     * @return array<int, array{title:string,description:string,url:string}>
     */
    private function buildRoleCards(User $user): array
    {
        $cards = [];

        if ($user->hasRole('parent')) {
            $cards[] = [
                'title' => 'Parent Portal',
                'description' => 'Lihat anak, resit, dan status bayaran keluarga anda.',
                'space' => 'parent',
                'url' => route('parent.dashboard'),
            ];
        }

        if ($user->hasAnyRole(['teacher', 'super_teacher', 'system_admin', 'admin', 'super_admin', 'pta'])) {
            $cards[] = [
                'title' => $user->hasAnyRole(['teacher', 'super_teacher']) ? 'Teacher Space' : 'Staff Space',
                'description' => 'Buka paparan guru/staf untuk semakan kutipan dan tindakan kelas.',
                'space' => 'teacher',
                'url' => route($user->hasAnyRole(['teacher', 'super_teacher']) ? 'teacher.dashboard' : 'dashboard'),
            ];
        }

        return $cards;
    }
}
