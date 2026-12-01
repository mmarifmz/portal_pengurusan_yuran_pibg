<?php

use App\Models\SiteSetting;
use App\Models\FamilyBilling;
use App\Models\Student;
use App\Models\User;
use Shetabit\Visitor\Middlewares\LogVisits;

beforeEach(function () {
    $this->withoutMiddleware(LogVisits::class);
});

it('uses configured school identity on public and login pages', function () {
    SiteSetting::setMany([
        'school_name' => 'Sekolah Contoh Jaya',
        'school_contact_email' => 'office@example.test',
        'school_contact_phone' => '01110000000',
    ]);

    $this->get(route('home'))->assertOk()->assertSee('Portal Sumbangan PIBG Sekolah Contoh Jaya')->assertSee('office@example.test');
    $this->get(route('parent.search'))->assertOk()->assertSee('Sumbangan PIBG Sekolah Contoh Jaya');
    $this->get(route('login'))->assertOk()->assertSee('Portal Sumbangan PIBG Sekolah Contoh Jaya');
});

it('uses the configured school code, billing year and rate when importing students', function () {
    config()->set('pibg.school_code', 'ABC');
    config()->set('pibg.billing_year', 2030);
    config()->set('pibg.annual_rate', 75);

    $admin = User::factory()->create(['role' => 'system_admin', 'email_verified_at' => now()]);

    $this->actingAs($admin)->post(route('students.import'), [
        'delimiter' => 'comma',
        'import_mode' => 'new',
        'bulk_rows' => 'Murid Contoh,1 Amanah',
    ])->assertRedirect();

    $student = Student::query()->where('full_name', 'Murid Contoh')->firstOrFail();
    expect($student->family_code)->toStartWith('ABC-')
        ->and($student->student_no)->toStartWith('ABC')
        ->and($student->billing_year)->toBe(2030)
        ->and((float) $student->annual_fee)->toBe(75.0);

    $this->actingAs($admin)->get(route('teacher.records'))->assertOk()->assertSee($student->family_code);
    $this->actingAs($admin)->post(route('billing.setup.current-year'))->assertRedirect();
    expect(FamilyBilling::query()->where('family_code', $student->family_code)->where('billing_year', 2030)->value('fee_amount'))->toEqual(75);

    $student->update(['parent_phone' => '01110000001']);
    $parent = User::factory()->create(['role' => 'parent', 'phone' => '01110000001']);
    $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->assertSee($student->family_code);
});
