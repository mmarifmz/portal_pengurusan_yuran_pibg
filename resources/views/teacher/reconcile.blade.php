<x-layouts::app :title="__('Year Reconcile')">
<div class="space-y-6 p-6">
<h1 class="text-2xl font-bold">2027 Student Rollover</h1>
<p>Upload the authoritative 2027 roster. Preview reads current records and writes nothing to students, family billing, payments, parent links or audit tables. No roster is stored in cache. Bills are not created; 2027 billing setup is separate.</p>
@if (session('status')) <p class="rounded bg-emerald-50 p-3">{{ session('status') }}</p> @endif
@if ($errors->any()) <div class="rounded bg-rose-50 p-3"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="rounded border p-4">
<h2 class="font-semibold">1. Preview</h2>
<p class="text-sm">CSV columns: student_no, full_name, family_code, class_name, outcome, override_reason. Every row needs a stable student_no. Leave class_name blank to auto-promote a continuing Darjah 1–5 pupil. Use outcome active, transferred, stopped or graduated_year_6. Supply override_reason for repeaters, class reassignment, departures and reactivation. Darjah 6 pupils absent from the roster graduate automatically. Every other missing 2026 pupil blocks apply. New pupils must be Darjah 1. Verify parent ownership separately before family changes.</p>
<form method="POST" action="{{ route('teacher.reconcile.preview') }}" enctype="multipart/form-data" class="mt-4 space-y-3">@csrf
<input type="hidden" name="current_year" value="2027">
<label>2027 roster CSV <input type="file" name="current_year_csv" accept=".csv,.txt" required></label>
<button class="rounded bg-zinc-900 px-4 py-2 text-white">Generate dry-run preview</button></form></section>
@if (is_array($preview))
<section class="space-y-4 rounded border p-4"><h2 class="font-semibold">2. Complete proposed diff</h2>
<p>Configured billing year {{ $preview['billing']['configured_year'] }}; target year {{ $preview['billing']['year'] }}; annual rate RM {{ number_format($preview['billing']['rate'], 2) }}. Existing 2027 bills: {{ $preview['billing']['existing_family_bills'] }}. Potential new family bills after separate billing setup: {{ $preview['billing']['potential_new_families'] }} (RM {{ number_format($preview['billing']['potential_new_amount'], 2) }}). No bills are created here.</p>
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
<label>Re-upload the exact 2027 roster <input type="file" name="current_year_csv" accept=".csv,.txt" required></label>
<label><input type="checkbox" name="confirm" value="1" required> I reviewed every proposed change and the verified backup/rollback plan.</label>
<button class="rounded bg-emerald-700 px-4 py-2 text-white">Apply 2027 rollover</button></form>@endif
</section>@endif
</div></x-layouts::app>
