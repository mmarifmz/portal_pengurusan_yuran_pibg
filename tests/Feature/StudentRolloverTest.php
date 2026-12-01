<?php

use App\Models\LegacyStudentPayment;
use App\Models\ParentStudentLink;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentRollover;
use Illuminate\Http\UploadedFile;
use Shetabit\Visitor\Middlewares\LogVisits;

beforeEach(function () {
    $this->withoutMiddleware(LogVisits::class);
    config()->set('pibg.billing_year', 2027);
    config()->set('pibg.annual_rate', 120);
});

function rolloverStudent(string $no, string $name, string $class, string $family): Student
{
    return Student::query()->create(['student_no' => $no, 'full_name' => $name, 'class_name' => $class,
        'family_code' => $family, 'status' => 'active', 'billing_year' => 2026, 'annual_fee' => 100, 'paid_amount' => 80]);
}

function rolloverCsv(array $rows): UploadedFile
{
    return UploadedFile::fake()->createWithContent('roster.csv', "student_no,full_name,family_code,class_name,outcome,override_reason\n".implode("\n", $rows)."\n");
}

it('previews without writes and applies promotion, graduation and intake with audit', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $one = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $six = rolloverStudent('S6', 'SIXTH PUPIL', '6 AKASIA', 'SCH-0006');
    $csv = ['S1,FIRST PUPIL,SCH-0001,,active,', 'SNEW,NEW PUPIL,SCH-0001,1 AKASIA,active,'];
    $response = $this->actingAs($admin)->post(route('teacher.reconcile.preview'), ['current_year' => 2027, 'current_year_csv' => rolloverCsv($csv)]);
    $response->assertOk()->assertSee('graduation')->assertSee('Potential new family bills');
    expect($one->fresh()->class_name)->toBe('1 AKASIA');
    expect($six->fresh()->status)->toBe('active');
    expect(Student::query()->count())->toBe(2);
    $this->assertDatabaseCount('student_class_changes', 0);
    $this->assertDatabaseCount('student_status_audits', 0);
    $this->assertDatabaseCount('family_billings', 0);
    $this->assertDatabaseCount('legacy_student_payments', 0);
    preg_match('/name="preview_token" value="([^"]+)"/', $response->getContent(), $match);
    expect($match)->toHaveCount(2);
    $this->actingAs($admin)->post(route('teacher.reconcile.apply'), ['preview_token' => $match[1], 'current_year_csv' => rolloverCsv($csv),
        'confirm' => '1', 'backup_reference' => 'verified-backup-1'])->assertRedirect();
    expect($one->fresh()->class_name)->toBe('2 AKASIA');
    expect((float) $one->fresh()->paid_amount)->toBe(80.0);
    expect($six->fresh()->status)->toBe(Student::STATUS_GRADUATED_YEAR_6);
    expect(Student::query()->where('student_no', 'SNEW')->exists())->toBeTrue();
    $this->assertDatabaseHas('student_class_changes', ['student_id' => $one->id, 'old_class_name' => '1 AKASIA', 'new_class_name' => '2 AKASIA']);
    $this->assertDatabaseHas('student_status_audits', ['student_id' => $six->id, 'new_status' => Student::STATUS_GRADUATED_YEAR_6]);
    $this->assertDatabaseCount('family_billings', 0);
});

it('blocks missing lower years, duplicate identifiers and unsupported class changes', function () {
    rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $service = app(StudentRollover::class);
    $missing = $service->plan([], []);
    expect($missing['errors'])->not->toBeEmpty();
    $file = rolloverCsv(['S1,FIRST PUPIL,SCH-0001,1 AKASIA,active,', 'S1,FIRST PUPIL,SCH-0001,2 AKASIA,active,']);
    [$rows, $errors] = $service->readRoster($file->getRealPath());
    expect(implode(' ', $service->plan($rows, $errors)['errors']))->toContain('Duplicate roster identifier')->toContain('override_reason');
});

