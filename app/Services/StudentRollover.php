<?php

namespace App\Services;

use App\Models\FamilyBilling;
use App\Models\LegacyStudentPayment;
use App\Models\ParentStudentLink;
use App\Models\SiteSetting;
use App\Models\Student;
use App\Models\StudentClassChange;
use Illuminate\Support\Facades\DB;

class StudentRollover
{
    public function readRoster(string $path): array
    {
        $file = new \SplFileObject($path);
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY);
        $header = null;
        $rows = [];
        $errors = [];

        foreach ($file as $line => $values) {
            if (! is_array($values) || count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($v) => strtolower(str_replace([' ', '-'], '_', trim((string) $v))), $values);
                foreach (['student_no', 'full_name', 'family_code', 'class_name'] as $required) {
                    if (! in_array($required, $header, true)) {
                        $errors[] = "Missing column {$required}.";
                    }
                }

                continue;
            }
            $row = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
            $row = array_map(fn ($v) => trim((string) $v), $row);
            $item = [
                'student_no' => strtoupper($row['student_no'] ?? ''),
                'full_name' => mb_strtoupper($row['full_name'] ?? ''),
                'family_code' => strtoupper($row['family_code'] ?? ''),
                'class_name' => mb_strtoupper($row['class_name'] ?? ''),
                'outcome' => strtolower($row['outcome'] ?? 'active'),
                'override_reason' => $row['override_reason'] ?? '',
            ];
            if (in_array('', array_slice(array_values($item), 0, 3), true)) {
                $errors[] = 'Line '.($line + 1).' needs student_no, full_name and family_code.';
            }
            $rows[] = $item;
        }

        if ($header === null) {
            $errors[] = 'Roster is empty.';
        }

        return [$rows, $errors];
    }

    public function fingerprint(): string
    {
        $tables = ['students', 'parent_student_links', 'legacy_student_payments', 'family_billings', 'family_payment_transactions'];
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([SiteSetting::billingYear(), SiteSetting::annualRate()]));
        foreach ($tables as $table) {
            hash_update($hash, $table);
            foreach (DB::table($table)->orderBy('id')->cursor() as $row) {
                hash_update($hash, json_encode($row));
            }
        }

        return hash_final($hash);
    }

    public function plan(array $roster, array $parseErrors, ?int $year = null): array
    {
        $year ??= SiteSetting::billingYear();
        $errors = $parseErrors;
        $diff = [];
        $students = Student::query()->get();
        $byNo = $students->groupBy(fn (Student $s) => strtoupper((string) $s->student_no));
        $seen = [];
        $represented = [];
        $rate = SiteSetting::annualRate();

        if ($year < 2027 || $year > 2100 || SiteSetting::billingYear() !== $year || $rate <= 0) {
            $errors[] = "Configure billing year {$year} and a positive annual rate before apply.";
        }
        if (! $students->contains(fn (Student $student) => $student->isActiveStatus() && (int) $student->billing_year === $year - 1)) {
            $errors[] = 'No active source-year pupils were found for '.($year - 1).'.';
        }

        foreach ($roster as $row) {
            $no = $row['student_no'];
            if (isset($seen[$no])) {
                $errors[] = "Duplicate roster identifier {$no}.";

                continue;
            }
            $seen[$no] = true;
            $matches = $byNo->get($no, collect());
            if ($matches->count() > 1) {
                $errors[] = "Duplicate database identifier {$no}.";

                continue;
            }
            $student = $matches->first();
            $before = $student ? $this->state($student) : null;
            if ($student && $row['class_name'] === '' && $row['outcome'] === 'active') {
                $priorGrade = $this->grade((string) $student->class_name);
                if ($priorGrade >= 1 && $priorGrade <= 5) {
                    $row['class_name'] = preg_replace('/^\d+/', (string) ($priorGrade + 1), mb_strtoupper((string) $student->class_name));
                }
            }
            if ($student && $row['class_name'] === '' && $row['outcome'] !== 'active') {
                $row['class_name'] = (string) $student->class_name;
            }
            $grade = $student ? $this->grade((string) $student->class_name) : 0;
            $newGrade = $this->grade($row['class_name']);
            $outcome = $row['outcome'];
            if (! in_array($outcome, ['active', 'transferred', 'graduated_year_6', 'stopped'], true)) {
                $errors[] = "Invalid outcome for {$no}.";
            }
            if ($outcome === 'active' && ($newGrade < 1 || $newGrade > 6)) {
                $errors[] = "Invalid Darjah for {$no}.";
            }
            if ($outcome === Student::STATUS_GRADUATED_YEAR_6 && $grade !== 6) {
                $errors[] = "{$no} cannot graduate from a class below Darjah 6.";
            }
            if (! $student && ($outcome !== 'active' || $newGrade !== 1)) {
                $errors[] = "Unmatched {$no}: only new Darjah 1 intake can be created; resolve any renamed identifier manually.";
            }
            if (! $student && $students->contains(fn (Student $s) => mb_strtoupper($s->full_name) === $row['full_name'])) {
                $errors[] = "Name collision for {$no}; verify the stable identifier before intake.";
            }
            if ($student && $student->full_name !== $row['full_name']) {
                $errors[] = "Name differs for {$no}; resolve identity before apply.";
            }
            if ($student && $outcome === 'active') {
                $expected = $grade >= 1 && $grade <= 5 ? $grade + 1 : 0;
                $sameClassGroup = preg_replace('/^\d+/', (string) $expected, mb_strtoupper((string) $student->class_name));
                if (($expected !== $newGrade || $sameClassGroup !== $row['class_name'] || ! $student->isActiveStatus() || (int) $student->billing_year !== $year - 1) && $row['override_reason'] === '') {
                    $errors[] = "{$no} needs an authoritative override_reason for repeater, class reassignment or reactivation.";
                }
            }
            if ($student && $outcome !== 'active' && $row['override_reason'] === '') {
                $errors[] = "{$no} needs an authoritative override_reason for departure.";
            }
            if ($student && $student->family_code !== $row['family_code'] && $row['override_reason'] === '') {
                $errors[] = "{$no} needs an authoritative override_reason for family code change.";
            }
            $linkCount = $student ? ParentStudentLink::query()->where('student_id', $student->id)->count() : 0;
            if ($student && $linkCount > 0 && $student->family_code !== $row['family_code']) {
                $errors[] = "{$no} changes family with verified parent links; review ownership and change links separately before rollover.";
            }
            if ($student) {
                $represented[$student->id] = true;
            }
            $after = [
                'student_no' => $no, 'full_name' => $row['full_name'],
                'family_code' => $row['family_code'], 'class_name' => $row['class_name'],
                'darjah' => $newGrade,
                'status' => $outcome, 'billing_year' => $outcome === 'active' ? $year : ($before['billing_year'] ?? null),
                'annual_fee' => $outcome === 'active' ? $rate : ($before['annual_fee'] ?? null),
            ];
            $diff[] = ['student_id' => $student?->id, 'before' => $before, 'after' => $after,
                'reason' => $row['override_reason'], 'parent_links' => $linkCount,
                'kind' => ! $student ? 'intake' : ($outcome !== 'active' ? $outcome : ($newGrade === $grade ? 'repeater' : ($grade === 6 ? 'exception' : 'promotion')))];
        }

        foreach ($students as $student) {
            if (isset($represented[$student->id]) || ! $student->isActiveStatus() || (int) $student->billing_year !== $year - 1) {
                continue;
            }
            $grade = $this->grade((string) $student->class_name);
            if ($grade !== 6) {
                $errors[] = "Missing {$year} disposition for {$student->student_no}; add an active, transferred or stopped roster row.";
                $before = $this->state($student);
                $diff[] = ['student_id' => $student->id, 'before' => $before, 'after' => $before,
                    'reason' => "Unresolved: absent from {$year} roster", 'parent_links' => ParentStudentLink::query()->where('student_id', $student->id)->count(), 'kind' => 'missing'];

                continue;
            }
            $before = $this->state($student);
            $after = array_merge($before, ['status' => Student::STATUS_GRADUATED_YEAR_6]);
            $diff[] = ['student_id' => $student->id, 'before' => $before, 'after' => $after,
                'reason' => 'Completed Darjah 6 in '.($year - 1), 'parent_links' => ParentStudentLink::query()->where('student_id', $student->id)->count(), 'kind' => 'graduation'];
        }

        $families = collect($diff)->filter(fn ($d) => $d['after']['status'] === 'active')->groupBy(fn ($d) => $d['after']['family_code']);
        $existingBills = FamilyBilling::query()->where('billing_year', $year)->pluck('family_code')->all();
        $newBillFamilies = $families->keys()->diff($existingBills);

        return [
            'diff' => $diff, 'errors' => array_values(array_unique($errors)),
            'counts' => collect($diff)->countBy('kind')->all(), 'sibling_families' => $families->filter(fn ($rows) => $rows->count() > 1)->map(fn ($rows) => $rows->pluck('after.student_no')->all())->all(),
            'parent_links_preserved' => collect($diff)->sum('parent_links'),
            'paid_history_unchanged' => LegacyStudentPayment::query()->count(),
            'billing' => ['year' => $year, 'configured_year' => SiteSetting::billingYear(), 'rate' => $rate, 'existing_family_bills' => count($existingBills), 'potential_new_families' => $newBillFamilies->count(), 'potential_new_amount' => $newBillFamilies->count() * $rate],
        ];
    }

    public function apply(array $plan, int $adminId, ?string $expectedFingerprint = null): array
    {
        if ($plan['errors']) {
            throw new \RuntimeException('Rollover has unresolved conflicts.');
        }

        return DB::transaction(function () use ($plan, $adminId, $expectedFingerprint) {
            if ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, $this->fingerprint())) {
                throw new \RuntimeException('Database changed after preview. Preview again.');
            }
            $created = 0;
            $updated = 0;
            foreach ($plan['diff'] as $change) {
                $after = $change['after'];
                $student = $change['student_id'] ? Student::query()->lockForUpdate()->findOrFail($change['student_id']) : null;
                if (! $student) {
                    $existing = Student::query()->where('student_no', $after['student_no'])->lockForUpdate()->first();
                    if ($existing) {
                        foreach (['full_name', 'family_code', 'class_name', 'status', 'billing_year'] as $field) {
                            if ((string) $existing->{$field} !== (string) $after[$field]) {
                                throw new \RuntimeException('Intake identifier changed since preview.');
                            }
                        }

                        continue;
                    }
                    Student::query()->create(array_merge($after, ['school_student_id' => $after['student_no'], 'total_fee' => 0, 'paid_amount' => 0]));
                    $created++;

                    continue;
                }
                $currentState = $this->state($student);
                if ($currentState !== $change['before']) {
                    if ($this->sameOutcome($currentState, $after)) {
                        continue;
                    }
                    throw new \RuntimeException('Student changed after preview. Preview again.');
                }
                $oldClass = (string) $student->class_name;
                $oldStatus = (string) ($student->status ?: Student::STATUS_ACTIVE);
                $student->fill($after);
                if ($after['status'] === Student::STATUS_TRANSFERRED && $oldStatus !== Student::STATUS_TRANSFERRED) {
                    $student->transferred_at = now();
                    $student->transferred_by = $adminId;
                    $student->transfer_note = $change['reason'];
                } elseif ($oldStatus === Student::STATUS_TRANSFERRED && $after['status'] !== Student::STATUS_TRANSFERRED) {
                    $student->transferred_at = null;
                    $student->transferred_by = null;
                    $student->transfer_note = null;
                }
                if (! $student->isDirty()) {
                    continue;
                }
                $student->save();
                $updated++;
                if ($oldClass !== $after['class_name']) {
                    StudentClassChange::query()->create(['student_id' => $student->id, 'old_class_name' => $oldClass ?: null,
                        'new_class_name' => $after['class_name'], 'reason' => $plan['billing']['year'].' rollover: '.$change['reason'], 'changed_by_user_id' => $adminId]);
                }
                if ($oldStatus !== $after['status']) {
                    DB::table('student_status_audits')->insert(['student_id' => $student->id, 'old_status' => $oldStatus, 'new_status' => $after['status'],
                        'changed_by' => $adminId, 'changed_at' => now(), 'note' => $change['reason'], 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            return compact('created', 'updated');
        });
    }

    private function state(Student $student): array
    {
        return array_merge($student->only(['student_no', 'full_name', 'family_code', 'class_name', 'status', 'billing_year', 'annual_fee']),
            ['darjah' => $this->grade((string) $student->class_name),
                'updated_at' => $student->updated_at?->format('Y-m-d H:i:s.u'),
                'transferred_at' => $student->transferred_at?->format('Y-m-d H:i:s.u'),
                'transferred_by' => $student->transferred_by, 'transfer_note' => $student->transfer_note]);
    }

    private function sameOutcome(array $current, array $after): bool
    {
        foreach (['student_no', 'full_name', 'family_code', 'class_name', 'status', 'billing_year'] as $field) {
            if ((string) ($current[$field] ?? '') !== (string) ($after[$field] ?? '')) {
                return false;
            }
        }

        return (float) ($current['annual_fee'] ?? 0) === (float) ($after['annual_fee'] ?? 0);
    }

    private function grade(string $class): int
    {
        return preg_match('/^([1-6])(?:\s|$)/', trim($class), $m) ? (int) $m[1] : 0;
    }
}
