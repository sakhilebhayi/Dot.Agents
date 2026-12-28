<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SQLite3;
use Symfony\Component\Process\Process;

/**
 * Nightly copy of the production SQLite file, same shape as Dot.Central's
 * central:backup-database: the SQLite online backup API gives a consistent
 * copy even with writers active, the newest N dated copies are kept, and
 * MariaDB is copied with the server's own dump tool. Any other database is left alone. The copy lands in
 * storage/backups, outside the web root; copying it off the host is a
 * separate step (see the deploy README).
 */
class BackupSqliteDatabase extends Command
{
    protected $signature = 'agents:backup-database {--keep=14 : How many dated copies to keep}';

    protected $description = 'Copy the database (SQLite or MariaDB) to storage/backups, keeping the newest N copies.';

    public function handle(): int
    {
        $default = (string) config('database.default');

        if (in_array(config("database.connections.{$default}.driver"), ['mysql', 'mariadb'], true)) {
            return $this->mariadb((array) config("database.connections.{$default}"));
        }

        if ($default !== 'sqlite') {
            $this->warn('Database connection is not sqlite or MariaDB; nothing to back up.');

            return self::SUCCESS;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $target = $directory.'/agents-'.now()->format('Y-m-d').'.sqlite';

        DB::connection('sqlite')->getPdo();

        if (class_exists(SQLite3::class)) {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($target);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                $this->error('SQLite backup API reported failure.');

                return self::FAILURE;
            }
        } elseif (! copy($source, $target)) {
            $this->error("Could not copy {$source} to {$target}.");

            return self::FAILURE;
        }

        $this->prune($directory, max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes)');

        return self::SUCCESS;
    }

    /**
     * The server's own dump, read back to the end and checked for every table by the script the deploy uses. The password goes in the
     * environment, never on the command line.
     *
     * @param  array<string, mixed>  $connection
     */
    private function mariadb(array $connection): int
    {
        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $target = $directory.'/agents-'.now()->format('Y-m-d').'.sql.gz';
        $settings = ['OUT' => $target.'.partial', 'DEPLOY_PATH' => false, 'DB_CONNECTION' => 'mysql', 'DB_SOCKET' => (string) ($connection['unix_socket'] ?? '')];

        foreach (['database', 'username', 'password', 'host', 'port'] as $name) {
            $settings['DB_'.strtoupper($name)] = (string) ($connection[$name] ?? '');
        }

        $copy = new Process([PHP_BINARY, base_path('scripts/deploy/mariadb-copy.php')], base_path(), $settings, timeout: 600);

        if ($copy->run() !== 0 || ! @rename($target.'.partial', $target)) {
            @unlink($target.'.partial');
            $this->error('The MariaDB copy failed: '.str_replace((string) ($connection['password'] ?? '') ?: "\0", '***', trim($copy->getErrorOutput() ?: $copy->getOutput())));

            return self::FAILURE;
        }

        $this->prune($directory, max(1, (int) $this->option('keep')));
        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes)');

        return self::SUCCESS;
    }

    private function prune(string $directory, int $keep): void
    {
        $files = [...(glob($directory.'/agents-*.sqlite') ?: []), ...(glob($directory.'/agents-*.sql.gz') ?: [])];
        rsort($files);

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
