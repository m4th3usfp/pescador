<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Backup extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:backup';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'backup';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Iniciando backup do PostgreSQL...');

        $date = Carbon::now()->format('Y-m-d_H-i-s');
        $filename = "backup_{$date}.backup";
        $backupDirectory = $this->backupDirectory();
        $localPath = "{$backupDirectory}/{$filename}";
        $email = config('colony.pix.dump_email');
        if (empty($email)) {
            $this->error('DUMP_EMAIL não configurado no .env');

            return Command::FAILURE;
        }

        if (! file_exists($backupDirectory)) {
            mkdir($backupDirectory, 0755, true);
        }

        $this->cleanupExpiredBackups($backupDirectory);

        $result = $this->createDatabaseBackup($localPath);

        if ($result !== 0) {
            Log::error('Falha ao gerar backup do PostgreSQL.', [
                'file' => $filename,
                'exit_code' => $result,
            ]);
            $this->error('❌ Erro ao gerar backup do banco de dados.');

            return Command::FAILURE;
        }

        $this->info('✅ Backup local criado com sucesso.');

        // Envia para o Cloudflare R2 (usando disco s3 configurado)
        $remotePath = "db_backups/{$filename}";

        $uploaded = Storage::disk('arquivo_pescador')->put($remotePath, file_get_contents($localPath));

        if ($uploaded) {
            $this->info("☁️  Backup enviado para o bucket com sucesso: {$remotePath}");
        } else {
            $this->error('⚠️  Falha ao enviar o backup para o bucket.');
        }

        try {
            $this->sendBackupEmail($localPath, $email);
        } catch (Throwable $e) {
            Log::error('Falha ao enviar backup por e-mail.', [
                'file' => $filename,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
            throw $e;
        }

        $this->deleteBackupFile($localPath, $backupDirectory);

        $this->info('📧 Backup enviado por e-mail com sucesso!');

        return Command::SUCCESS;
    }

    protected function backupDirectory(): string
    {
        return storage_path('app/backups');
    }

    protected function createDatabaseBackup(string $localPath): int
    {
        $connection = config('database.connections.pgsql');

        $command = sprintf(
            'PGPASSWORD=%s pg_dump -h %s -U %s -d %s --inserts --no-owner --no-privileges --exclude-table=public.cache --exclude-table=public.cache_locks > %s',
            escapeshellarg($connection['password'] ?? ''),
            escapeshellarg($connection['host'] ?? ''),
            escapeshellarg($connection['username'] ?? ''),
            escapeshellarg($connection['database'] ?? ''),
            escapeshellarg($localPath)
        );

        exec($command, $output, $result);

        return $result;
    }

    protected function sendBackupEmail(string $localPath, string $email): void
    {
        Mail::raw('Segue em anexo o backup do banco de dados colonia_pescadores backup do dia ⬇⬇', function ($message) use ($localPath, $email) {
            $message->to($email)
                ->subject('Backup do DB colonia_pescadores (PostgreSQL) - '.now()->format('Y-m-d_H-i-s'))
                ->attach($localPath); // anexa o arquivo .sql
        });
    }

    protected function cleanupExpiredBackups(string $backupDirectory): void
    {
        if (! is_dir($backupDirectory) || is_link($backupDirectory)) {
            return;
        }

        $cutoff = now()->subDay()->getTimestamp();

        foreach (new \DirectoryIterator($backupDirectory) as $file) {
            if ($file->isDot() || $file->isLink() || ! $file->isFile()) {
                continue;
            }

            if (! str_ends_with($file->getFilename(), '.backup')) {
                continue;
            }

            if ($file->getMTime() >= $cutoff) {
                continue;
            }

            $this->deleteBackupFile($file->getPathname(), $backupDirectory);
        }
    }

    protected function deleteBackupFile(string $path, string $backupDirectory): void
    {
        if (is_link($path)) {
            return;
        }

        clearstatcache(true, $path);

        if (! file_exists($path) || ! is_file($path) || is_link($path)) {
            return;
        }

        if (! str_ends_with(basename($path), '.backup')) {
            return;
        }

        $realBackupDirectory = realpath($backupDirectory);
        $realParentDirectory = realpath(dirname($path));

        if ($realBackupDirectory === false || $realParentDirectory === false || $realParentDirectory !== $realBackupDirectory) {
            Log::warning('Remoção de arquivo fora da pasta de backups ignorada.', [
                'file' => basename($path),
            ]);

            return;
        }

        if (! @unlink($path) && file_exists($path)) {
            Log::warning('Falha ao remover arquivo de backup local.', [
                'file' => basename($path),
            ]);
        }
    }
}
