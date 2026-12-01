<?php

use App\Jobs\SendQueuedWhatsAppMessage;
use App\Services\LegacyFamilyBillingImporter;
use App\Services\TeacherUserImportService;
use App\Services\WhatsAppTacSender;
use App\Models\AdminProvisionAudit;
use App\Models\FamilyBillingPhone;
use App\Models\ParentLoginAudit;
use App\Models\ParentLoginOtp;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsAppMessageQueue;
use App\Support\ParentPhone;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('billing:import-legacy-families {path : Full path to the legacy CSV file} {--legacy-year= : Billing year stored for the imported legacy rows} {--current-year= : Current-year student dataset used for matching} {--school-code= : School prefix used when converting old family ids} {--dry-run : Show the match report without writing family billing rows}', function (LegacyFamilyBillingImporter $importer) {
    $report = $importer->import(
        (string) $this->argument('path'),
        (int) ($this->option('legacy-year') ?: \App\Models\SiteSetting::billingYear() - 1),
        (int) ($this->option('current-year') ?: \App\Models\SiteSetting::billingYear()),
        (string) ($this->option('school-code') ?: \App\Models\SiteSetting::schoolCode()),
        (bool) $this->option('dry-run'),
    );

    $this->info('Legacy family billing import summary');
    $this->line('Processed rows: '.$report['processed_rows']);
    $this->line('Matched rows: '.$report['matched_rows']);
    $this->line('Unmatched rows: '.$report['unmatched_rows']);
    $this->line('Ambiguous rows: '.$report['ambiguous_rows']);
    $this->line('Matched by student code: '.$report['matched_by_student_code']);
    $this->line('Matched by family code + name: '.$report['matched_by_family_code_and_name']);
    $this->line('Matched by unique name only: '.$report['matched_by_unique_name_only']);
    $this->line('Billing rows upserted: '.$report['billing_rows_upserted']);

    if ($report['families'] !== []) {
        $this->newLine();
        $this->table(
            ['Family Code', 'Legacy Family', 'Fee', 'Paid', 'Status', 'Match Methods'],
            array_map(fn (array $row) => [
                $row['family_code'],
                $row['legacy_family_code'],
                number_format((float) $row['fee_amount'], 2),
                number_format((float) $row['paid_amount'], 2),
                $row['status'],
                $row['match_methods'],
            ], $report['families'])
        );
    }

    if ($report['unmatched'] !== []) {
        $this->warn('Unmatched rows:');
        foreach (array_slice($report['unmatched'], 0, 10) as $row) {
            $this->line('- '.implode(' | ', array_filter([
                $row['family_id'] ? 'family='.$row['family_id'] : null,
                $row['student_name'] ? 'name='.$row['student_name'] : null,
                $row['student_code'] ? 'student_code='.$row['student_code'] : null,
            ])));
        }
    }

    if ($report['ambiguous'] !== []) {
        $this->warn('Ambiguous rows:');
        foreach (array_slice($report['ambiguous'], 0, 10) as $row) {
            $this->line('- '.implode(' | ', array_filter([
                $row['family_id'] ? 'family='.$row['family_id'] : null,
                $row['student_name'] ? 'name='.$row['student_name'] : null,
                $row['student_code'] ? 'student_code='.$row['student_code'] : null,
            ])));
        }
    }

    if ($report['dry_run']) {
        $this->comment('Dry run only: no database rows were written.');
    }
})->purpose('Import last-year family billing history by matching against the current-year student dataset.');

