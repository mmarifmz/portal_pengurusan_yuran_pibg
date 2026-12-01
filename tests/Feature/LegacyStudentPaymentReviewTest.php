<?php

use App\Models\LegacyStudentPayment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Shetabit\Visitor\Middlewares\LogVisits;

beforeEach(function () {
    $this->withoutMiddleware(LogVisits::class);
    config()->set('pibg.billing_year', 2027);
    config()->set('pibg.annual_rate', 120);
});

function historyCsv(array $rows): UploadedFile
{
    return UploadedFile::fake()->createWithContent('history.csv', "student_no,full_name,family_code,class_name,payment_status,payment_reference,amount_due,amount_paid,paid_at,source_year\n".implode("\n", $rows)."\n");
}

function historyPupil(): Student
{
    return Student::query()->create(['student_no' => 'S1', 'full_name' => 'FIRST PUPIL', 'family_code' => 'SCH-0001',
        'class_name' => '1 AKASIA', 'status' => 'active', 'billing_year' => 2026, 'paid_amount' => 20]);
}

it('previews without writes, imports only matched dated rows, and is idempotent', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $student = historyPupil();
    $row = ['S1,FIRST PUPIL,SCH-0001,1 AKASIA,paid,REF-1,100,80,2026-06-01,2026'];
    $preview = $this->actingAs($admin)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv($row)]);
    $preview->assertOk()->assertSee('New paid rows: 1');
    $this->assertDatabaseCount('legacy_student_payments', 0);
    $this->assertDatabaseCount('family_billings', 0);
    preg_match('/name="preview_token" value="([^"]+)"/', $preview->getContent(), $match);
    $this->actingAs($admin)->post(route('teacher.reconcile.history.apply'), [
        'preview_token' => $match[1], 'payment_csv' => historyCsv($row), 'confirm' => '1', 'backup_reference' => 'verified-backup-1',
    ])->assertRedirect();
    $this->assertDatabaseHas('legacy_student_payments', ['student_id' => $student->id, 'source_year' => 2026, 'payment_reference' => 'REF-1', 'amount_paid' => 80]);
    expect((float) $student->fresh()->paid_amount)->toBe(20.0);
    $this->assertDatabaseCount('family_billings', 0);
    $again = $this->actingAs($admin)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv($row)]);
    $again->assertOk()->assertSee('already imported: 1');
    preg_match('/name="preview_token" value="([^"]+)"/', $again->getContent(), $newMatch);
    $this->actingAs($admin)->post(route('teacher.reconcile.history.apply'), [
        'preview_token' => $newMatch[1], 'payment_csv' => historyCsv($row), 'confirm' => '1', 'backup_reference' => 'verified-backup-1',
    ])->assertRedirect();
    $this->assertDatabaseCount('legacy_student_payments', 1);
});

it('blocks unmatched, undated and conflicting paid rows without importing valid peers', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    historyPupil();
    $rows = [
        'S1,FIRST PUPIL,SCH-0001,1 AKASIA,paid,GOOD,100,80,2026-06-01,2026',
        'UNKNOWN,OTHER PUPIL,SCH-0002,1 AKASIA,paid,BAD,100,50,2026-06-01,2026',
        'S1,FIRST PUPIL,SCH-0001,1 AKASIA,paid,NODATE,100,80,,2026',
    ];
    $preview = $this->actingAs($admin)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv($rows)]);
    $preview->assertOk()->assertSee('Import blocked')->assertSee('missing or ambiguous')->assertSee('valid paid_at');
    $preview->assertDontSee('Import reviewed paid history');
    $this->assertDatabaseCount('legacy_student_payments', 0);
    LegacyStudentPayment::query()->create(['student_id' => 1, 'student_no' => 'S1', 'student_name' => 'FIRST PUPIL',
        'family_code' => 'SCH-0001', 'source_year' => 2026, 'payment_reference' => 'GOOD', 'amount_paid' => 20,
        'amount_due' => 100, 'payment_status' => 'paid', 'paid_at' => '2026-06-01']);
    $conflict = $this->actingAs($admin)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv([$rows[0]])]);
    $conflict->assertOk()->assertSee('existing paid history differs');
    expect((float) LegacyStudentPayment::query()->first()->amount_paid)->toBe(20.0);
});

it('requires admin identity, intact token and unchanged data for payment apply', function () {
    $admin = User::factory()->create(['role' => 'system_admin']);
    $other = User::factory()->create(['role' => 'system_admin']);
    $parent = User::factory()->create(['role' => 'parent']);
    $student = historyPupil();
    $row = ['S1,FIRST PUPIL,SCH-0001,1 AKASIA,paid,REF-1,100,80,2026-06-01,2026'];
    $this->actingAs($parent)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv($row)])->assertForbidden();
    $preview = $this->actingAs($admin)->post(route('teacher.reconcile.history.preview'), ['payment_csv' => historyCsv($row)]);
    preg_match('/name="preview_token" value="([^"]+)"/', $preview->getContent(), $match);
    $apply = ['preview_token' => $match[1], 'payment_csv' => historyCsv($row), 'confirm' => '1', 'backup_reference' => 'verified-backup-1'];
    $this->actingAs($other)->post(route('teacher.reconcile.history.apply'), $apply)->assertSessionHasErrors('preview_token');
    $student->update(['family_code' => 'SCH-CHANGED']);
    $apply['payment_csv'] = historyCsv($row);
    $this->actingAs($admin)->post(route('teacher.reconcile.history.apply'), $apply)->assertSessionHasErrors('preview_token');
    $this->assertDatabaseCount('legacy_student_payments', 0);
});
