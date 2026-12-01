<?php

namespace App\Services;

use App\Models\LegacyStudentPayment;
use App\Models\SiteSetting;
use App\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LegacyStudentPaymentReview
{
    public function readCsv(string $path): array
    {
        $file = new \SplFileObject($path);
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY);
        $header = null;
        $rows = [];
        $errors = [];
        $columns = ['student_no', 'full_name', 'family_code', 'class_name', 'payment_status', 'payment_reference', 'amount_due', 'amount_paid', 'paid_at', 'source_year'];

        foreach ($file as $line => $values) {
            if (! is_array($values) || count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($v) => strtolower(str_replace([' ', '-'], '_', trim((string) $v))), $values);
                foreach ($columns as $column) {
                    if (! in_array($column, $header, true)) {
                        $errors[] = "Missing column {$column}.";
                    }
                }

                continue;
            }
            $row = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
            $row = array_map(fn ($v) => trim((string) $v), $row);
            $row['student_no'] = strtoupper($row['student_no'] ?? '');
            $row['full_name'] = mb_strtoupper($row['full_name'] ?? '');
            $row['family_code'] = strtoupper($row['family_code'] ?? '');
            $row['class_name'] = mb_strtoupper($row['class_name'] ?? '');
            $row['payment_status'] = strtolower($row['payment_status'] ?? '');
            $row['line'] = $line + 1;
            $rows[] = $row;
        }
        if ($header === null) {
            $errors[] = 'Payment CSV is empty.';
        }

        return [$rows, $errors];
    }

    public function plan(array $rows, array $parseErrors): array
    {
        if ($parseErrors !== []) {
            return ['items' => [], 'errors' => $parseErrors, 'to_create' => 0, 'already_imported' => 0, 'new_paid_total' => 0];
        }

        $errors = $parseErrors;
        $items = [];
        $seen = [];
        $studentGroups = Student::query()->get()->groupBy(fn (Student $s) => strtoupper((string) $s->student_no));
        $existing = LegacyStudentPayment::query()->get();

        foreach ($rows as $row) {
            $line = (int) ($row['line'] ?? 0);
            if ($row['payment_status'] !== 'paid') {
                continue;
            }
            $no = $row['student_no'];
            $matches = $studentGroups->get($no, collect());
            $student = $matches->count() === 1 ? $matches->first() : null;
            if (! $student || $no === '' || $student->full_name !== $row['full_name']) {
                $errors[] = "Payment line {$line}: pupil identifier/name is missing or ambiguous.";

                continue;
            }
            $sourceYear = filter_var($row['source_year'], FILTER_VALIDATE_INT);
            $paidAt = $this->parseDate($row['paid_at']);
            if ($sourceYear === false || $sourceYear < 2020 || $sourceYear >= SiteSetting::billingYear()
                || $paidAt === null || (int) substr($paidAt, 0, 4) !== $sourceYear) {
                $errors[] = "Payment line {$line}: source_year and valid paid_at in that year are required.";

                continue;
            }
            if ($row['family_code'] === '' || $row['payment_reference'] === '') {
                $errors[] = "Payment line {$line}: family_code and payment_reference are required.";

                continue;
            }
            $due = $this->amount($row['amount_due']);
            $paid = $this->amount($row['amount_paid']);
            if ($due === null || $paid === null || $paid <= 0) {
                $errors[] = "Payment line {$line}: valid nonnegative amounts and a positive paid amount are required.";

                continue;
            }
            $key = $sourceYear.'|'.$student->id.'|'.$row['payment_reference'];
            $uniqueKey = $sourceYear.'|'.$row['family_code'].'|'.$row['full_name'].'|'.$row['payment_reference'];
            if (isset($seen[$key]) || isset($seen[$uniqueKey])) {
                $errors[] = "Payment line {$line}: duplicate pupil, year and reference in upload.";

                continue;
            }
            $seen[$key] = true;
            $seen[$uniqueKey] = true;
            $matchesExisting = $existing->filter(fn (LegacyStudentPayment $p) => $p->source_year === $sourceYear && $p->payment_reference === $row['payment_reference']
                && ($p->student_id === $student->id || ($p->family_code === $row['family_code'] && $p->student_name === $row['full_name'])));
            $data = [
                'student_id' => $student->id, 'student_no' => $no, 'student_name' => $row['full_name'],
                'family_code' => $row['family_code'], 'class_name' => $row['class_name'] ?: null,
                'source_year' => $sourceYear, 'payment_status' => 'paid',
                'payment_reference' => $row['payment_reference'], 'amount_due' => $due, 'amount_paid' => $paid,
                'donation_amount' => max(0, $paid - $due), 'paid_at' => $paidAt,
            ];
            $action = 'create';
            if ($matchesExisting->count() > 1) {
                $errors[] = "Payment line {$line}: multiple existing records match the reference.";
                $action = 'conflict';
            } elseif ($matchesExisting->count() === 1) {
                $record = $matchesExisting->first();
                $same = (int) $record->student_id === (int) $data['student_id']
                    && $record->family_code === $data['family_code'] && $record->student_name === $data['student_name']
                    && (float) $record->amount_due === $due && (float) $record->amount_paid === $paid
                    && $record->paid_at?->format('Y-m-d H:i:s') === $paidAt;
                $action = $same ? 'already imported' : 'conflict';
                if (! $same) {
                    $errors[] = "Payment line {$line}: existing paid history differs; no amount will be overwritten.";
                }
            }
            $items[] = ['line' => $line, 'action' => $action, 'data' => $data];
        }

        if ($items === [] && $errors === []) {
            $errors[] = 'No paid rows found.';
        }

        return ['items' => $items, 'errors' => array_values(array_unique($errors)),
            'to_create' => collect($items)->where('action', 'create')->count(),
            'already_imported' => collect($items)->where('action', 'already imported')->count(),
            'new_paid_total' => collect($items)->where('action', 'create')->sum(fn ($item) => $item['data']['amount_paid'])];
    }

    public function apply(array $plan, StudentRollover $rollover, string $expectedFingerprint): int
    {
        if ($plan['errors']) {
            throw new \RuntimeException('Historical payment preview has unresolved conflicts.');
        }

        return DB::transaction(function () use ($plan, $rollover, $expectedFingerprint) {
            if (! hash_equals($expectedFingerprint, $rollover->fingerprint())) {
                throw new \RuntimeException('Database changed after payment preview. Preview again.');
            }
            $created = 0;
            foreach ($plan['items'] as $item) {
                if ($item['action'] !== 'create') {
                    continue;
                }
                $data = $item['data'];
                $student = Student::query()->lockForUpdate()->findOrFail($data['student_id']);
                if (strtoupper((string) $student->student_no) !== $data['student_no'] || $student->full_name !== $data['student_name']) {
                    throw new \RuntimeException('Pupil changed after payment preview.');
                }
                if (LegacyStudentPayment::query()->where('source_year', $data['source_year'])->where('student_id', $data['student_id'])
                    ->where('payment_reference', $data['payment_reference'])->lockForUpdate()->exists()) {
                    throw new \RuntimeException('Payment reference changed after preview.');
                }
                LegacyStudentPayment::query()->create($data);
                $created++;
            }

            return $created;
        });
    }

    private function amount(string $value): ?float
    {
        $normalized = str_replace([',', 'RM', 'rm'], '', trim($value));

        return preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized) === 1 && (float) $normalized <= 99999999.99
            ? round((float) $normalized, 2) : null;
    }

    private function parseDate(string $value): ?string
    {
        foreach (['!Y-m-d H:i:s', '!Y-m-d'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, trim($value));
                if ($date !== false && $date->format(str_replace('!', '', $format)) === trim($value)) {
                    return $date->format('Y-m-d H:i:s');
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