Artisan::command('teachers:import
    {path : CSV path, for example storage/app/imports/teachers.csv}
    {--assign-class : Auto assign class based on the Class column}
    {--enable-wa : Enable WhatsApp notifications for eligible teachers after import}
    {--send-invite : Send or prepare teacher dashboard invites after import}', function (TeacherUserImportService $teacherUserImportService) {
    $path = trim((string) $this->argument('path'));
    $resolvedPath = str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);

    try {
        $summary = $teacherUserImportService->import($resolvedPath, [
            'assign_class' => (bool) $this->option('assign-class'),
            'enable_whatsapp' => (bool) $this->option('enable-wa'),
            'send_invite' => (bool) $this->option('send-invite'),
        ], null, basename($resolvedPath));
    } catch (\Throwable $exception) {
        $this->error($exception->getMessage());

        return self::FAILURE;
    }

    $this->info('Teacher import summary');
    $this->line('Filename: '.$summary['filename']);
    $this->line('Total rows: '.$summary['total_rows']);
    $this->line('Created: '.$summary['created']);
    $this->line('Updated: '.$summary['updated']);
    $this->line('Assigned to class: '.$summary['assigned_to_class']);
    $this->line('No class matched: '.$summary['no_class_matched']);
    $this->line('Class assignment skipped: '.$summary['class_assignment_skipped']);
    $this->line('Duplicate emails updated: '.$summary['duplicate_emails_updated']);
    $this->line('WhatsApp enabled: '.$summary['whatsapp_enabled']);
    $this->line('Invite sent: '.$summary['invite_sent']);
    $this->line('Invite manual: '.$summary['invite_manual']);
    $this->line('Failed rows: '.$summary['failed_rows_count']);

    if ($summary['warnings'] !== []) {
        $this->newLine();
        $this->warn('Warnings:');

        foreach ($summary['warnings'] as $warning) {
            $this->line('- '.$warning);
        }
    }

    if ($summary['manual_invites'] !== []) {
        $this->newLine();
        $this->warn('Manual invite messages:');

        foreach ($summary['manual_invites'] as $invite) {
            $this->line('--- '.$invite['name'].' / '.$invite['phone'].' ---');
            $this->line($invite['message']);
            $this->newLine();
        }
    }

    if ($summary['failed_rows'] !== []) {
        $this->newLine();
        $this->warn('Failed rows:');

        foreach ($summary['failed_rows'] as $row) {
            $this->line(sprintf(
                '- Row %s | %s | %s',
                $row['row_number'] ?? '?',
                $row['email'] ?? 'no-email',
                $row['error'] ?? 'Unknown error'
            ));
        }
    }

    return self::SUCCESS;
})->purpose('Import teacher users from CSV with optional class assignment, WhatsApp enablement, and dashboard invites.');

Artisan::command('whatsapp:process-queue {--limit=20 : Maximum number of pending WhatsApp messages to process}', function () {
    $limit = max(1, (int) $this->option('limit'));

    $messages = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_PENDING)
        ->where(function ($query): void {
            $query->whereNull('scheduled_at')
                ->orWhere('scheduled_at', '<=', now());
        })
        ->orderByRaw('COALESCE(scheduled_at, queued_at) asc')
        ->orderBy('id')
        ->limit($limit)
        ->get(['id', 'class_name', 'recipient_name', 'message_part']);

    if ($messages->isEmpty()) {
        $this->comment('No pending WhatsApp queue messages to process.');

        return self::SUCCESS;
    }

    foreach ($messages as $message) {
        try {
            SendQueuedWhatsAppMessage::dispatchSync($message->id);
            $this->line(sprintf(
                'Processed queue message #%d for %s (%s).',
                $message->id,
                $message->class_name,
                $message->message_part
            ));
        } catch (\Throwable $exception) {
            $this->error(sprintf(
                'Failed queue message #%d for %s: %s',
                $message->id,
                $message->class_name,
                $exception->getMessage()
            ));
        }
    }

    return self::SUCCESS;
})->purpose('Process pending WhatsApp queue messages for class payment reports.');

