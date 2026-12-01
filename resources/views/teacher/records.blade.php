<x-layouts::app :title="__('Student & Family Records')">
    @php
        $baseQuery = [
            'record_filter' => $recordFilter ?: null,
            'social_tag' => $selectedSocialTag ?: null,
            'student_social_tag' => $selectedStudentSocialTag ?: null,
            'class_name' => $selectedClass ?: null,
            'family_code' => $familyCodeQuery ?: null,
            'student_name' => $studentNameQuery ?: null,
            'student_status' => $studentStatusFilter !== \App\Models\Student::STATUS_ACTIVE ? $studentStatusFilter : null,
            'include_transferred' => $includeTransferred ? 1 : null,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
        ];
        $allRecordsUrl = route('teacher.records', array_filter([
            'student_status' => $studentStatusFilter !== \App\Models\Student::STATUS_ACTIVE ? $studentStatusFilter : null,
            'include_transferred' => $includeTransferred ? 1 : null,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
        ]));
        $duplicateRecordsUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'duplicates',
        ])));
        $paidThisYearUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'paid-this-year',
        ])));
        $registeredParentUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'registered-parent',
        ])));
        $registeredParentProfileUnpaidUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'registered-parent-profile-unpaid',
        ])));
        $paidIncompleteParentUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'paid-incomplete-parent',
        ])));
        $paidLastYearUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'record_filter' => 'paid-last-year',
        ])));
        $paidLastYearLabel = 'Paid last year ('.$lastYear.')';
        $nextNameSortDir = $sortBy === 'name' && $sortDir === 'asc' ? 'desc' : 'asc';
        $nextClassSortDir = $sortBy === 'class' && $sortDir === 'asc' ? 'desc' : 'asc';
        $nameSortUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'sort_by' => 'name',
            'sort_dir' => $nextNameSortDir,
        ])));
        $classSortUrl = route('teacher.records', array_filter(array_merge($baseQuery, [
            'sort_by' => 'class',
            'sort_dir' => $nextClassSortDir,
        ])));
        $filteredFamiliesCount = $students
            ->pluck('family_code')
            ->filter()
            ->unique()
            ->count();
    @endphp

    <div class="space-y-8">
        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                {{ session('status') }}
            </div>
        @endif

        <div class="flex flex-col gap-1">
            <h1 class="text-2xl font-bold text-gray-900">Student &amp; Family Lists {{ $billingYear }}</h1>
            <p class="text-sm text-gray-500">A combined view of every student record and the families currently tracked for {{ $billingYear }}.</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-zinc-500">Total Students</p>
                <p class="mt-2 text-3xl font-semibold">{{ number_format($studentCount) }}</p>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-zinc-500">Total Families</p>
                <p class="mt-2 text-3xl font-semibold">{{ number_format($familiesCount) }}</p>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-zinc-500">Billed (RM)</p>
                <p class="mt-2 text-3xl font-semibold">{{ number_format($totalBilled, 2) }}</p>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-zinc-500">Collected (RM)</p>
                <p class="mt-2 text-3xl font-semibold text-emerald-600">{{ number_format($totalCollected, 2) }}</p>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-zinc-500">Outstanding (RM)</p>
                <p class="mt-2 text-3xl font-semibold text-rose-600">{{ number_format($totalOutstanding, 2) }}</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4 shadow-sm">
            <p class="text-sm text-zinc-600">Billing year: <span class="font-semibold">{{ $billingYear }}</span> | Paid families: <span class="font-semibold">{{ $familiesPaid }}</span> | Duplicate candidates: <span class="font-semibold">{{ number_format($duplicateCount) }}</span></p>
            <div class="flex flex-wrap items-center gap-2">
                @can('manageStudentRecords')
                    <form method="POST" action="{{ route('teacher.records.parent-profile-sync') }}">
                        @csrf
                        <button type="submit" class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-2 text-sm font-semibold text-emerald-800 transition hover:bg-emerald-100">
                            Sync Parent Profile From Payments
                        </button>
                    </form>
                @endcan

                @can('manageBilling')
                    <form method="POST" action="{{ route('billing.setup.current-year') }}">
                        @csrf
                        <input type="hidden" name="billing_year" value="{{ $billingYear }}">
                        <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-zinc-700">
                            Setup/Sync Family Billing
                        </button>
                    </form>
                @endcan
            </div>
        </div>

        <section class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-900">Full Student Directory</h2>
                    <p class="text-sm text-gray-700">Default sort: latest paid sumbangan timestamp (newest first).</p>
                </div>
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-700">
                    {{ number_format($students->count()) }} students
                    @if ($filteredFamiliesCount > 0)
                        | {{ number_format($filteredFamiliesCount) }} families
                    @endif
                </span>
            </div>

            <div class="space-y-3 rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm">
                <form method="GET" action="{{ route('teacher.records') }}" class="grid gap-3 md:grid-cols-3">
                    @if ($recordFilter !== '')
                        <input type="hidden" name="record_filter" value="{{ $recordFilter }}">
                    @endif
                    @if ($selectedSocialTag !== '')
                        <input type="hidden" name="social_tag" value="{{ $selectedSocialTag }}">
                    @endif
                    @if ($selectedStudentSocialTag !== '')
                        <input type="hidden" name="student_social_tag" value="{{ $selectedStudentSocialTag }}">
                    @endif
                    <input type="hidden" name="sort_by" value="{{ $sortBy }}">
                    <input type="hidden" name="sort_dir" value="{{ $sortDir }}">

                    <label class="text-xs font-semibold text-zinc-600">
                        Search family code
                        <input
                            type="search"
                            name="family_code"
                            value="{{ $familyCodeQuery }}"
                            placeholder="Contoh: {{ \App\Models\SiteSetting::schoolCode() }}-0001"
                            class="mt-1 w-full rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-800 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
                        />
                    </label>

                    <label class="text-xs font-semibold text-zinc-600">
                        Search student full name
                        <input
                            type="search"
                            name="student_name"
                            value="{{ $studentNameQuery }}"
                            placeholder="Contoh: NUR AISHA"
                            class="mt-1 w-full rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-800 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
                        />
                        @if ($studentNameTooShort)
                            <span class="mt-1 block text-[11px] font-medium text-amber-700">Masukkan sekurang-kurangnya 3 aksara untuk carian nama.</span>
                        @else
                            <span class="mt-1 block text-[11px] font-medium text-zinc-500">Minimum 3 aksara untuk carian nama.</span>
                        @endif
                    </label>

                    <label class="text-xs font-semibold text-zinc-600">
                        Class filter
                        <input
                            type="text"
                            name="class_name"
                            value="{{ $selectedClass }}"
                            list="class-options"
                            placeholder="Type class keyword, contoh: 3 ANG"
                            class="mt-1 w-full rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-800 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
                        />
                        <datalist id="class-options">
                            @foreach ($availableClasses as $className)
                                <option value="{{ $className }}"></option>
                            @endforeach
                        </datalist>
                        <span class="mt-1 block text-[11px] font-medium text-zinc-500">Taip beberapa huruf untuk tapis pilihan kelas dalam dropdown.</span>
                    </label>

                    <label class="text-xs font-semibold text-zinc-600">
                        Status murid
                        <select
                            name="student_status"
                            class="mt-1 w-full rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-800 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
                        >
                            @foreach ($studentStatusOptions as $statusValue => $statusLabel)
                                <option value="{{ $statusValue }}" @selected($studentStatusFilter === $statusValue)>{{ $statusLabel }}</option>
                            @endforeach
                            <option value="all" @selected($studentStatusFilter === 'all')>Semua</option>
                        </select>
                        <span class="mt-1 block text-[11px] font-medium text-zinc-500">Status tidak aktif dikecualikan daripada statistik kutipan aktif.</span>
                    </label>

                    <label class="md:col-span-3 inline-flex items-center gap-2 rounded-xl border border-zinc-200 bg-zinc-50 px-3 py-2 text-xs font-medium text-zinc-700">
                        <input
                            type="checkbox"
                            name="include_transferred"
                            value="1"
                            @checked($includeTransferred)
                        >
                        Include transferred students
                    </label>

                    <div class="md:col-span-3 flex items-center gap-2">
                        <button type="submit" class="inline-flex items-center rounded-xl bg-zinc-900 px-4 py-2 text-xs font-semibold text-white transition hover:bg-zinc-700">
                            Search
                        </button>
                        @if ($familyCodeQuery !== '' || $studentNameQuery !== '' || $selectedClass !== '')
                            <a href="{{ route('teacher.records', array_filter([
                                'record_filter' => $recordFilter ?: null,
                                'social_tag' => $selectedSocialTag ?: null,
                                'student_social_tag' => $selectedStudentSocialTag ?: null,
                                'sort_by' => $sortBy,
                                'sort_dir' => $sortDir,
                            ])) }}" class="inline-flex items-center rounded-xl border border-zinc-300 bg-white px-4 py-2 text-xs font-semibold text-zinc-700 transition hover:bg-zinc-50">
                                Clear search
                            </a>
                        @endif
                    </div>
                </form>

                <div class="flex flex-wrap items-center gap-2">
                    <a
                        href="{{ $allRecordsUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === '' ? 'shadow-sm ring-2 ring-zinc-300' : 'border-zinc-300 bg-white text-zinc-700 hover:border-zinc-400 hover:text-zinc-900' }}"
                        @if ($recordFilter === '')
                            style="background-color:#0f766e;border-color:#0f766e;color:#ffffff;"
                        @endif
                    >
                        All records
                    </a>
                    <a
                        href="{{ $duplicateRecordsUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'duplicates' ? 'shadow-sm ring-2 ring-zinc-300' : 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100' }}"
                        @if ($recordFilter === 'duplicates')
                            style="background-color:#d97706;border-color:#b45309;color:#ffffff;"
                        @endif
                    >
                        Duplicate only
                    </a>
                    <a
                        href="{{ $paidThisYearUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'paid-this-year' ? 'border-sky-700 bg-sky-700 text-white shadow-sm ring-2 ring-sky-200' : 'border-sky-300 bg-sky-50 text-sky-800 hover:bg-sky-100' }}"
                    >
                        Paid {{ $billingYear }}
                    </a>
                    <a
                        href="{{ $paidLastYearUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'paid-last-year' ? 'border-emerald-700 bg-emerald-700 text-white shadow-sm ring-2 ring-emerald-200' : 'border-emerald-300 bg-emerald-50 text-emerald-800 hover:bg-emerald-100' }}"
                    >
                        {{ $paidLastYearLabel }}
                    </a>
                    <a
                        href="{{ $registeredParentUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'registered-parent' ? 'shadow-sm ring-2 ring-zinc-300' : 'border-zinc-300 bg-white text-zinc-700 hover:border-zinc-400 hover:bg-zinc-50' }}"
                        @if ($recordFilter === 'registered-parent')
                            style="background-color:#334155;border-color:#334155;color:#ffffff;"
                        @endif
                    >
                        Parent is registered
                    </a>
                    <a
                        href="{{ $registeredParentProfileUnpaidUrl }}"
                        class="inline-flex items-center whitespace-nowrap rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'registered-parent-profile-unpaid' ? 'shadow-sm ring-2 ring-zinc-300' : 'border-zinc-300 bg-zinc-100 text-zinc-900 hover:bg-zinc-200' }}"
                        @if ($recordFilter === 'registered-parent-profile-unpaid')
                            style="background-color:#a21caf;border-color:#86198f;color:#ffffff;"
                        @endif
                    >
                        Registered + profile + unpaid
                    </a>
                    <a
                        href="{{ $paidIncompleteParentUrl }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $recordFilter === 'paid-incomplete-parent' ? 'border-rose-700 bg-rose-600 text-white shadow-sm ring-2 ring-rose-200' : 'border-rose-300 bg-rose-50 text-rose-800 hover:bg-rose-100' }}"
                    >
                        Paid + incomplete profile
                    </a>
                    @if ($filtersActive)
                        <a
                            href="{{ $allRecordsUrl }}"
                            class="inline-flex items-center rounded-full border border-zinc-300 bg-white px-3 py-2 text-xs font-semibold text-zinc-700 transition hover:bg-zinc-50"
                        >
                            Clear filters
                        </a>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-zinc-500"><span class="sr-only">By social tag</span>Tag Keluarga</span>
                    <a
                        href="{{ route('teacher.records', array_filter(array_merge($baseQuery, [
                            'social_tag' => null,
                        ]))) }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $selectedSocialTag === '' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-zinc-300 bg-white text-zinc-700 hover:border-emerald-300 hover:text-emerald-700' }}"
                    >
                        All tags
                    </a>
                    @foreach ($socialTagLabels as $tagField => $tagLabel)
                        <a
                            href="{{ route('teacher.records', array_filter(array_merge($baseQuery, [
                                'social_tag' => $tagField,
                            ]))) }}"
                            class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold uppercase tracking-wide transition {{ $selectedSocialTag === $tagField ? 'border-zinc-900 bg-zinc-900 text-white' : 'border-zinc-300 bg-zinc-50 text-zinc-700 hover:bg-zinc-100' }}"
                        >
                            {{ $tagLabel }}
                        </a>
                    @endforeach
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-zinc-500">Tag Murid / Jawatan Murid</span>
                    <a
                        href="{{ route('teacher.records', array_filter(array_merge($baseQuery, [
                            'student_social_tag' => null,
                        ]))) }}"
                        class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold transition {{ $selectedStudentSocialTag === '' ? 'border-cyan-700 bg-cyan-700 text-white' : 'border-zinc-300 bg-white text-zinc-700 hover:border-cyan-300 hover:text-cyan-700' }}"
                    >
                        Semua tag murid
                    </a>
                    @foreach ($socialTagLabels as $tagField => $tagLabel)
                        <a
                            href="{{ route('teacher.records', array_filter(array_merge($baseQuery, [
                                'student_social_tag' => $tagField,
                            ]))) }}"
                            class="inline-flex items-center rounded-full border px-3 py-2 text-xs font-semibold uppercase tracking-wide transition {{ $selectedStudentSocialTag === $tagField ? 'border-cyan-900 bg-cyan-900 text-white' : 'border-cyan-200 bg-cyan-50 text-cyan-800 hover:bg-cyan-100' }}"
                        >
                            {{ $tagLabel }}
                        </a>
                    @endforeach
                </div>

                <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800">
                    Baris dengan latar hijau menandakan keluarga sudah bayar untuk tahun {{ $billingYear }}.
                </div>
                <div class="rounded-xl border border-sky-200 bg-sky-50 px-3 py-2 text-xs font-medium text-sky-800">
                    Lencana biru “Paid {{ $billingYear }}” menandakan keluarga sudah bayar untuk tahun semasa.
                </div>
            </div>

            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-zinc-200 text-sm text-zinc-700">
                        <thead class="bg-zinc-50 text-left text-xs font-semibold uppercase tracking-wider text-zinc-500">
                            <tr>
                                <th class="px-5 py-3">Family Code</th>
                                <th class="px-5 py-3">
                                    <a href="{{ $nameSortUrl }}" class="inline-flex items-center gap-1 hover:text-zinc-900">
                                        Name
                                        @if ($sortBy === 'name')
                                            <span>{{ $sortDir === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </a>
                                </th>
                                <th class="px-5 py-3">
                                    <a href="{{ $classSortUrl }}" class="inline-flex items-center gap-1 hover:text-zinc-900">
                                        Class
                                        @if ($sortBy === 'class')
                                            <span>{{ $sortDir === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </a>
                                </th>
                                <th class="px-5 py-3">Parent</th>
                                <th class="px-5 py-3 text-right">Balance (RM)</th>
                                <th class="px-5 py-3">Status</th>
                                <th class="px-5 py-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 bg-white">
                            @forelse ($students as $student)
                                @php
                                    $isPaidThisYear = filled($student->family_code) && $paidThisYearFamilyCodes->contains((string) $student->family_code);
                                    $isPaidLastYear = filled($student->family_code) && $paidLastYearFamilyCodes->contains((string) $student->family_code);
                                @endphp
                                <tr class="{{ $isPaidThisYear ? 'bg-emerald-50/70' : '' }}">
                                    <td class="px-5 py-4 text-sm text-zinc-600">
                                        @if ($student->family_code)
                                            <div class="inline-flex items-center gap-2">
                                                <a href="{{ route('teacher.records.family', ['familyCode' => $student->family_code]) }}" class="font-semibold text-emerald-700 underline decoration-transparent transition hover:decoration-current">
                                                    {{ $student->family_code }}
                                                </a>
                                                @if ($isPaidThisYear)
                                                    <span class="inline-flex items-center rounded-full border border-sky-300 bg-sky-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-800">
                                                        Paid {{ $billingYear }}
                                                    </span>
                                                @endif
                                                @if ($isPaidLastYear)
                                                    <span class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-800">
                                                        Paid {{ $lastYear }}
                                                    </span>
                                                @endif
                                            </div>
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="px-5 py-4 font-semibold text-zinc-900">
                                        @php
                                            $studentRoleTags = collect($student->resolved_student_social_tags ?? []);
                                        @endphp
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span>{{ $student->full_name }}</span>
                                            @foreach ($studentRoleTags as $tag)
                                                <span class="inline-flex items-center rounded-full border border-cyan-200 bg-cyan-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-cyan-800">
                                                    {{ $tag }}
                                                </span>
                                            @endforeach
                                            @if (! $student->isActiveStatus())
                                                <span class="inline-flex items-center rounded-full border border-zinc-300 bg-zinc-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-zinc-600">
                                                    {{ $student->statusLabel() }}
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-5 py-4 text-sm text-zinc-700">{{ $student->class_name ?: '-' }}</td>
                                    <td class="px-5 py-4 text-sm text-zinc-600">
                                        @php
                                            $parentDisplayName = (string) ($student->resolved_parent_name ?: 'No parent on file');
                                            $needsParentProfileUpdate = preg_match('/^parent\s+'.preg_quote(strtolower(\App\Models\SiteSetting::schoolCode()), '/').'-/i', $parentDisplayName) === 1;
                                        @endphp
                                        <p>{{ $parentDisplayName }}</p>
                                        <p class="text-xs text-zinc-400">{{ $student->parent_phone ?: '-' }}</p>
                                        @php
                                            $studentTags = collect($student->resolved_social_tags ?? []);
                                        @endphp
                                        @if ($studentTags->isNotEmpty())
                                            <div class="mt-1 flex flex-wrap gap-1">
                                                @foreach ($studentTags as $tag)
                                                    <span class="inline-flex items-center rounded-full border border-zinc-300 bg-zinc-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-zinc-700">
                                                        Family: {{ $tag }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                        @if ($needsParentProfileUpdate)
                                            @if (filled($student->family_code))
                                                <a
                                                    href="{{ route('teacher.records.family', ['familyCode' => $student->family_code]) }}#update-parent-profile"
                                                    class="mt-1 inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-amber-800 transition hover:bg-amber-100"
                                                >
                                                    Update profile
                                                </a>
                                            @else
                                                <span class="mt-1 inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-amber-800">
                                                    Update profile
                                                </span>
                                            @endif
                                        @endif
                                    </td>
                                    @php
                                        $displayOutstanding = (float) ($student->current_year_outstanding_balance ?? $student->outstanding_balance);
                                        $paidAmount = (float) ($student->current_year_paid_amount ?? 0);
                                    @endphp
                                    <td class="px-5 py-4 text-right font-semibold {{ $displayOutstanding > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                                        RM {{ number_format($displayOutstanding, 2) }}
                                        <p class="mt-1 text-xs font-medium text-zinc-500">
                                            Dibayar: RM {{ number_format($paidAmount, 2) }}
                                        </p>
                                    </td>
                                    <td class="px-5 py-4">
                                        @php
                                            $paymentStatusKey = (string) ($student->current_year_payment_status_key ?? 'not_started');
                                            $paymentStatusBadgeClasses = match ($paymentStatusKey) {
                                                'paid' => 'border-emerald-300 bg-emerald-50 text-emerald-800',
                                                'partial' => 'border-amber-300 bg-amber-50 text-amber-800',
                                                'pending' => 'border-sky-300 bg-sky-50 text-sky-800',
                                                'transferred' => 'border-zinc-300 bg-zinc-100 text-zinc-600',
                                                default => 'border-zinc-300 bg-zinc-50 text-zinc-700',
                                            };
                                        @endphp
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="inline-flex items-center rounded-full border px-2.5 py-1 text-[11px] font-semibold {{ $paymentStatusBadgeClasses }}">
                                                {{ $student->current_year_payment_status ?? 'Belum Mula' }}
                                            </span>
                                            @if ($student->is_duplicate)
                                                <span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide text-amber-700">
                                                    Duplicate
                                                </span>
                                            @endif
                                            @if (! $student->isActiveStatus())
                                                <span class="inline-flex items-center rounded-full border border-zinc-300 bg-zinc-100 px-2.5 py-1 text-[11px] font-semibold text-zinc-600">
                                                    {{ $student->statusLabel() }}
                                                </span>
                                            @endif
                                        </div>
                                        <p class="mt-2 text-xs text-zinc-600">
                                            Pelan: {{ $student->current_year_payment_plan_label ?? '-' }}
                                        </p>
                                        <p class="mt-1 text-xs text-zinc-500">
                                            Ansuran dibayar: {{ $student->current_year_installment_summary ?? '-' }}
                                        </p>
                                        @if ((float) ($student->current_year_donation_total ?? 0) > 0)
                                            <p class="mt-1 text-xs font-medium text-cyan-700">
                                                Sumbangan tambahan: RM {{ number_format((float) $student->current_year_donation_total, 2) }}
                                            </p>
                                        @endif
                                    </td>
                                    <td class="px-5 py-4 text-right">
                                        @if (auth()->user()->can('manageStudentRecords'))
                                            @if (filled($student->family_code))
                                                <a
                                                    href="{{ route('teacher.records.family', ['familyCode' => $student->family_code]) }}#student-status-{{ $student->id }}"
                                                    class="inline-flex items-center gap-2 rounded-xl border border-zinc-300 bg-white px-3 py-2 text-xs font-semibold text-zinc-700 transition hover:bg-zinc-50 hover:text-zinc-900"
                                                    title="Edit profile"
                                                    aria-label="Edit profile"
                                                >
                                                    <i class="ph ph-note-pencil text-base"></i>
                                                    <span>Edit</span>
                                                </a>
                                            @elseif ($student->is_duplicate)
                                                <a
                                                    href="{{ route('teacher.records.duplicates.review', $student) }}"
                                                    class="inline-flex items-center rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 transition hover:bg-amber-100"
                                                >
                                                    Review duplicate
                                                </a>
                                            @else
                                                <span class="text-xs text-zinc-400">-</span>
                                            @endif
                                        @elseif ($student->is_duplicate)
                                            <a
                                                href="{{ route('teacher.records.duplicates.review', $student) }}"
                                                class="inline-flex items-center rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 transition hover:bg-amber-100"
                                            >
                                                Review duplicate
                                            </a>
                                        @else
                                            <span class="text-xs text-zinc-400">Read only</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-5 py-8 text-center text-sm text-zinc-500">
                                        No students match the current filter.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        
    </div>
</x-layouts::app>
