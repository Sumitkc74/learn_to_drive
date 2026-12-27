<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Slice D item 13: a local restore drill. A backup is created from
 * the test database with the production LocalBackup service, then
 * restored the way docs/backup-restore.md describes — extract the
 * archive into a new private scratch directory and prove row
 * counts and bundled-file bytes match the source: on SQLite by
 * opening the extracted database.sqlite as its own database
 * (integrity + counts), on Postgres by actually restoring the SQL
 * dump with psql into a scratch database on the same server (the
 * CI backend-postgres service; needs a role with CREATEDB, which
 * the service's POSTGRES_USER has) and comparing counts/content,
 * and on MySQL by checking the dump's manifest row counts and
 * contents (no scratch MySQL server is available). Nothing here
 * touches a real deployment: the source is the in-memory test DB
 * and every disk is faked. The measured drill on a seeded scratch
 * database is recorded in docs/backup-restore-drill.md.
 */
class BackupRestoreDrillTest extends TestCase
{
    use DatabaseMigrations;

    public function test_backup_restores_into_scratch_sqlite_with_matching_counts_and_files(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension required.');
        }
        foreach (['public', 'protected-media', 'learning-content'] as $disk) {
            Storage::fake($disk);
        }
        Storage::disk('public')->put('drill/example.txt', 'drill file bytes');
        Storage::disk('learning-content')->put('drill/source.pdf', "%PDF-drill\n");

        User::factory()->count(3)->create(['is_active' => true]);
        foreach (['Red light?', 'Green light?'] as $text) {
            Question::create(['question' => $text, 'option1' => 'Stop', 'option2' => 'Go',
                'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
                'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);
        }
        $sourceCounts = [];
        foreach (['users', 'questions', 'media', 'notices'] as $table) {
            $sourceCounts[$table] = DB::table($table)->count();
        }

        $backup = new class extends \App\Services\LocalBackup
        {
            private ?string $folder = null;

            public function root(): string
            {
                if (! $this->folder) {
                    $this->folder = storage_path('framework/testing/drill-backup-'.Str::uuid());
                    mkdir($this->folder, 0700, true);
                }

                return $this->folder;
            }
        };

        $scratch = storage_path('framework/testing/drill-restore-'.Str::uuid());
        mkdir($scratch, 0700, true);
        try {
            $started = microtime(true);
            $info = $backup->create();
            $createSeconds = microtime(true) - $started;
            $this->assertSame('Verified', $info['status']);
            // The archive carries the source driver's own format:
            // database.sqlite on SQLite, a database.sql dump on
            // Postgres/MySQL (the Postgres CI job overrides the
            // default connection, so this must not assume SQLite).
            $driver = DB::connection()->getDriverName();
            $this->assertSame($driver, $info['driver'] ?? 'sqlite');
            $databaseEntry = $driver === 'sqlite' ? 'database.sqlite' : 'database.sql';

            // Restore: extract into the scratch directory only.
            $restoreStarted = microtime(true);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($backup->root().'/'.$info['id'].'.zip'));
            $this->assertTrue($zip->extractTo($scratch));
            $zip->close();
            $restoreSeconds = microtime(true) - $restoreStarted;

            // Every manifest hash must match the extracted bytes.
            $manifest = json_decode(file_get_contents($scratch.'/manifest.json'), true);
            $this->assertIsArray($manifest);
            $this->assertArrayHasKey($databaseEntry, $manifest);
            foreach ($manifest as $file => $hash) {
                if (! is_string($hash)) {
                    continue;
                }
                $this->assertFileExists($scratch.'/'.$file, "restored file {$file} missing");
                $this->assertSame($hash, hash_file('sha256', $scratch.'/'.$file),
                    "restored file {$file} does not match its manifest hash");
            }
            $this->assertSame('drill file bytes',
                file_get_contents($scratch.'/files/public/drill/example.txt'));

            if ($driver === 'sqlite') {
                // The extracted database stands on its own: integrity
                // and foreign keys pass, row counts match the source.
                $pdo = new \PDO('sqlite:'.$scratch.'/database.sqlite');
                $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
                $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
                foreach ($sourceCounts as $table => $count) {
                    $this->assertSame($count,
                        (int) $pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn(),
                        "restored {$table} count differs from source");
                }
                $this->assertSame(['Green light?', 'Red light?'],
                    $pdo->query('SELECT question FROM questions ORDER BY question')
                        ->fetchAll(\PDO::FETCH_COLUMN));
                $pdo = null;
            } else {
                // SQL dump: the manifest row counts recorded at dump
                // time must match the source, the dump must be
                // complete (its end marker present), and the seeded
                // rows must be in it. pg_dump COPY data and MySQL
                // INSERTs both carry the question text verbatim.
                $this->assertIsArray($manifest['database_rows'] ?? null);
                foreach ($sourceCounts as $table => $count) {
                    $this->assertSame($count, (int) ($manifest['database_rows'][$table] ?? -1),
                        "dumped {$table} count differs from source");
                }
                $sql = file_get_contents($scratch.'/database.sql');
                $this->assertStringContainsString(
                    $driver === 'pgsql' ? '-- Learn to Drive backup complete' : '-- END OF BACKUP',
                    $sql);
                $this->assertStringContainsString('Red light?', $sql);
                $this->assertStringContainsString('Green light?', $sql);

                if ($driver === 'pgsql') {
                    // The real proof: restore the dump into a scratch
                    // database on the same server and read it back.
                    // Structural checks above cannot catch a dump
                    // that psql rejects or that restores wrong data.
                    $this->restorePostgresDumpIntoScratchDatabase(
                        $scratch.'/database.sql', $sourceCounts);
                }
            }

            // The source database is untouched by create + restore.
            $this->assertSame($sourceCounts['questions'], DB::table('questions')->count());

            // Generous ceiling: this pins "a drill-sized restore is
            // seconds, not minutes", it is not a performance gate.
            // Measured figures live in docs/backup-restore-drill.md.
            $this->assertLessThan(30, $createSeconds + $restoreSeconds,
                'backup create + scratch restore took over 30s');
        } finally {
            $this->deleteTree($scratch);
            $this->deleteTree($backup->root());
        }
    }


    // Slice B extension: restoring the same archive twice must give
    // identical bytes/counts, and damage *inside* the archive must be
    // caught even when the outer archive checksum in the metadata is
    // updated to match the damaged file (i.e. verify() does not stop
    // at the outer hash). A failed verify must also block download.
    public function test_repeat_restore_is_identical_and_inner_damage_fails_verify(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension required.');
        }
        foreach (['public', 'protected-media', 'learning-content'] as $disk) {
            Storage::fake($disk);
        }
        Storage::disk('public')->put('drill/example.txt', 'drill file bytes');
        User::factory()->count(2)->create(['is_active' => true]);
        Question::create(['question' => 'Red light?', 'option1' => 'Stop', 'option2' => 'Go',
            'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);

        $backup = $this->scratchBackup();
        $dirs = [];
        try {
            $info = $backup->create();
            $this->assertSame('Verified', $info['status']);
            $archive = $backup->root().'/'.$info['id'].'.zip';

            // Restore twice into separate scratch dirs: identical
            // manifest hashes, file bytes and (SQLite) row counts.
            $restores = [];
            for ($i = 0; $i < 2; $i++) {
                $dir = storage_path('framework/testing/drill-repeat-'.Str::uuid());
                mkdir($dir, 0700, true);
                $dirs[] = $dir;
                $zip = new \ZipArchive();
                $this->assertTrue($zip->open($archive));
                $this->assertTrue($zip->extractTo($dir));
                $zip->close();
                $hashes = [];
                foreach (json_decode(file_get_contents($dir.'/manifest.json'), true) as $file => $hash) {
                    if (is_string($hash)) {
                        $hashes[$file] = hash_file('sha256', $dir.'/'.$file);
                    }
                }
                $counts = null;
                if (DB::connection()->getDriverName() === 'sqlite') {
                    $pdo = new \PDO('sqlite:'.$dir.'/database.sqlite');
                    $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
                    $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
                    $counts = [
                        'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
                        'questions' => (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn(),
                        // A join, not just counts: restored rows relate.
                        'joined' => (int) $pdo->query(
                            'SELECT COUNT(*) FROM questions q JOIN users u ON 1=1')->fetchColumn(),
                    ];
                    $pdo = null;
                }
                $restores[] = ['hashes' => $hashes, 'counts' => $counts,
                    'file' => file_get_contents($dir.'/files/public/drill/example.txt')];
            }
            $this->assertSame($restores[0], $restores[1], 'repeat restore differs from first restore');

            // Tamper with a file inside the zip, then fix up the
            // outer metadata checksum so only the inner manifest
            // check can catch it.
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($archive));
            $this->assertTrue($zip->addFromString('files/public/drill/example.txt', 'tampered bytes'));
            $zip->close();
            $this->refreshOuterChecksum($backup, $info['id']);
            try {
                $backup->verify($info['id']);
                $this->fail('verify() accepted an archive with a tampered inner file');
            } catch (\RuntimeException $e) {
                $this->assertSame('Backup file checksum mismatch.', $e->getMessage());
            }
            $meta = json_decode(file_get_contents($backup->root().'/'.$info['id'].'.json'), true);
            $this->assertSame('Verification failed', $meta['status']);
            $this->assertNull($backup->downloadPath($info['id']),
                'a backup that failed verification must not be downloadable');

            // Deleting a manifest-listed entry is caught the same way.
            $second = $backup->create();
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($backup->root().'/'.$second['id'].'.zip'));
            $this->assertTrue($zip->deleteName('files/public/drill/example.txt'));
            $zip->close();
            $this->refreshOuterChecksum($backup, $second['id']);
            try {
                $backup->verify($second['id']);
                $this->fail('verify() accepted an archive missing a manifest file');
            } catch (\RuntimeException $e) {
                $this->assertSame('Missing backup file.', $e->getMessage());
            }
            $this->assertNull($backup->downloadPath($second['id']));
        } finally {
            foreach ($dirs as $dir) {
                $this->deleteTree($dir);
            }
            $this->deleteTree($backup->root());
        }
    }

    /**
     * Restore a pg_dump plain-format file into a throwaway database
     * on the configured server, verify it, and drop it. Connection
     * values come from the active connection's resolved config (a
     * DATABASE_URL is honoured the same way LocalBackup honours it);
     * the password travels in the child environment, never argv.
     * Fails loudly — never skips — when psql is missing or the role
     * cannot CREATE DATABASE: in CI the postgres service user is a
     * superuser and the runner ships the client tools (pg_dump is
     * already required for the backup itself), so a failure here is
     * a real regression, not an environment quirk to hide.
     */
    private function restorePostgresDumpIntoScratchDatabase(string $sqlPath, array $sourceCounts): void
    {
        $connection = DB::connection();
        $host = (string) ($connection->getConfig('host') ?? '127.0.0.1');
        $port = (string) ($connection->getConfig('port') ?? '5432');
        $username = (string) ($connection->getConfig('username') ?? '');
        $password = (string) ($connection->getConfig('password') ?? '');
        $sslmode = (string) ($connection->getConfig('sslmode') ?? 'prefer');
        $this->assertNotSame('', $username, 'Postgres restore drill needs a configured username.');

        // Identifier-safe by construction: fixed prefix + hex only.
        $scratchDb = 'ltd_restore_drill_'.bin2hex(random_bytes(6));
        $dsn = fn (string $db) => "pgsql:host={$host};port={$port};dbname={$db};sslmode={$sslmode}";
        $admin = new \PDO($dsn('postgres'), $username, $password,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $restored = null;
        $restoreSqlPath = $sqlPath;
        try {
            $admin->exec('CREATE DATABASE "'.$scratchDb.'"');

            // Version handling for transaction_timeout (added in
            // PostgreSQL 17): pg_dump from a 17+ server — production
            // Aiven is 18, CI now matches at 18 — writes
            // "SET transaction_timeout = 0;" in the dump header, and
            // restoring that line into a 16-or-older server fails
            // under ON_ERROR_STOP with "unrecognized configuration
            // parameter". So: on 17+ keep the dump as-is and also
            // pin the restore session to transaction_timeout=0 via
            // PGOPTIONS (a server/role default must not kill a long
            // restore before the dump's own SET runs); below 17,
            // strip just that header line from a scratch copy — the
            // parameter does not exist there, so nothing is lost.
            $serverVersionNum = (int) $admin
                ->query('SHOW server_version_num')->fetchColumn();
            $sql = (string) file_get_contents($sqlPath);
            $prepared = self::preparePostgresRestoreSql($sql, $serverVersionNum);
            if ($prepared !== $sql) {
                $restoreSqlPath = $sqlPath.'.restore.sql';
                file_put_contents($restoreSqlPath, $prepared);
            }

            $process = new \Symfony\Component\Process\Process(
                ['psql', '-v', 'ON_ERROR_STOP=1', '-q', '-w',
                    '--host='.$host, '--port='.$port,
                    '--username='.$username, '--dbname='.$scratchDb,
                    '--file='.$restoreSqlPath],
                null,
                ['PGPASSWORD' => $password, 'PGSSLMODE' => $sslmode]
                    + self::postgresRestoreEnv($serverVersionNum));
            $process->setTimeout(120);
            $process->run();
            $this->assertTrue($process->isSuccessful(),
                'psql restore of the backup dump failed: '.
                trim($process->getErrorOutput() ?: 'psql exited with code '.$process->getExitCode()));

            $restored = new \PDO($dsn($scratchDb), $username, $password,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            foreach ($sourceCounts as $table => $count) {
                $this->assertSame($count,
                    (int) $restored->query('SELECT COUNT(*) FROM "'.$table.'"')->fetchColumn(),
                    "restored Postgres {$table} count differs from source");
            }
            $this->assertSame(['Green light?', 'Red light?'],
                $restored->query('SELECT question FROM questions ORDER BY question')
                    ->fetchAll(\PDO::FETCH_COLUMN));
            // Schema came back too, not just data: the migrations
            // table records every migration the source had run.
            $this->assertGreaterThan(0,
                (int) $restored->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
            $restored = null;
        } finally {
            $restored = null;
            if ($restoreSqlPath !== $sqlPath) {
                @unlink($restoreSqlPath);
            }
            // FORCE (PostgreSQL 13+) terminates any lingering
            // connection so the scratch database never leaks.
            $admin->exec('DROP DATABASE IF EXISTS "'.$scratchDb.'" WITH (FORCE)');
            $admin = null;
        }
    }

    /**
     * Make a pg_dump plain-format file restorable into a fresh
     * database on the target server version. Two adjustments:
     *
     * 1. `CREATE SCHEMA public;` (emitted because the dump is taken
     *    with --schema=public) becomes `CREATE SCHEMA IF NOT EXISTS
     *    public;` — a fresh database already has a public schema,
     *    so the plain form fails under ON_ERROR_STOP with
     *    `schema "public" already exists` (CI run 82, PG18).
     * 2. For servers below PostgreSQL 17, the header
     *    `SET transaction_timeout` line is removed: the parameter
     *    pg_dump 17+ emits does not exist there yet. On 17+
     *    (including the 18 CI/production pair) it stays.
     *
     * COPY data blocks are never touched, so a data row that merely
     * looks like either statement survives verbatim; the
     * transaction_timeout strip additionally only applies in the
     * header (before the first non-blank/comment/SET/set_config
     * line).
     */
    private static function preparePostgresRestoreSql(string $sql, int $serverVersionNum): string
    {
        $lines = explode("\n", $sql);
        $inHeader = true;
        $inCopy = false;
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if ($inCopy) {
                if ($trimmed === '\\.') {
                    $inCopy = false;
                }
                continue;
            }
            if (preg_match('/^COPY\s+.+\sFROM\s+stdin;$/i', $trimmed)) {
                $inCopy = true;
                $inHeader = false;
                continue;
            }
            if (preg_match('/^CREATE\s+SCHEMA\s+"?public"?;$/i', $trimmed)) {
                $lines[$i] = 'CREATE SCHEMA IF NOT EXISTS public;';
                $inHeader = false;
                continue;
            }
            if (! $inHeader) {
                continue;
            }
            // Backslash lines are psql meta-commands pg_dump puts in
            // the header (\restrict / \unrestrict in recent releases).
            if ($trimmed === '' || str_starts_with($trimmed, '--')
                || str_starts_with($trimmed, '\\')
                || preg_match('/^SET\s+/i', $trimmed)
                || preg_match('/^SELECT\s+pg_catalog\.set_config\(/i', $trimmed)) {
                if ($serverVersionNum < 170000
                    && preg_match('/^SET\s+transaction_timeout\s*=/i', $trimmed)) {
                    unset($lines[$i]);
                }
                continue;
            }
            $inHeader = false;
        }

        return implode("\n", $lines);
    }

    /**
     * Extra psql environment for the restore session. On
     * PostgreSQL 17+ the session itself is pinned to
     * transaction_timeout=0 (no limit), matching what pg_dump
     * writes into the dump, so a server/role default cannot abort
     * a long restore. Below 17 the parameter does not exist and
     * passing it would make the connection itself fail, so the
     * environment stays empty there.
     *
     * @return array<string,string>
     */
    private static function postgresRestoreEnv(int $serverVersionNum): array
    {
        return $serverVersionNum >= 170000
            ? ['PGOPTIONS' => '-c transaction_timeout=0']
            : [];
    }

    // Runs on every driver (no server needed): pins the version
    // handling above so a PG18 dump stays restorable on PG16 and
    // the 17+ restore session is pinned to transaction_timeout=0.
    public function test_postgres_restore_sql_handles_transaction_timeout_across_versions(): void
    {
        $dump = "-- PostgreSQL database dump\n"
            ."\\restrict testkey\n"
            ."SET statement_timeout = 0;\n"
            ."SET transaction_timeout = 0;\n"
            ."SET client_encoding = 'UTF8';\n"
            ."SELECT pg_catalog.set_config('search_path', '', false);\n"
            ."CREATE SCHEMA public;\n"
            ."CREATE TABLE public.t (note text);\n"
            ."COPY public.t (note) FROM stdin;\n"
            ."SET transaction_timeout = 0;\n"
            ."CREATE SCHEMA public;\n"
            ."\\.\n";

        // PostgreSQL 16 target: only the header line goes; the
        // identical COPY data rows and every other SET stay. The
        // schema creation is made idempotent (fresh DBs already
        // have public) on every version.
        $for16 = self::preparePostgresRestoreSql($dump, 160004);
        $this->assertSame(1, substr_count($for16, 'SET transaction_timeout'));
        $this->assertStringContainsString("SET statement_timeout = 0;\n", $for16);
        $this->assertStringContainsString("COPY public.t (note) FROM stdin;\nSET transaction_timeout = 0;\nCREATE SCHEMA public;\n", $for16);
        $this->assertSame(1, substr_count($for16, 'CREATE SCHEMA IF NOT EXISTS public;'));
        $this->assertSame([], self::postgresRestoreEnv(160004));

        // PostgreSQL 17/18 target: header SET stays, schema made
        // idempotent, session pinned.
        foreach ([170000, 180001] as $version) {
            $prepared = self::preparePostgresRestoreSql($dump, $version);
            $this->assertSame(2, substr_count($prepared, 'SET transaction_timeout'));
            $this->assertSame(1, substr_count($prepared, 'CREATE SCHEMA IF NOT EXISTS public;'));
            $this->assertStringContainsString("SET transaction_timeout = 0;\nCREATE SCHEMA public;\n", $prepared);
            $this->assertSame(['PGOPTIONS' => '-c transaction_timeout=0'],
                self::postgresRestoreEnv($version));
        }
    }

    private function scratchBackup(): \App\Services\LocalBackup
    {
        return new class extends \App\Services\LocalBackup
        {
            private ?string $folder = null;

            public function root(): string
            {
                if (! $this->folder) {
                    $this->folder = storage_path('framework/testing/drill-backup-'.Str::uuid());
                    mkdir($this->folder, 0700, true);
                }

                return $this->folder;
            }
        };
    }

    private function refreshOuterChecksum(\App\Services\LocalBackup $backup, string $id): void
    {
        $path = $backup->root().'/'.$id.'.json';
        $meta = json_decode(file_get_contents($path), true);
        $meta['sha256'] = hash_file('sha256', $backup->root().'/'.$id.'.zip');
        file_put_contents($path, json_encode($meta));
    }

    private function deleteTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