Artisan::command('whatsapp:queue-status {--show=10 : Number of recent rows to show} {--stuck-minutes=15 : Mark sending rows older than this as stuck}', function () {
    $show = max(1, (int) $this->option('show'));
    $stuckMinutes = max(1, (int) $this->option('stuck-minutes'));
    $stuckCutoff = now()->subMinutes($stuckMinutes);

    $pendingQuery = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_PENDING);

    $readyPending = (clone $pendingQuery)
        ->where(function ($query): void {
            $query->whereNull('scheduled_at')
                ->orWhere('scheduled_at', '<=', now());
        })
        ->count();

    $deferredPending = (clone $pendingQuery)
        ->where('scheduled_at', '>', now())
        ->count();

    $sending = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_SENDING)
        ->count();

    $stuckSending = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_SENDING)
        ->where(function ($query) use ($stuckCutoff): void {
            $query->where('sending_at', '<=', $stuckCutoff)
                ->orWhere(function ($nested) use ($stuckCutoff): void {
                    $nested->whereNull('sending_at')
                        ->where('updated_at', '<=', $stuckCutoff);
                });
        })
        ->count();

    $sent = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_SENT)
        ->count();

    $failed = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_FAILED)
        ->count();

    $rateLimited = WhatsAppMessageQueue::query()
        ->where(function ($query): void {
            $query->where('error_message', 'like', '%Rate limited by Wasender%')
                ->orWhere('error_message', 'like', '%account protection%')
                ->orWhere('error_message', 'like', '%retry_after%');
        })
        ->count();

    $this->info('WhatsApp queue status');
    $this->line('Pending ready: '.$readyPending);
    $this->line('Pending deferred: '.$deferredPending);
    $this->line('Sending: '.$sending);
    $this->line('Stuck sending: '.$stuckSending);
    $this->line('Sent: '.$sent);
    $this->line('Failed: '.$failed);
    $this->line('Rate-limited rows: '.$rateLimited);

    $recentFailed = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_FAILED)
        ->latest('failed_at')
        ->limit($show)
        ->get(['id', 'queue_batch_id', 'class_name', 'recipient_phone', 'message_part', 'failed_at', 'error_message']);

    if ($recentFailed->isNotEmpty()) {
        $this->newLine();
        $this->warn('Recent failed rows');
        $this->table(
            ['ID', 'Batch', 'Class', 'Phone', 'Part', 'Failed At', 'Error'],
            $recentFailed->map(fn (WhatsAppMessageQueue $message): array => [
                $message->id,
                $message->queue_batch_id,
                $message->class_name,
                $message->recipient_phone,
                $message->message_part,
                optional($message->failed_at)->format('Y-m-d H:i:s') ?: '-',
                mb_strimwidth((string) ($message->error_message ?? '-'), 0, 100, '...'),
            ])->all()
        );
    }

    $recentDeferred = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_PENDING)
        ->where('scheduled_at', '>', now())
        ->orderBy('scheduled_at')
        ->limit($show)
        ->get(['id', 'queue_batch_id', 'class_name', 'recipient_phone', 'message_part', 'scheduled_at', 'error_message']);

    if ($recentDeferred->isNotEmpty()) {
        $this->newLine();
        $this->warn('Deferred pending rows');
        $this->table(
            ['ID', 'Batch', 'Class', 'Phone', 'Part', 'Next Try At', 'Reason'],
            $recentDeferred->map(fn (WhatsAppMessageQueue $message): array => [
                $message->id,
                $message->queue_batch_id,
                $message->class_name,
                $message->recipient_phone,
                $message->message_part,
                optional($message->scheduled_at)->format('Y-m-d H:i:s') ?: '-',
                mb_strimwidth((string) ($message->error_message ?? '-'), 0, 100, '...'),
            ])->all()
        );
    }

    return self::SUCCESS;
})->purpose('Show WhatsApp queue counts, failed rows, and deferred retry rows.');

Artisan::command('whatsapp:retry-failed {--limit=20 : Maximum failed rows to reset} {--batch-id= : Only retry one queue batch} {--rate-limited-only : Retry only Wasender rate-limited failures} {--dry-run : Show failed rows without resetting them}', function () {
    $limit = max(1, (int) $this->option('limit'));
    $retrySpacingSeconds = max(1, (int) config('whatsapp.send_interval_seconds', 20));

    $query = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_FAILED);

    $batchId = trim((string) $this->option('batch-id'));
    if ($batchId !== '') {
        $query->where('queue_batch_id', $batchId);
    }

    if ((bool) $this->option('rate-limited-only')) {
        $query->where(function ($nested): void {
            $nested->where('error_message', 'like', '%Rate limited by Wasender%')
                ->orWhere('error_message', 'like', '%account protection%')
                ->orWhere('error_message', 'like', '%retry_after%');
        });
    }

    $messages = $query
        ->orderBy('failed_at')
        ->limit($limit)
        ->get(['id', 'queue_batch_id', 'class_name', 'recipient_phone', 'message_part', 'failed_at', 'error_message']);

    if ($messages->isEmpty()) {
        $this->comment('No failed WhatsApp queue rows matched the retry filters.');

        return self::SUCCESS;
    }

    $this->table(
        ['ID', 'Batch', 'Class', 'Phone', 'Part', 'Failed At', 'Error'],
        $messages->map(fn (WhatsAppMessageQueue $message): array => [
            $message->id,
            $message->queue_batch_id,
            $message->class_name,
            $message->recipient_phone,
            $message->message_part,
            optional($message->failed_at)->format('Y-m-d H:i:s') ?: '-',
            mb_strimwidth((string) ($message->error_message ?? '-'), 0, 100, '...'),
        ])->all()
    );

    if ((bool) $this->option('dry-run')) {
        $this->comment('Dry run only: no rows were reset.');

        return self::SUCCESS;
    }

    $baseQueuedAt = now();

    foreach ($messages as $index => $message) {
        $message->forceFill([
            'status' => WhatsAppMessageQueue::STATUS_PENDING,
            'scheduled_at' => $baseQueuedAt->copy()->addSeconds($index * $retrySpacingSeconds),
            'sending_at' => null,
            'failed_at' => null,
            'error_message' => null,
        ])->save();
    }

    $this->info('Reset '.$messages->count().' failed WhatsApp queue rows back to pending.');

    return self::SUCCESS;
})->purpose('Reset failed WhatsApp queue rows back to pending, with optional rate-limit filtering.');

