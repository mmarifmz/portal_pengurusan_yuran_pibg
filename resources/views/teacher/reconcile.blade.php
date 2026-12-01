<x-layouts::app :title="__('Year Reconcile')">
<div class="space-y-6 p-6">
<h1 class="text-2xl font-bold">Student Year Reconcile</h1>
<p>Upload the authoritative roster for the configured billing year ({{ \App\Models\SiteSetting::billingYear() }}). The preceding year is the source roster. Preview reads current records and writes nothing to students, family billing, payments, parent links or audit tables. No roster is stored in cache. Bills are not created; billing setup is separate.</p>
@if (session('status')) <p class="rounded bg-emerald-50 p-3">{{ session('status') }}</p> @endif
@if ($errors->any()) <div class="rounded bg-rose-50 p-3"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="rounded border p-4">
<h2 class="font-semibold">1. Preview</h2>
<p class="text-sm">CSV columns: student_no, full_name, family_code, class_name, outcome, override_reason. Every row needs a stable student_no. Leave class_name blank to auto-promote a continuing Darjah 1–5 pupil. Use outcome active, transferred, stopped or graduated_year_6. Supply override_reason for repeaters, class reassignment, departures and reactivation. Darjah 6 pupils absent from the roster graduate automatically. Every other missing source-year pupil blocks apply. New pupils must be Darjah 1. Verify parent ownership separately before family changes.</p>
<form method="POST" action="{{ route('teacher.reconcile.preview') }}" enctype="multipart/form-data" class="mt-4 space-y-3">@csrf
<label>Target year <input type="number" name="current_year" value="{{ old('current_year', \App\Models\SiteSetting::billingYear()) }}" min="2027" max="2100" required></label>
<label>Target-year roster CSV <input type="file" name="current_year_csv" accept=".csv,.txt" required></label>
<button class="rounded bg-zinc-900 px-4 py-2 text-white">Generate dry-run preview</button></form></section>
@if (is_array($preview))
<section class="space-y-4 rounded border p-4"><h2 class="font-semibold">2. Complete proposed diff</h2>
<p>Configured billing year {{ $preview['billing']['configured_year'] }}; source year {{ $preview['billing']['year'] - 1 }}; target year {{ $preview['billing']['year'] }}; annual rate RM {{ number_format($preview['billing']['rate'], 2) }}. Existing target-year bills: {{ $preview['billing']['existing_family_bills'] }}. Potential new family bills after separate billing setup: {{ $preview['billing']['potential_new_families'] }} (RM {{ number_format($preview['billing']['potential_new_amount'], 2) }}). No bills are created here.</p>
<p>Outcomes: @foreach($preview['counts'] as $kind => $count) {{ $kind }} {{ $count }}; @endforeach. Parent links preserved: {{ $preview['parent_links_preserved'] }}. New intake receives no automatic parent link. Existing paid-history rows untouched: {{ $preview['paid_history_unchanged'] }}. Unmatched or undated payment history is never imported by rollover.</p>
<p>Sibling and family groups: @forelse($preview['sibling_families'] as $family => $students) {{ $family }} ({{ implode(', ', $students) }}); @empty none @endforelse</p>
@if($preview['errors'])<div class="rounded bg-rose-50 p-3"><strong>Apply blocked:</strong><ul>@foreach($preview['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<div class="overflow-x-auto"><table class="min-w-full border-collapse text-sm"><thead><tr><th>Outcome / ID</th><th>Name</th><th>Before: Darjah, class, status, family, year</th><th>After: Darjah, class, status, family, year</th><th>Parent links / reason</th></tr></thead><tbody>
@foreach($preview['diff'] as $change)<tr class="border-t"><td class="p-2">{{ $change['kind'] }} / {{ $change['after']['student_no'] }}</td><td class="p-2">{{ $change['after']['full_name'] }}</td><td class="p-2">@if($change['before'])Darjah {{ $change['before']['darjah'] }} / {{ $change['before']['class_name'] }} / {{ $change['before']['status'] }} / {{ $change['before']['family_code'] }} / {{ $change['before']['billing_year'] }}@else new @endif</td><td class="p-2">Darjah {{ $change['after']['darjah'] }} / {{ $change['after']['class_name'] }} / {{ $change['after']['status'] }} / {{ $change['after']['family_code'] }} / {{ $change['after']['billing_year'] }}</td><td class="p-2">{{ $change['parent_links'] }} / {{ $change['reason'] }}</td></tr>@endforeach
</tbody></table></div>
@if(!$preview['errors'])<form method="POST" action="{{ route('teacher.reconcile.apply') }}" enctype="multipart/form-data" class="space-y-3 rounded border border-amber-300 p-4">@csrf
<input type="hidden" name="preview_token" value="{{ $previewToken }}">
<p>Apply requires a verified restorable database backup and rollback plan. Enter the backup location or ticket reference; this field records your operational reference and does not validate the backup.</p>
<label>Backup reference <input class="border p-2" name="backup_reference" required minlength="8"></label>
<label>Re-upload the exact target-year roster <input type="file" name="current_year_csv" accept=".csv,.txt" required></label>
<label><input type="checkbox" name="confirm" value="1" required> I reviewed every proposed change and the verified backup/rollback plan.</label>
<button class="rounded bg-emerald-700 px-4 py-2 text-white">Apply {{ $preview['billing']['year'] }} rollover</button></form>@endif
</section>@endif
<section class="space-y-3 rounded border p-4">
<h2 class="font-semibold">3. Separate historical paid-row import</h2>
<p>This operation is separate from rollover. CSV columns: student_no, full_name, family_code, class_name, payment_status, payment_reference, amount_due, amount_paid, paid_at, source_year. Only paid rows are considered. Every paid row needs a unique stable pupil identifier, matching pupil name, source year, valid paid date in that year and payment reference. Unmatched, ambiguous, undated, duplicate or conflicting rows block the entire import. Existing payment amounts are never overwritten; student paid totals and family bills are unchanged.</p>
<form method="POST" action="{{ route('teacher.reconcile.history.preview') }}" enctype="multipart/form-data" class="space-y-3">@csrf
<label>Historical payment CSV <input type="file" name="payment_csv" accept=".csv,.txt" required></label>
<button class="rounded bg-zinc-900 px-4 py-2 text-white">Preview historical paid rows</button></form>
</section>
@if (is_array($historyPreview))
<section class="space-y-3 rounded border p-4"><h2 class="font-semibold">Historical payment preview</h2>
<p>New paid rows: {{ $historyPreview['to_create'] }}; already imported: {{ $historyPreview['already_imported'] }}; new historical paid total RM {{ number_format($historyPreview['new_paid_total'], 2) }}. Preview makes no changes.</p>
@if($historyPreview['errors'])<div class="rounded bg-rose-50 p-3"><strong>Import blocked:</strong><ul>@foreach($historyPreview['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<div class="overflow-x-auto"><table class="min-w-full text-sm"><thead><tr><th>Line / action</th><th>Pupil ID and name</th><th>Historical family / class</th><th>Source year / paid at</th><th>Reference / paid / due / donation</th></tr></thead><tbody>
@foreach($historyPreview['items'] as $item)<tr class="border-t"><td class="p-2">{{ $item['line'] }} / {{ $item['action'] }}</td><td class="p-2">{{ $item['data']['student_no'] }} / {{ $item['data']['student_name'] }}</td><td class="p-2">{{ $item['data']['family_code'] }} / {{ $item['data']['class_name'] }}</td><td class="p-2">{{ $item['data']['source_year'] }} / {{ $item['data']['paid_at'] }}</td><td class="p-2">{{ $item['data']['payment_reference'] }} / RM {{ number_format($item['data']['amount_paid'], 2) }} / RM {{ number_format($item['data']['amount_due'], 2) }} / RM {{ number_format($item['data']['donation_amount'], 2) }}</td></tr>@endforeach
</tbody></table></div>
@if(!$historyPreview['errors'])<form method="POST" action="{{ route('teacher.reconcile.history.apply') }}" enctype="multipart/form-data" class="space-y-3 rounded border border-amber-300 p-4">@csrf
<input type="hidden" name="preview_token" value="{{ $historyToken }}">
<p>Verify a restorable database backup and rollback plan first. The reference records your review; it does not validate the backup.</p>
<label>Backup reference <input class="border p-2" name="backup_reference" required minlength="8"></label>
<label>Re-upload the exact payment CSV <input type="file" name="payment_csv" accept=".csv,.txt" required></label>
<label><input type="checkbox" name="confirm" value="1" required> I reviewed every historical paid row and the verified backup/rollback plan.</label>
<button class="rounded bg-emerald-700 px-4 py-2 text-white">Import reviewed paid history</button></form>@endif
</section>@endif
</div></x-layouts::app>
