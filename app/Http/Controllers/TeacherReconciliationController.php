<?php

namespace App\Http\Controllers;

use App\Models\SiteSetting;
use App\Services\StudentRollover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

class TeacherReconciliationController extends Controller
{
    public function index(): View
    {
        return view('teacher.reconcile', [
            'preview' => null,
            'previewToken' => null,
            'historyPreview' => null,
            'historyToken' => null,
        ]);
    }

    public function preview(Request $request, StudentRollover $rollover): View
    {
        $validated = $request->validate([
            'current_year_csv' => ['required', 'file', 'mimes:csv,txt'],
            'current_year' => ['required', 'integer', 'min:2027', 'max:2100'],
        ]);
        $year = (int) $validated['current_year'];
        $path = $request->file('current_year_csv')->getRealPath();
        [$rows, $parseErrors] = $rollover->readRoster($path);
        $preview = $rollover->plan($rows, $parseErrors, $year);
        $payload = ['admin' => $request->user()->id, 'year' => $year, 'expires' => now()->addMinutes(10)->timestamp,
            'roster_hash' => hash_file('sha256', $path), 'database_hash' => $rollover->fingerprint()];
        $encoded = base64_encode(json_encode($payload));
        $previewToken = $encoded.'.'.hash_hmac('sha256', $encoded, (string) config('app.key'));

        return view('teacher.reconcile', [
            'preview' => $preview,
            'previewToken' => $previewToken,
            'historyPreview' => null,
            'historyToken' => null,
        ]);
    }