Artisan::command('whatsapp:retry-stuck {--minutes=15 : Treat sending rows older than this as stuck} {--limit=20 : Maximum stuck rows to reset} {--dry-run : Show stuck rows without resetting them}', function () {
    $minutes = max(1, (int) $this->option('minutes'));
    $limit = max(1, (int) $this->option('limit'));
    $retrySpacingSeconds = max(1, (int) config('whatsapp.send_interval_seconds', 20));
    $cutoff = now()->subMinutes($minutes);

    $messages = WhatsAppMessageQueue::query()
        ->where('status', WhatsAppMessageQueue::STATUS_SENDING)
        ->where(function ($query) use ($cutoff): void {
            $query->where('sending_at', '<=', $cutoff)
                ->orWhere(function ($nested) use ($cutoff): void {
                    $nested->whereNull('sending_at')
                        ->where('updated_at', '<=', $cutoff);
                });
        })
        ->orderBy('sending_at')
        ->limit($limit)
        ->get(['id', 'queue_batch_id', 'class_name', 'recipient_phone', 'message_part', 'sending_at', 'updated_at']);

    if ($messages->isEmpty()) {
        $this->comment('No stuck WhatsApp queue rows were found.');

        return self::SUCCESS;
    }

    $this->table(
        ['ID', 'Batch', 'Class', 'Phone', 'Part', 'Sending At', 'Updated At'],
        $messages->map(fn (WhatsAppMessageQueue $message): array => [
            $message->id,
            $message->queue_batch_id,
            $message->class_name,
            $message->recipient_phone,
            $message->message_part,
            optional($message->sending_at)->format('Y-m-d H:i:s') ?: '-',
            optional($message->updated_at)->format('Y-m-d H:i:s') ?: '-',
        ])->all()
    );

    if ((bool) $this->option('dry-run')) {
        $this->comment('Dry run only: no rows were reset.');

        return self::SUCCESS;
    }

    $baseQueuedAt = now();

    foreach ($messages as $index => $message) {
        $message->forceFill([
            'status' => WhatsAppMessageQueue::STATUS_PENDING,
            'scheduled_at' => $baseQueuedAt->copy()->addSeconds($index * $retrySpacingSeconds),
            'sending_at' => null,
            'failed_at' => null,
            'error_message' => 'Recovered from stuck sending state via artisan retry command.',
        ])->save();
    }

    $this->info('Reset '.$messages->count().' stuck WhatsApp queue rows back to pending.');

    return self::SUCCESS;
})->purpose('Reset stale sending WhatsApp queue rows back to pending.');

Schedule::command('whatsapp:process-queue --limit=1')
    ->everyTenSeconds()
    ->withoutOverlapping(2);