it('rejects stale preview and unauthorized access', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $parent = User::factory()->create(['role' => 'parent']);
    $pupil = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $csv = ['S1,FIRST PUPIL,SCH-0001,2 AKASIA,active,'];
    $this->actingAs($parent)->post(route('teacher.reconcile.preview'), ['current_year' => 2027, 'current_year_csv' => rolloverCsv($csv)])->assertForbidden();
    $response = $this->actingAs($admin)->post(route('teacher.reconcile.preview'), ['current_year' => 2027, 'current_year_csv' => rolloverCsv($csv)]);
    preg_match('/name="preview_token" value="([^"]+)"/', $response->getContent(), $match);
    $pupil->update(['family_code' => 'SCH-CHANGED']);
    $this->actingAs($admin)->post(route('teacher.reconcile.apply'), ['preview_token' => $match[1], 'current_year_csv' => rolloverCsv($csv),
        'confirm' => '1', 'backup_reference' => 'verified-backup-1'])->assertSessionHasErrors('preview_token');
    expect($pupil->fresh()->class_name)->toBe('1 AKASIA');
});

it('requires documented overrides for repeater, transfer and reactivation', function () {
    $repeater = rolloverStudent('S2', 'SECOND PUPIL', '2 AKASIA', 'SCH-0002');
    $transfer = rolloverStudent('S3', 'THIRD PUPIL', '3 AKASIA', 'SCH-0003');
    $service = app(StudentRollover::class);
    $plan = $service->plan([
        ['student_no' => 'S2', 'full_name' => 'SECOND PUPIL', 'family_code' => 'SCH-0002', 'class_name' => '2 AKASIA', 'outcome' => 'active', 'override_reason' => ''],
        ['student_no' => 'S3', 'full_name' => 'THIRD PUPIL', 'family_code' => 'SCH-0003', 'class_name' => '', 'outcome' => 'transferred', 'override_reason' => ''],
    ], []);
    expect(count($plan['errors']))->toBe(2);
    $plan['diff'][0]['reason'] = 'Approved to repeat by school';
    $plan['diff'][1]['reason'] = 'Confirmed transfer by school';
    $plan['errors'] = [];
    $admin = User::factory()->create(['role' => 'system_admin']);
    $service->apply($plan, $admin->id);
    expect($repeater->fresh()->class_name)->toBe('2 AKASIA');
    expect($transfer->fresh()->status)->toBe('transferred');
    expect($transfer->fresh()->class_name)->toBe('3 AKASIA');
    $this->assertDatabaseHas('student_status_audits', ['student_id' => $transfer->id, 'new_status' => 'transferred']);
    $this->assertDatabaseCount('student_class_changes', 0);
});

it('blocks family changes with linked parents and leaves paid history alone', function () {
    $student = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $parent = User::factory()->create(['role' => 'parent']);
    ParentStudentLink::query()->create(['student_id' => $student->id, 'user_id' => $parent->id]);
    LegacyStudentPayment::query()->create(['student_id' => $student->id, 'student_no' => 'S1', 'family_code' => 'SCH-0001',
        'student_name' => 'FIRST PUPIL', 'source_year' => 2026, 'payment_reference' => 'REF1', 'amount_paid' => 80, 'payment_status' => 'paid']);
    $service = app(StudentRollover::class);
    $plan = $service->plan([['student_no' => 'S1', 'full_name' => 'FIRST PUPIL', 'family_code' => 'SCH-0002',
        'class_name' => '2 AKASIA', 'outcome' => 'active', 'override_reason' => '']], []);
    expect(implode(' ', $plan['errors']))->toContain('verified parent links');
    expect($plan['paid_history_unchanged'])->toBe(1);
    expect(ParentStudentLink::query()->count())->toBe(1);
    expect(LegacyStudentPayment::query()->count())->toBe(1);
});