    public function apply(Request $request, StudentRollover $rollover): RedirectResponse
    {
        $validated = $request->validate([
            'preview_token' => ['required', 'string'],
            'current_year_csv' => ['required', 'file', 'mimes:csv,txt'],
            'confirm' => ['required', 'accepted'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
        ]);
        $parts = explode('.', $validated['preview_token'], 2);
        $validSignature = count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[0], (string) config('app.key')), $parts[1]);
        $payload = $validSignature ? json_decode(base64_decode($parts[0], true) ?: '', true) : null;
        $path = $request->file('current_year_csv')->getRealPath();
        if (! is_array($payload) || ($payload['admin'] ?? null) !== $request->user()->id || ($payload['year'] ?? null) !== SiteSetting::billingYear()
            || ($payload['expires'] ?? 0) < now()->timestamp || ! hash_equals((string) ($payload['roster_hash'] ?? ''), hash_file('sha256', $path))
            || ! hash_equals((string) ($payload['database_hash'] ?? ''), $rollover->fingerprint())) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => 'Preview expired or data changed. Preview the roster again.']);
        }
        [$rows, $parseErrors] = $rollover->readRoster($path);
        $plan = $rollover->plan($rows, $parseErrors, (int) $payload['year']);
        if ($plan['errors']) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => 'Rollover conflicts remain. Preview again.']);
        }
        try {
            $result = $rollover->apply($plan, $request->user()->id, $payload['database_hash']);
        } catch (\RuntimeException $exception) {
            return to_route('teacher.reconcile.index')->withErrors(['preview_token' => $exception->getMessage()]);
        }

        logger()->info('student_rollover.applied', [
            'admin_id' => $request->user()->id,
            'year' => $payload['year'],
            'created' => $result['created'],
            'updated' => $result['updated'],
            'backup_reference' => $validated['backup_reference'],
        ]);

        return to_route('teacher.reconcile.index')->with('status', "{$payload['year']} rollover applied: {$result['created']} created, {$result['updated']} updated. No bills or payment history were changed. Backup reference: {$validated['backup_reference']}.");
    }

    public function backupIndex(): View
    {
        return view('system.backups', [
            'backupFiles' => $this->listBackupFiles(),
        ]);
    }

    public function createBackup(): RedirectResponse
    {
        $backupResult = $this->createMysqlBackupFile();
        if (! $backupResult['ok']) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => (string) ($backupResult['error'] ?? 'Backup failed.')]);
        }

        return redirect()
            ->route('system.backups.index')
            ->with('status', 'Backup created: '.$backupResult['file_name']);
    }

    public function uploadBackup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'backup_file' => ['required', 'file', 'max:204800'], // 200MB
        ]);

        $file = $validated['backup_file'];
        $originalName = (string) $file->getClientOriginalName();
        $lowerOriginal = strtolower($originalName);

        $isSqlGz = str_ends_with($lowerOriginal, '.sql.gz');
        $isSql = str_ends_with($lowerOriginal, '.sql');

        if (! $isSqlGz && ! $isSql) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Upload failed: only .sql or .sql.gz files are allowed.']);
        }

        $rawContent = file_get_contents($file->getRealPath());
        if (! is_string($rawContent) || trim($rawContent) === '') {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Upload failed: file content is empty.']);
        }

        if ($isSqlGz) {
            $decoded = gzdecode($rawContent);
            if ($decoded === false || trim($decoded) === '') {
                return redirect()
                    ->route('system.backups.index')
                    ->withErrors(['backup' => 'Upload failed: .sql.gz file cannot be decoded.']);
            }
            $sql = (string) $decoded;
        } else {
            $sql = $rawContent;
        }

        $connection = $this->mysqlConnectionDetails();
        if (($connection['ok'] ?? false) !== true) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => (string) ($connection['error'] ?? 'Database credentials are incomplete.')]);
        }

        $sqlCheck = $this->validateBackupSqlPayload($sql, (string) $connection['database']);
        if (! $sqlCheck['ok']) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Upload blocked: '.(string) $sqlCheck['error']]);
        }

        $fileName = $this->nextUploadedBackupFileName();
        Storage::disk('local')->put('backups/'.$fileName, gzencode($sql, 9) ?: $sql);

        return redirect()
            ->route('system.backups.index')
            ->with('status', 'Backup uploaded: '.$fileName.'. SQL checksum: '.substr((string) ($sqlCheck['sha256'] ?? ''), 0, 12));
    }

    public function restoreBackup(string $fileName): RedirectResponse
    {
        abort_unless($this->isValidBackupFileName($fileName), 404);

        $path = 'backups/'.$fileName;
        abort_unless(Storage::disk('local')->exists($path), 404);

        $connection = $this->mysqlConnectionDetails();
        if (($connection['ok'] ?? false) !== true) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => (string) ($connection['error'] ?? 'Database credentials are incomplete for rollback.')]);
        }

        $content = Storage::disk('local')->get($path);
        $sql = str_ends_with($fileName, '.gz') ? gzdecode($content) : $content;
        if ($sql === false || trim((string) $sql) === '') {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Rollback failed: unable to decode backup SQL.']);
        }

        $targetCheck = $this->validateRestoreTarget($connection);
        if (! $targetCheck['ok']) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => (string) $targetCheck['error']]);
        }

        $sqlCheck = $this->validateBackupSqlPayload((string) $sql, (string) $connection['database']);
        if (! $sqlCheck['ok']) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => (string) $sqlCheck['error']]);
        }

        // Safety net: create a restore-point backup before modifying the live DB.
        $safetyBackup = $this->createMysqlBackupFile();
        if (! $safetyBackup['ok']) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Rollback blocked: failed to create safety backup first. '.$safetyBackup['error']]);
        }

        $restore = new Process([
            'mysql',
            '--host='.(string) $connection['host'],
            '--port='.(string) $connection['port'],
            '--user='.(string) $connection['username'],
            '--default-character-set=utf8mb4',
            (string) $connection['database'],
        ], null, (string) $connection['password'] !== '' ? ['MYSQL_PWD' => (string) $connection['password']] : null);

        $restore->setInput((string) $sql);
        $restore->setTimeout(600);
        $restore->run();

        if (! $restore->isSuccessful()) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors([
                    'backup' => 'Rollback failed: '.trim($restore->getErrorOutput()).'. Safety backup kept as '.$safetyBackup['file_name'],
                ]);
        }

        logger()->info('backup.restore.completed', [
            'source_file' => $fileName,
            'target_connection' => (string) $connection['connection'],
            'target_database' => (string) $connection['database'],
            'sql_sha256' => (string) ($sqlCheck['sha256'] ?? ''),
            'safety_backup' => (string) $safetyBackup['file_name'],
        ]);

        return redirect()
            ->route('system.backups.index')
            ->with('status', 'Rollback completed from '.$fileName.'. Safety backup: '.$safetyBackup['file_name'].'. SQL checksum: '.substr((string) ($sqlCheck['sha256'] ?? ''), 0, 12));
    }

    public function downloadBackup(Request $request, string $fileName): Response
    {
        abort_unless($this->isValidBackupFileName($fileName), 404);

        $path = 'backups/'.$fileName;
        abort_unless(Storage::disk('local')->exists($path), 404);

        if ($request->string('format')->lower()->toString() === 'sql') {
            $content = Storage::disk('local')->get($path);
            $sql = str_ends_with($fileName, '.gz') ? gzdecode($content) : $content;
            abort_if($sql === false, 500, 'Unable to decode backup file.');

            $downloadName = str_ends_with($fileName, '.gz')
                ? substr($fileName, 0, -3)
                : $fileName;

            return response((string) $sql, 200, [
                'Content-Type' => 'application/sql; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$downloadName.'"',
            ]);
        }

        return Storage::disk('local')->download($path, $fileName, [
            'Content-Type' => 'application/gzip',
        ]);
    }

    public function deleteBackup(string $fileName): RedirectResponse
    {
        abort_unless($this->isValidBackupFileName($fileName), 404);

        $path = 'backups/'.$fileName;
        abort_unless(Storage::disk('local')->exists($path), 404);

        $deleted = Storage::disk('local')->delete($path);
        if (! $deleted) {
            return redirect()
                ->route('system.backups.index')
                ->withErrors(['backup' => 'Delete failed. Please try again.']);
        }

        return redirect()
            ->route('system.backups.index')
            ->with('status', "Backup deleted: {$fileName}");
    }

    private function listBackupFiles(): Collection
    {
        return collect(Storage::disk('local')->files('backups'))
            ->filter(function (string $path): bool {
                $name = basename($path);

                return $this->isValidBackupFileName($name);
            })
            ->map(function (string $path): array {
                return [
                    'name' => basename($path),
                    'size' => Storage::disk('local')->size($path),
                    'last_modified' => Storage::disk('local')->lastModified($path),
                ];
            })
            ->sortByDesc('last_modified')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $connection
     * @return array{ok: bool, error?: string}
     */
    private function validateRestoreTarget(array $connection): array
    {
        $environment = (string) app()->environment();
        $allowNonLocal = (bool) config('app.allow_non_local_backup_restore', false);

        if (! in_array($environment, ['local', 'testing'], true) && ! $allowNonLocal) {
            return [
                'ok' => false,
                'error' => 'Rollback blocked: allowed only in local/testing environment. Set APP_ALLOW_NON_LOCAL_BACKUP_RESTORE=true to override.',
            ];
        }

        $database = trim((string) ($connection['database'] ?? ''));
        if ($database === '') {
            return [
                'ok' => false,
                'error' => 'Rollback blocked: target database name is empty.',
            ];
        }

        return ['ok' => true];
    }

    /**
     * @return array{ok: bool, error?: string, sha256?: string}
     */
    private function validateBackupSqlPayload(string $sql, string $expectedDatabase): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'Rollback blocked: SQL payload is empty.'];
        }

        if (strlen($trimmed) < 1024) {
            return ['ok' => false, 'error' => 'Rollback blocked: backup SQL looks too small (<1KB).'];
        }

        $forbiddenPatterns = [
            '/\bDROP\s+DATABASE\b/i' => 'DROP DATABASE',
            '/\bCREATE\s+DATABASE\b/i' => 'CREATE DATABASE',
            '/\bALTER\s+USER\b/i' => 'ALTER USER',
            '/\bCREATE\s+USER\b/i' => 'CREATE USER',
            '/\bGRANT\b/i' => 'GRANT',
            '/\bREVOKE\b/i' => 'REVOKE',
            '/\bFLUSH\s+PRIVILEGES\b/i' => 'FLUSH PRIVILEGES',
            '/\bSET\s+GLOBAL\b/i' => 'SET GLOBAL',
        ];

        foreach ($forbiddenPatterns as $pattern => $label) {
            if (preg_match($pattern, $trimmed) === 1) {
                return [
                    'ok' => false,
                    'error' => "Rollback blocked: backup contains forbidden statement ({$label}).",
                ];
            }
        }

        if (preg_match('/\bUSE\s+`?([A-Za-z0-9_\-]+)`?\s*;/i', $trimmed, $matches) === 1) {
            $backupDatabase = strtolower((string) ($matches[1] ?? ''));
            if ($backupDatabase !== '' && strtolower($expectedDatabase) !== $backupDatabase) {
                return [
                    'ok' => false,
                    'error' => "Rollback blocked: backup targets database '{$backupDatabase}', expected '{$expectedDatabase}'.",
                ];
            }
        }

        $requiredTables = [
            'users',
            'students',
            'family_billings',
            'family_payment_transactions',
        ];

        foreach ($requiredTables as $table) {
            $hasCreate = preg_match('/CREATE\s+TABLE\s+`?'.preg_quote($table, '/').'`?/i', $trimmed) === 1;
            $hasInsert = preg_match('/INSERT\s+INTO\s+`?'.preg_quote($table, '/').'`?/i', $trimmed) === 1;

            if (! $hasCreate && ! $hasInsert) {
                return [
                    'ok' => false,
                    'error' => "Rollback blocked: backup missing expected table '{$table}'.",
                ];
            }
        }

        $statementCount = substr_count($trimmed, ';');
        if ($statementCount < 20) {
            return [
                'ok' => false,
                'error' => 'Rollback blocked: backup has too few SQL statements to be a valid full dump.',
            ];
        }

        return [
            'ok' => true,
            'sha256' => hash('sha256', $trimmed),
        ];
    }

    /**
     * @return array{ok: bool, error?: string, connection?: string, database?: string, username?: string, password?: string, host?: string, port?: string}
     */
    private function mysqlConnectionDetails(): array
    {
        $connection = (string) config('database.default');
        $db = (array) config("database.connections.{$connection}");
        $driver = (string) ($db['driver'] ?? '');

        if ($driver !== 'mysql') {
            return [
                'ok' => false,
                'error' => "Rollback supports MySQL only. Current driver: {$driver}.",
            ];
        }

        $database = (string) ($db['database'] ?? '');
        $username = (string) ($db['username'] ?? '');
        $password = (string) ($db['password'] ?? '');
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $port = (string) ($db['port'] ?? '3306');

        if ($database === '' || $username === '') {
            return [
                'ok' => false,
                'error' => 'Database credentials are incomplete for backup/rollback.',
            ];
        }

        return [
            'ok' => true,
            'connection' => $connection,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'host' => $host,
            'port' => $port,
        ];
    }

    /**
     * @return array{ok: bool, file_name?: string, error?: string}
     */
    private function createMysqlBackupFile(): array
    {
        $connection = $this->mysqlConnectionDetails();
        if (($connection['ok'] ?? false) !== true) {
            return [
                'ok' => false,
                'error' => (string) ($connection['error'] ?? 'Database credentials are incomplete for backup.'),
            ];
        }

        $fileName = sprintf('pibg-backup-%s.sql.gz', now()->format('Ymd-His'));
        $relativePath = 'backups/'.$fileName;

        $process = new Process([
            'mysqldump',
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--host='.(string) $connection['host'],
            '--port='.(string) $connection['port'],
            '--user='.(string) $connection['username'],
            (string) $connection['database'],
        ], null, (string) $connection['password'] !== '' ? ['MYSQL_PWD' => (string) $connection['password']] : null);

        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            return [
                'ok' => false,
                'error' => 'Backup failed: '.trim($process->getErrorOutput()),
            ];
        }

        $sql = $process->getOutput();
        if (trim($sql) === '') {
            return [
                'ok' => false,
                'error' => 'Backup failed: mysqldump returned empty output.',
            ];
        }

        Storage::disk('local')->put($relativePath, gzencode($sql, 9) ?: $sql);

        return [
            'ok' => true,
            'file_name' => $fileName,
        ];
    }

    private function nextUploadedBackupFileName(): string
    {
        $disk = Storage::disk('local');
        $cursor = now();

        do {
            $fileName = 'pibg-backup-'.$cursor->format('Ymd-His').'.sql.gz';
            $cursor = $cursor->copy()->addSecond();
        } while ($disk->exists('backups/'.$fileName));

        return $fileName;
    }

    private function isValidBackupFileName(string $fileName): bool
    {
        return preg_match('/^pibg-backup-\d{8}-\d{6}\.sql(\.gz)?$/', $fileName) === 1;
    }
}