Artisan::command('system:admin:provision
    {--name= : Name for the admin account}
    {--email= : Email for the admin account}
    {--password= : Password for the admin account}
    {--approver-email= : Existing system_admin/system_installer email}
    {--approver-password= : Existing system_admin/system_installer password}
    {--installer-secret= : Bootstrap secret when no privileged user exists}', function () {
    $name = trim((string) ($this->option('name') ?? ''));
    $email = mb_strtolower(trim((string) ($this->option('email') ?? '')));
    $password = (string) ($this->option('password') ?? '');
    $approverEmail = mb_strtolower(trim((string) ($this->option('approver-email') ?? '')));
    $approverPassword = (string) ($this->option('approver-password') ?? '');
    $installerSecretInput = (string) ($this->option('installer-secret') ?? '');

    if ($name === '') {
        $name = trim((string) $this->ask('New admin name'));
    }

    if ($email === '') {
        $email = mb_strtolower(trim((string) $this->ask('New admin email')));
    }

    if ($password === '') {
        $password = (string) $this->secret('New admin password (min 8 chars)');
    }

    if ($name === '' || $email === '' || $password === '') {
        $this->error('Name, email, and password are required.');
        return self::FAILURE;
    }

    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Invalid email format.');
        return self::FAILURE;
    }

    if (mb_strlen($password) < 8) {
        $this->error('Password must be at least 8 characters.');
        return self::FAILURE;
    }

    $privilegedRoles = ['system_admin', 'system_installer'];
    $privilegedExists = User::query()->whereIn('role', $privilegedRoles)->exists();
    $approver = null;
    $approvalMethod = 'installer_secret';

    if ($privilegedExists) {
        if ($approverEmail === '') {
            $approverEmail = mb_strtolower(trim((string) $this->ask('Approver email (system_admin/system_installer)')));
        }

        if ($approverPassword === '') {
            $approverPassword = (string) $this->secret('Approver password');
        }

        $approver = User::query()
            ->whereIn('role', $privilegedRoles)
            ->whereRaw('LOWER(email) = ?', [$approverEmail])
            ->first();

        if (! $approver || ! Hash::check($approverPassword, (string) $approver->password)) {
            $this->error('Authorization failed. Approver credentials are invalid.');
            return self::FAILURE;
        }

        $approvalMethod = 'privileged_credentials';
    } else {
        $configuredInstallerSecret = (string) config('services.system_installer_secret', '');
        if ($configuredInstallerSecret === '') {
            $this->error('SYSTEM_INSTALLER_SECRET is not configured. Bootstrap not allowed.');
            return self::FAILURE;
        }

        if ($installerSecretInput === '') {
            $installerSecretInput = (string) $this->secret('Installer secret');
        }

        if (! hash_equals($configuredInstallerSecret, $installerSecretInput)) {
            $this->error('Installer secret is invalid.');
            return self::FAILURE;
        }
    }

    $target = User::query()
        ->whereRaw('LOWER(email) = ?', [$email])
        ->first();

    $previousRole = $target?->role;
    $isCreate = $target === null;
    if (! $target) {
        $target = new User();
    }

    $target->name = $name;
    $target->email = $email;
    $target->role = 'system_admin';
    $target->class_name = null;
    $target->password = $password;
    $target->email_verified_at ??= now();
    $target->save();

    $provisionAction = $isCreate
        ? 'created_system_admin'
        : ($previousRole === 'system_admin'
            ? 'updated_system_admin'
            : 'promoted_to_system_admin');

    AdminProvisionAudit::create([
        'approver_user_id' => $approver?->id,
        'approver_email' => $approver?->email,
        'approval_method' => $approvalMethod,
        'target_user_id' => $target->id,
        'target_email' => $target->email,
        'target_name' => $target->name,
        'provision_action' => $provisionAction,
        'metadata' => [
            'previous_role' => $previousRole,
            'new_role' => 'system_admin',
            'executed_via' => 'artisan',
        ],
    ]);

    $this->info($isCreate
        ? "System admin created: {$target->email}"
        : "User promoted/updated as system_admin: {$target->email}");

    return self::SUCCESS;
})->purpose('Provision or promote a system_admin account via CLI with privileged authorization.');

