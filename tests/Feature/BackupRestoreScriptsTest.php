<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupRestoreScriptsTest extends TestCase
{
    private const PASSPHRASE = 'ops-backup-test-passphrase';

    /** @var list<string> */
    private array $tempDirs = [];

    private string $pgBin = '';

    private string $host = '';

    private string $port = '';

    private string $user = '';

    private string $password = '';

    private string $database = '';

    private string $suffix = '';

    private string $tenantSchema = '';

    private string $archiveSchema = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->pgBin = $this->locatePgBin();
        $openssl = new Process(['openssl', 'version']);
        $openssl->run();
        if (! $openssl->isSuccessful()) {
            $this->markTestSkipped('openssl is required for backup script tests');
        }
        $connection = config('database.connections.pgsql');
        if (! is_array($connection)) {
            $this->markTestSkipped('pgsql database connection is not configured');
        }
        $this->host = (string) ($connection['host'] ?? '127.0.0.1');
        $this->port = (string) ($connection['port'] ?? '5432');
        $this->user = (string) ($connection['username'] ?? 'ai_industry');
        $this->password = (string) ($connection['password'] ?? '');
        $this->database = (string) ($connection['database'] ?? '');
        if ($this->database === '') {
            $this->markTestSkipped('pgsql test database name is empty');
        }
        $probe = $this->runPsql('postgres', 'select 1');
        if ($probe['exit'] !== 0) {
            $this->markTestSkipped('PostgreSQL is not reachable: '.trim($probe['stderr']));
        }
        $this->ensureMigrated();

        $this->suffix = bin2hex(random_bytes(3));
        $this->tenantSchema = 'tenant_opsbak_'.$this->suffix;
        $this->archiveSchema = 'archive_opsbak_'.$this->suffix;
        $this->createFixtureSchema($this->tenantSchema,
            'create table "%1$s"."demo_item" (id bigserial primary key, tenant_id bigint not null, code varchar(32) not null);'
            .' insert into "%1$s"."demo_item" (tenant_id, code) values (1, \'T-1\');');
        $this->createFixtureSchema($this->archiveSchema,
            'create table "%1$s"."demo_item" (id bigint primary key, payload text);'
            .' insert into "%1$s"."demo_item" (id, payload) values (1, \'archived\');');
    }

    protected function tearDown(): void
    {
        if ($this->pgBin !== '' && $this->database !== '' && $this->suffix !== '') {
            $this->runPsql($this->database, sprintf('drop schema if exists "%s" cascade', $this->tenantSchema));
            $this->runPsql($this->database, sprintf('drop schema if exists "%s" cascade', $this->archiveSchema));
            $this->runPsql('postgres', sprintf('drop database if exists "%s" with (force)', 'ai_industry_test_restore_'.$this->suffix));
        }
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        parent::tearDown();
    }

    public function test_backup_verify_and_restore_drill_round_trip(): void
    {
        $created = $this->makeBackup();
        $batch = $created['batch'];
        $manifest = $created['manifest'];

        $this->assertSame(1, $manifest['version']);
        $this->assertSame($this->database, $manifest['database']);
        $this->assertTrue($manifest['encrypted']);
        $this->assertSame('aes-256-cbc-pbkdf2', $manifest['encryption']);
        $this->assertFalse($manifest['basebackup']);

        $schemas = $manifest['schemas'] ?? null;
        $this->assertIsArray($schemas);
        $this->assertContains('core', $schemas);
        $this->assertContains($this->tenantSchema, $schemas);
        $this->assertContains($this->archiveSchema, $schemas);

        $files = $manifest['files'] ?? null;
        $this->assertIsArray($files);
        $storedNames = [];
        foreach ($files as $file) {
            $this->assertIsArray($file);
            $name = $file['name'] ?? null;
            $sha = $file['sha256'] ?? null;
            $bytes = $file['bytes'] ?? null;
            $this->assertIsString($name);
            $this->assertIsString($sha);
            $this->assertIsInt($bytes);
            $this->assertStringEndsWith('.enc', $name);
            $this->assertTrue($file['encrypted'] ?? null);

            $path = $batch.'/'.$name;
            $this->assertFileExists($path);
            $this->assertSame($bytes, filesize($path));
            $this->assertSame($sha, hash_file('sha256', $path));
            $storedNames[] = $name;
        }
        $this->assertContains('full.dump.enc', $storedNames);
        $this->assertContains('schema_core.dump.enc', $storedNames);
        $this->assertContains('schema_'.$this->tenantSchema.'.dump.enc', $storedNames);
        $this->assertContains('schema_'.$this->archiveSchema.'.dump.enc', $storedNames);

        $entries = scandir($batch);
        $this->assertIsArray($entries);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'manifest.json') {
                continue;
            }
            $this->assertStringEndsWith('.enc', $entry, 'plaintext backup artifact found: '.$entry);
        }
        $temporary = glob($created['root'].'/.tmp-*');
        $this->assertIsArray($temporary);
        $this->assertSame([], $temporary);

        $verify = $this->runScript('backup-verify.sh', [$batch], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertSame(0, $verify['exit'], $verify['stderr']);
        $this->assertStringContainsString('VERIFY OK', $verify['stdout']);

        $drill = $this->runScript('restore-drill.sh', ['--backup-dir', $batch], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertSame(0, $drill['exit'], $drill['stderr']."\n".$drill['stdout']);
        $report = $this->decodeJson($drill['stdout']);
        $this->assertTrue($report['success']);
        $tempDatabase = $report['temp_database'] ?? null;
        $this->assertIsString($tempDatabase);
        $this->assertMatchesRegularExpression('/^ai_industry_restore_drill_\d{8}T\d{6}Z_\d+$/', $tempDatabase);
        $this->assertIsInt($report['duration_seconds'] ?? null);
        $checks = $report['checks'] ?? null;
        $this->assertIsArray($checks);
        $checkNames = [];
        foreach ($checks as $check) {
            $this->assertIsArray($check);
            $this->assertTrue($check['passed'] ?? null, 'Drill check failed: '.(string) ($check['name'] ?? ''));
            $checkNames[] = (string) ($check['name'] ?? '');
        }
        foreach (['backup_verify', 'restore_full', 'operation_log_queryable', 'temp_database_cleanup'] as $expectedCheck) {
            $this->assertContains($expectedCheck, $checkNames);
        }
        $tempExists = $this->runPsql('postgres', "select 1 from pg_database where datname = '".$tempDatabase."'");
        $this->assertSame('', trim($tempExists['stdout']), 'restore-drill left its temporary database behind');

        $targetDatabase = 'ai_industry_test_restore_'.$this->suffix;
        $missingConfirm = $this->runScript('restore.sh', [
            '--backup-dir', $batch, '--target-db', $targetDatabase, '--schema', $this->tenantSchema,
        ], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertNotSame(0, $missingConfirm['exit']);
        $this->assertStringContainsString('--confirm', $missingConfirm['stderr']);

        $sourceRefusal = $this->runScript('restore.sh', [
            '--backup-dir', $batch, '--target-db', $this->database, '--confirm',
        ], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertNotSame(0, $sourceRefusal['exit']);
        $this->assertStringContainsString('source database', $sourceRefusal['stderr']);

        $schemaRestore = $this->runScript('restore.sh', [
            '--backup-dir', $batch, '--target-db', $targetDatabase,
            '--schema', $this->tenantSchema, '--confirm',
        ], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertSame(0, $schemaRestore['exit'], $schemaRestore['stderr']);
        $this->assertStringContainsString('RESTORE OK', $schemaRestore['stdout']);
        $schemaRows = $this->runPsql($targetDatabase, sprintf('select count(*) from "%s"."demo_item"', $this->tenantSchema));
        $this->assertSame('1', trim($schemaRows['stdout']));
        $coreTables = $this->runPsql($targetDatabase, "select count(*) from information_schema.tables where table_schema = 'core'");
        $this->assertSame('0', trim($coreTables['stdout']));
    }

    public function test_verify_fails_on_tampered_backup_and_drill_reports_failure(): void
    {
        $created = $this->makeBackup();
        $batch = $created['batch'];
        $files = $created['manifest']['files'] ?? null;
        $this->assertIsArray($files);
        $fullDump = null;
        foreach ($files as $file) {
            if (is_array($file) && ($file['kind'] ?? null) === 'full') {
                $fullDump = $batch.'/'.(string) ($file['name'] ?? '');
                break;
            }
        }
        $this->assertIsString($fullDump);
        $contents = file_get_contents($fullDump);
        $this->assertIsString($contents);
        $this->assertNotSame('', $contents);
        file_put_contents($fullDump, 'X'.substr($contents, 1));

        $verify = $this->runScript('backup-verify.sh', [$batch], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertNotSame(0, $verify['exit']);
        $this->assertStringContainsString('sha256 mismatch', $verify['stderr']);

        $drill = $this->runScript('restore-drill.sh', ['--backup-dir', $batch], ['BACKUP_PASSPHRASE' => self::PASSPHRASE]);
        $this->assertNotSame(0, $drill['exit']);
        $report = $this->decodeJson($drill['stdout']);
        $this->assertFalse($report['success']);
        $this->assertStringContainsString('backup_verify', (string) ($report['error'] ?? ''));
        $this->assertSame('', $report['temp_database']);
    }

    public function test_backup_requires_passphrase_unless_plaintext_explicitly_allowed(): void
    {
        $root = $this->makeTempDir('nopass');
        $refused = $this->runScript('backup.sh', [], [
            'BACKUP_DIR' => $root,
            'BACKUP_PASSPHRASE' => '',
            'BACKUP_ALLOW_PLAINTEXT' => '0',
            'BACKUP_VERIFY_AFTER' => '0',
            'BACKUP_BASEBACKUP' => '0',
        ]);
        $this->assertNotSame(0, $refused['exit']);
        $this->assertStringContainsString('BACKUP_PASSPHRASE', $refused['stderr']);
        $batches = glob($root.'/backup_*');
        $this->assertIsArray($batches);
        $this->assertSame([], $batches);
        $temporaries = glob($root.'/.tmp-*');
        $this->assertIsArray($temporaries);
        $this->assertSame([], $temporaries);

        $allowed = $this->runScript('backup.sh', [], [
            'BACKUP_DIR' => $root,
            'BACKUP_PASSPHRASE' => '',
            'BACKUP_ALLOW_PLAINTEXT' => '1',
            'BACKUP_VERIFY_AFTER' => '1',
            'BACKUP_BASEBACKUP' => '0',
        ]);
        $this->assertSame(0, $allowed['exit'], $allowed['stderr']);
        $batch = trim($allowed['stdout']);
        $manifest = $this->decodeJson((string) file_get_contents($batch.'/manifest.json'));
        $this->assertFalse($manifest['encrypted']);
        $files = $manifest['files'] ?? null;
        $this->assertIsArray($files);
        foreach ($files as $file) {
            $this->assertIsArray($file);
            $name = $file['name'] ?? null;
            $this->assertIsString($name);
            $this->assertFalse($file['encrypted'] ?? null);
            $this->assertStringNotContainsString('.enc', $name);
            $this->assertFileExists($batch.'/'.$name);
        }
    }

    public function test_retention_prunes_only_expired_batches_beyond_min_keep(): void
    {
        $root = $this->makeTempDir('retention');
        $now = time();
        $oldSpecs = [
            'expired_a' => $now - 10 * 86400,
            'expired_b' => $now - 9 * 86400,
            'fresh_c' => $now - 100,
        ];
        $names = [];
        foreach ($oldSpecs as $label => $epoch) {
            $name = 'backup_'.gmdate('Ymd\THis\Z', $epoch);
            $dir = $root.'/'.$name;
            $this->assertTrue(mkdir($dir, 0700, true));
            file_put_contents($dir.'/manifest.json', json_encode([
                'version' => 1,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z', $epoch),
                'created_epoch' => $epoch,
            ], JSON_THROW_ON_ERROR));
            $names[$label] = $name;
        }

        $result = $this->runScript('backup.sh', [], [
            'BACKUP_DIR' => $root,
            'BACKUP_PASSPHRASE' => self::PASSPHRASE,
            'BACKUP_RETENTION_DAYS' => '1',
            'BACKUP_MIN_KEEP' => '3',
            'BACKUP_VERIFY_AFTER' => '1',
            'BACKUP_BASEBACKUP' => '0',
        ]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $batch = trim($result['stdout']);
        $this->assertDirectoryDoesNotExist($root.'/'.$names['expired_a']);
        $this->assertDirectoryExists($root.'/'.$names['expired_b']);
        $this->assertDirectoryExists($root.'/'.$names['fresh_c']);
        $remaining = glob($root.'/backup_*');
        $this->assertIsArray($remaining);
        $this->assertCount(3, $remaining);
        $this->assertContains($batch, $remaining);
        $this->assertContains($root.'/'.$names['expired_b'], $remaining);
        $this->assertContains($root.'/'.$names['fresh_c'], $remaining);
    }

    public function test_shell_scripts_syntax_and_permissions(): void
    {
        foreach (['backup.sh', 'backup-verify.sh', 'restore.sh', 'restore-drill.sh'] as $script) {
            $path = base_path('scripts/ops/'.$script);
            $this->assertFileExists($path);
            $this->assertTrue(is_executable($path), $script.' must be executable');
            $check = $this->runProcess(['bash', '-n', $path], $this->baseEnv());
            $this->assertSame(0, $check['exit'], $check['stderr']);
        }
        $common = $this->runProcess(['bash', '-n', base_path('scripts/ops/_common.sh')], $this->baseEnv());
        $this->assertSame(0, $common['exit'], $common['stderr']);
        foreach (['docker/backup/entrypoint.sh' => 'bash', 'docker/postgres/entrypoint.sh' => 'sh'] as $file => $shell) {
            $path = base_path($file);
            $this->assertFileExists($path);
            $this->assertTrue(is_executable($path), $file.' must be executable');
            $check = $this->runProcess([$shell, '-n', $path], $this->baseEnv());
            $this->assertSame(0, $check['exit'], $check['stderr']);
        }
        $lint = $this->runProcess([PHP_BINARY, '-l', __FILE__], $this->baseEnv());
        $this->assertSame(0, $lint['exit'], $lint['stdout'].$lint['stderr']);
        $this->assertStringContainsString('No syntax errors', $lint['stdout']);
    }

    private function locatePgBin(): string
    {
        $candidates = [];
        $pgBinEnv = getenv('PG_BIN');
        if (is_string($pgBinEnv) && $pgBinEnv !== '') {
            $candidates[] = rtrim($pgBinEnv, '/');
        }
        $candidates[] = '/tmp/pg16/usr/lib/postgresql/16/bin';
        $candidates[] = '/usr/lib/postgresql/16/bin';
        $candidates[] = '/usr/bin';
        foreach ($candidates as $dir) {
            foreach (['pg_dump', 'pg_dumpall', 'pg_restore', 'psql', 'pg_basebackup'] as $binary) {
                if (! is_executable($dir.'/'.$binary)) {
                    continue 2;
                }
            }

            return $dir;
        }
        $this->markTestSkipped('PostgreSQL client tools (pg_dump/pg_dumpall/pg_restore/psql/pg_basebackup) not found');
    }

    private function ensureMigrated(): void
    {
        $check = $this->runPsql(
            $this->database,
            "select 1 from information_schema.tables where table_schema = 'core' and table_name = 'sys_tenant'"
        );
        if (trim($check['stdout']) === '1') {
            return;
        }
        $schema = $this->runPsql($this->database, 'create schema if not exists core');
        $this->assertSame(0, $schema['exit'], $schema['stderr']);
        $exit = Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, Artisan::output());
    }

    private function createFixtureSchema(string $schema, string $sql): void
    {
        $result = $this->runPsql($this->database, sprintf('create schema "%s";', $schema).sprintf($sql, $schema));
        $this->assertSame(0, $result['exit'], $result['stderr']);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array{root: string, batch: string, manifest: array<string, mixed>}
     */
    private function makeBackup(array $overrides = []): array
    {
        $root = $this->makeTempDir('backup');
        $result = $this->runScript('backup.sh', [], array_merge([
            'BACKUP_DIR' => $root,
            'BACKUP_PASSPHRASE' => self::PASSPHRASE,
            'BACKUP_RETENTION_DAYS' => '30',
            'BACKUP_MIN_KEEP' => '3',
            'BACKUP_VERIFY_AFTER' => '1',
            'BACKUP_BASEBACKUP' => '0',
        ], $overrides));
        $this->assertSame(0, $result['exit'], "backup.sh failed:\n".$result['stderr']);
        $batch = trim($result['stdout']);
        $this->assertFileExists($batch.'/manifest.json');
        $manifest = $this->decodeJson((string) file_get_contents($batch.'/manifest.json'));

        return ['root' => $root, 'batch' => $batch, 'manifest' => $manifest];
    }

    private function makeTempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/ai-ops-'.$prefix.'-'.bin2hex(random_bytes(5));
        $this->assertTrue(mkdir($dir, 0700, true));
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function baseEnv(array $overrides = []): array
    {
        return array_merge([
            'PG_BIN' => $this->pgBin,
            'PGHOST' => $this->host,
            'PGPORT' => $this->port,
            'PGUSER' => $this->user,
            'PGPASSWORD' => $this->password,
            'PGDATABASE' => $this->database,
            'BACKUP_ENV_FILE' => '/dev/null',
            'TMPDIR' => sys_get_temp_dir(),
        ], $overrides);
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runScript(string $name, array $args = [], array $env = []): array
    {
        $script = base_path('scripts/ops/'.$name);

        return $this->runProcess(array_merge(['bash', $script], $args), $this->baseEnv($env));
    }

    /**
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runPsql(string $database, string $sql): array
    {
        return $this->runProcess(
            [$this->pgBin.'/psql', '-X', '-q', '-w', '-At', '-d', $database, '-c', $sql],
            $this->baseEnv(['PGDATABASE' => $database])
        );
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runProcess(array $command, array $env): array
    {
        $process = new Process($command, base_path(), $env);
        $process->setTimeout(180);
        $process->run();

        return [
            'exit' => $process->getExitCode() ?? 1,
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->fail('Expected JSON object');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