it('is idempotent when a verified plan is applied twice', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $student = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $service = app(StudentRollover::class);
    $plan = $service->plan([
        ['student_no' => 'S1', 'full_name' => 'FIRST PUPIL', 'family_code' => 'SCH-0001', 'class_name' => '2 AKASIA', 'outcome' => 'active', 'override_reason' => ''],
        ['student_no' => 'SNEW', 'full_name' => 'NEW PUPIL', 'family_code' => 'SCH-0001', 'class_name' => '1 AKASIA', 'outcome' => 'active', 'override_reason' => ''],
    ], []);
    expect($plan['errors'])->toBeEmpty();
    $service->apply($plan, $admin->id);
    $again = $service->apply($plan, $admin->id);
    expect($again)->toBe(['created' => 0, 'updated' => 0]);
    expect(Student::query()->count())->toBe(2);
    $this->assertDatabaseCount('student_class_changes', 1);
    expect($student->fresh()->class_name)->toBe('2 AKASIA');
});

it('preserves an existing transfer record when transfer status is unchanged', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $student = rolloverStudent('S3', 'THIRD PUPIL', '3 AKASIA', 'SCH-0003');
    $student->update(['status' => Student::STATUS_TRANSFERRED, 'transferred_at' => now()->subDay(),
        'transferred_by' => $admin->id, 'transfer_note' => 'Earlier school transfer']);
    $original = $student->fresh()->transferred_at->toDateTimeString();
    $service = app(StudentRollover::class);
    $plan = $service->plan([['student_no' => 'S3', 'full_name' => 'THIRD PUPIL', 'family_code' => 'SCH-0003',
        'class_name' => '', 'outcome' => 'transferred', 'override_reason' => 'Confirmed existing transfer'],
        ['student_no' => 'S1', 'full_name' => 'FIRST PUPIL', 'family_code' => 'SCH-0001',
            'class_name' => '', 'outcome' => 'active', 'override_reason' => '']], []);
    expect($plan['errors'])->toBeEmpty();
    $service->apply($plan, $admin->id);
    expect($student->fresh()->transferred_at->toDateTimeString())->toBe($original);
    expect($student->fresh()->transfer_note)->toBe('Earlier school transfer');
    $this->assertDatabaseCount('student_status_audits', 0);
});

it('rejects a student changed after planning even when the global hash was checked earlier', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $student = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $service = app(StudentRollover::class);
    $plan = $service->plan([['student_no' => 'S1', 'full_name' => 'FIRST PUPIL', 'family_code' => 'SCH-0001',
        'class_name' => '2 AKASIA', 'outcome' => 'active', 'override_reason' => '']], []);
    $student->update(['status' => Student::STATUS_TRANSFERRED]);
    expect(fn () => $service->apply($plan, $admin->id))->toThrow(RuntimeException::class, 'Student changed after preview');
    expect($student->fresh()->status)->toBe(Student::STATUS_TRANSFERRED);
});

it('uses the configured future target year and its preceding source year', function () {
    config()->set('pibg.billing_year', 2028);
    $admin = User::factory()->create(['role' => 'system_admin']);
    $student = rolloverStudent('S1', 'FIRST PUPIL', '1 AKASIA', 'SCH-0001');
    $student->update(['billing_year' => 2027]);
    $csv = ['S1,FIRST PUPIL,SCH-0001,,active,'];
    $preview = $this->actingAs($admin)->post(route('teacher.reconcile.preview'), [
        'current_year' => 2028, 'current_year_csv' => rolloverCsv($csv),
    ]);
    $preview->assertOk()->assertSee('source year 2027')->assertSee('target year 2028')->assertSee('Apply 2028 rollover');
    preg_match('/name="preview_token" value="([^"]+)"/', $preview->getContent(), $match);
    $this->actingAs($admin)->post(route('teacher.reconcile.apply'), [
        'preview_token' => $match[1], 'current_year_csv' => rolloverCsv($csv),
        'confirm' => '1', 'backup_reference' => 'verified-backup-1',
    ])->assertRedirect();
    expect($student->fresh()->billing_year)->toBe(2028);
    $this->assertDatabaseHas('student_class_changes', ['student_id' => $student->id, 'reason' => '2028 rollover: ']);
});