Artisan::command('user:create-system-admin
    {--name= : Name for the account}
    {--email= : Email for the account}
    {--password= : Password for the account (min 8 chars)}
    {--role=system_admin : Allowed: system_admin or system_installer}', function () {
    $name = trim((string) ($this->option('name') ?? ''));
    $email = mb_strtolower(trim((string) ($this->option('email') ?? '')));
    $password = (string) ($this->option('password') ?? '');
    $role = trim((string) ($this->option('role') ?? 'system_admin'));

    if ($name === '') {
        $name = trim((string) $this->ask('Name'));
    }

    if ($email === '') {
        $email = mb_strtolower(trim((string) $this->ask('Email')));
    }

    if ($password === '') {
        $password = (string) $this->secret('Password (min 8 chars)');
        $passwordConfirmation = (string) $this->secret('Confirm password');
        if (! hash_equals($password, $passwordConfirmation)) {
            $this->error('Password confirmation does not match.');

            return self::FAILURE;
        }
    }

    if ($role === '') {
        $role = (string) $this->choice('Role', ['system_admin', 'system_installer'], 'system_admin');
    }

    $allowedRoles = ['system_admin', 'system_installer'];
    if (! in_array($role, $allowedRoles, true)) {
        $this->error('Invalid role. Allowed: '.implode(', ', $allowedRoles));

        return self::FAILURE;
    }

    $validator = Validator::make([
        'name' => $name,
        'email' => $email,
        'password' => $password,
    ], [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'email', 'max:255'],
        'password' => ['required', 'string', 'min:8'],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return self::FAILURE;
    }

    $existing = User::query()
        ->whereRaw('LOWER(email) = ?', [$email])
        ->first();

    if ($existing) {
        $this->error("User already exists for {$email} (role: {$existing->role}). Use another email.");

        return self::FAILURE;
    }

    $user = User::query()->create([
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'role' => $role,
        'class_name' => null,
        'is_active' => true,
        'receive_whatsapp_notifications' => false,
        'email_verified_at' => now(),
    ]);

    $this->info("User created: {$user->email} ({$user->role})");
    $this->line('Login password is the one you entered for this command.');

    return self::SUCCESS;
})->purpose('Create a system admin account from CLI with interactive prompts and validation.');

Artisan::command('whatsapp:test
    {phone : Target phone number (e.g. 60123456789)}
    {--message= : Custom message text}
    {--tac : Send TAC template instead of custom message}
    {--family-code=TEST-FAMILY : Family code shown in TAC template}', function (WhatsAppTacSender $whatsAppTacSender) {
    $phone = trim((string) $this->argument('phone'));
    $message = trim((string) ($this->option('message') ?? ''));
    $sendTac = (bool) $this->option('tac');
    $familyCode = trim((string) ($this->option('family-code') ?? 'TEST-FAMILY'));

    if ($phone === '') {
        $this->error('Phone number is required.');

        return self::FAILURE;
    }

    try {
        $result = $sendTac
            ? $whatsAppTacSender->sendTac($phone, (string) random_int(100000, 999999), $familyCode !== '' ? $familyCode : 'TEST-FAMILY')
            : $whatsAppTacSender->sendMessage(
                $phone,
                $message !== '' ? $message : 'Ini mesej ujian WhatsApp dari Portal PIBG.'
            );
    } catch (\Throwable $exception) {
        $this->error('WhatsApp test failed: '.$exception->getMessage());

        return self::FAILURE;
    }

    $this->info('WhatsApp test sent.');
    $this->line('Provider: '.(string) ($result['provider'] ?? 'unknown'));
    $this->line('Status: '.(string) ($result['status'] ?? 'unknown'));
    $this->line('Message ID: '.(string) ($result['message_id'] ?? '-'));

    return self::SUCCESS;
})->purpose('Send a WhatsApp TAC/message test to verify provider delivery.');

Artisan::command('parent:test-reset
    {phone : Phone number to reset}
    {--clear-student-phone : Also clear this phone from students table}', function () {
    $phone = trim((string) $this->argument('phone'));
    $variants = ParentPhone::variants($phone);
    $normalized = ParentPhone::normalizeForMatch($phone);
    $clearStudentPhone = (bool) $this->option('clear-student-phone');

    if ($variants === [] || $normalized === '') {
        $this->error('Invalid phone format.');

        return self::FAILURE;
    }

    $summary = DB::transaction(function () use ($variants, $normalized, $clearStudentPhone): array {
        $otpDeleted = ParentLoginOtp::query()->whereIn('phone', $variants)->delete();
        $auditDeleted = ParentLoginAudit::query()
            ->whereIn('phone', $variants)
            ->orWhere('normalized_phone', $normalized)
            ->delete();
        $parentUsersDeleted = User::query()
            ->where('role', 'parent')
            ->whereIn('phone', $variants)
            ->delete();
        $familyPhonesDeleted = FamilyBillingPhone::query()
            ->where('normalized_phone', $normalized)
            ->orWhereIn('phone', $variants)
            ->delete();

        $studentsUpdated = 0;
        if ($clearStudentPhone) {
            $studentsUpdated = Student::query()
                ->whereIn('parent_phone', $variants)
                ->update(['parent_phone' => null]);
        }

        return [
            'otp_deleted' => $otpDeleted,
            'audit_deleted' => $auditDeleted,
            'parent_users_deleted' => $parentUsersDeleted,
            'family_phones_deleted' => $familyPhonesDeleted,
            'students_updated' => $studentsUpdated,
        ];
    });

    $this->info('Parent test reset completed.');
    $this->line(sprintf(
        'Parent users: %d | Family phones: %d | TAC logs: %d | Login logs: %d | Students cleared: %d',
        $summary['parent_users_deleted'],
        $summary['family_phones_deleted'],
        $summary['otp_deleted'],
        $summary['audit_deleted'],
        $summary['students_updated'],
    ));

    return self::SUCCESS;
})->purpose('Reset one phone for fresh parent onboarding tests.');

Artisan::command('parent:phone-correct
    {wrong_phone : Wrong/mistyped phone}
    {correct_phone : Correct phone}', function () {
    $wrongPhone = trim((string) $this->argument('wrong_phone'));
    $correctPhone = ParentPhone::sanitizeInput((string) $this->argument('correct_phone'));

    $fromVariants = ParentPhone::variants($wrongPhone);
    $fromNormalized = ParentPhone::normalizeForMatch($wrongPhone);
    $toNormalized = ParentPhone::normalizeForMatch($correctPhone);

    if ($fromVariants === [] || $fromNormalized === '' || $toNormalized === '') {
        $this->error('Invalid phone format.');

        return self::FAILURE;
    }

    if ($fromNormalized === $toNormalized) {
        $this->error('Wrong phone and corrected phone are the same after normalization.');

        return self::FAILURE;
    }

    $targetExists = User::query()
        ->where('role', 'parent')
        ->whereIn('phone', ParentPhone::variants($correctPhone))
        ->exists();

    if ($targetExists) {
        $this->error('Correct phone already exists on a parent account. Merge manually to avoid conflict.');

        return self::FAILURE;
    }

    $summary = DB::transaction(function () use ($fromVariants, $fromNormalized, $correctPhone, $toNormalized): array {
        $parentUsersUpdated = User::query()
            ->where('role', 'parent')
            ->whereIn('phone', $fromVariants)
            ->update(['phone' => $correctPhone]);

        $studentsUpdated = Student::query()
            ->whereIn('parent_phone', $fromVariants)
            ->update(['parent_phone' => $correctPhone]);

        $otpUpdated = ParentLoginOtp::query()
            ->whereIn('phone', $fromVariants)
            ->update(['phone' => $correctPhone]);

        $auditUpdated = ParentLoginAudit::query()
            ->where(function ($query) use ($fromVariants, $fromNormalized): void {
                $query->whereIn('phone', $fromVariants)
                    ->orWhere('normalized_phone', $fromNormalized);
            })
            ->update([
                'phone' => $correctPhone,
                'normalized_phone' => $toNormalized,
            ]);

        $familyPhoneUpdated = 0;
        $familyPhoneDeleted = 0;
        $rows = FamilyBillingPhone::query()
            ->where(function ($query) use ($fromVariants, $fromNormalized): void {
                $query->whereIn('phone', $fromVariants)
                    ->orWhere('normalized_phone', $fromNormalized);
            })
            ->get();

        foreach ($rows as $row) {
            $existsTarget = FamilyBillingPhone::query()
                ->where('family_billing_id', $row->family_billing_id)
                ->where('normalized_phone', $toNormalized)
                ->where('id', '!=', $row->id)
                ->exists();

            if ($existsTarget) {
                $row->delete();
                $familyPhoneDeleted++;
                continue;
            }

            $row->forceFill([
                'phone' => $correctPhone,
                'normalized_phone' => $toNormalized,
            ])->save();
            $familyPhoneUpdated++;
        }

        return [
            'parent_users_updated' => $parentUsersUpdated,
            'students_updated' => $studentsUpdated,
            'otp_updated' => $otpUpdated,
            'audit_updated' => $auditUpdated,
            'family_phone_updated' => $familyPhoneUpdated,
            'family_phone_deleted' => $familyPhoneDeleted,
        ];
    });

    $this->info('Parent phone correction completed.');
    $this->line(sprintf(
        'Parent users: %d | Students: %d | TAC logs: %d | Login logs: %d | Family phones updated: %d | Duplicates removed: %d',
        $summary['parent_users_updated'],
        $summary['students_updated'],
        $summary['otp_updated'],
        $summary['audit_updated'],
        $summary['family_phone_updated'],
        $summary['family_phone_deleted'],
    ));

    return self::SUCCESS;
})->purpose('Correct mistyped parent phone across users, logs, students, and family phone records.');
