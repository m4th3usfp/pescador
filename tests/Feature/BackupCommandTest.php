<?php

use App\Console\Commands\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 19:00:00'));
    config(['colony.pix.dump_email' => 'backup@example.test']);

    Storage::fake('arquivo_pescador');
    Mail::fake();
    Log::spy();

    $this->backupDirectory = sys_get_temp_dir().'/pescador-backup-test-'.bin2hex(random_bytes(8));
    mkdir($this->backupDirectory, 0755, true);
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->backupDirectory);
});

function runBackupCommandForTest(string $backupDirectory, Closure $generate, ?Closure $send = null): int
{
    $command = new class($backupDirectory, $generate, $send) extends Backup
    {
        public function __construct(
            private string $testBackupDirectory,
            private Closure $testGenerate,
            private ?Closure $testSend,
        ) {
            parent::__construct();
        }

        protected function backupDirectory(): string
        {
            return $this->testBackupDirectory;
        }

        protected function createDatabaseBackup(string $localPath): int
        {
            return ($this->testGenerate)($localPath);
        }

        protected function sendBackupEmail(string $localPath, string $email): void
        {
            if ($this->testSend === null) {
                parent::sendBackupEmail($localPath, $email);

                return;
            }

            ($this->testSend)($localPath, $email);
        }
    };

    $command->setLaravel(app());

    $tester = new CommandTester($command);

    return $tester->execute([]);
}

test('envio bem-sucedido remove a cópia local somente depois do envio', function () {
    $fileExistedDuringSend = false;

    $exitCode = runBackupCommandForTest(
        $this->backupDirectory,
        function (string $localPath): int {
            file_put_contents($localPath, 'backup content');

            return 0;
        },
        function (string $localPath, string $email) use (&$fileExistedDuringSend): void {
            $fileExistedDuringSend = is_file($localPath);
            expect($email)->toBe('backup@example.test');
        }
    );

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($fileExistedDuringSend)->toBeTrue()
        ->and(glob($this->backupDirectory.'/backup_*.backup'))->toBe([]);
});

test('envio síncrono não enfileira e remove a cópia local após o envio', function () {
    $exitCode = runBackupCommandForTest(
        $this->backupDirectory,
        function (string $localPath): int {
            file_put_contents($localPath, 'backup content');

            return 0;
        }
    );

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and(glob($this->backupDirectory.'/backup_*.backup'))->toBe([]);

    Mail::assertNothingQueued();
});

test('falha no envio mantém a cópia local e propaga a exceção', function () {
    $localPathSent = null;

    expect(function () use (&$localPathSent) {
        runBackupCommandForTest(
            $this->backupDirectory,
            function (string $localPath): int {
                file_put_contents($localPath, 'backup content');

                return 0;
            },
            function (string $localPath) use (&$localPathSent): void {
                $localPathSent = $localPath;

                throw new RuntimeException('Falha SMTP simulada');
            }
        );
    })->toThrow(RuntimeException::class, 'Falha SMTP simulada');

    expect($localPathSent)->not->toBeNull()
        ->and(is_file($localPathSent))->toBeTrue();
});

test('falha na geração mantém a cópia local e retorna falha', function () {
    $localPathGenerated = null;

    $exitCode = runBackupCommandForTest(
        $this->backupDirectory,
        function (string $localPath) use (&$localPathGenerated): int {
            file_put_contents($localPath, 'partial backup');
            $localPathGenerated = $localPath;

            return 1;
        }
    );

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($localPathGenerated)->not->toBeNull()
        ->and(is_file($localPathGenerated))->toBeTrue()
        ->and(glob($this->backupDirectory.'/backup_*.backup'))->toHaveCount(1);
});

test('backups com mais de 24 horas são removidos antes da nova geração', function () {
    $oldBackup = $this->backupDirectory.'/backup_old.backup';
    $recentBackup = $this->backupDirectory.'/backup_recent.backup';
    $oldOtherFile = $this->backupDirectory.'/old_notes.txt';
    $recentOtherFile = $this->backupDirectory.'/recent_notes.txt';
    $oldBackupDirectory = $this->backupDirectory.'/old_directory.backup';

    file_put_contents($oldBackup, 'old backup');
    touch($oldBackup, now()->subHours(25)->getTimestamp());

    file_put_contents($recentBackup, 'recent backup');
    touch($recentBackup, now()->subHours(23)->getTimestamp());

    file_put_contents($oldOtherFile, 'old notes');
    touch($oldOtherFile, now()->subHours(25)->getTimestamp());

    file_put_contents($recentOtherFile, 'recent notes');
    touch($recentOtherFile, now()->subHours(23)->getTimestamp());

    mkdir($oldBackupDirectory);
    touch($oldBackupDirectory, now()->subHours(25)->getTimestamp());

    $oldBackupExistedDuringGeneration = true;

    $exitCode = runBackupCommandForTest(
        $this->backupDirectory,
        function (string $localPath) use ($oldBackup, &$oldBackupExistedDuringGeneration): int {
            $oldBackupExistedDuringGeneration = file_exists($oldBackup);
            file_put_contents($localPath, 'new backup');

            return 0;
        }
    );

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($oldBackupExistedDuringGeneration)->toBeFalse()
        ->and(file_exists($oldBackup))->toBeFalse()
        ->and(file_exists($recentBackup))->toBeTrue()
        ->and(file_exists($oldOtherFile))->toBeTrue()
        ->and(file_exists($recentOtherFile))->toBeTrue()
        ->and(is_dir($oldBackupDirectory))->toBeTrue();
});

test('remoção de backup já inexistente não gera erro', function () {
    $exitCode = runBackupCommandForTest(
        $this->backupDirectory,
        function (string $localPath): int {
            file_put_contents($localPath, 'backup content');

            return 0;
        },
        function (string $localPath): void {
            unlink($localPath);
        }
    );

    expect($exitCode)->toBe(Command::SUCCESS);

    Log::shouldNotHaveReceived('warning');
});

test('não remove arquivo fora da pasta de backups', function () {
    $outsideDirectory = $this->backupDirectory.'-outside';
    mkdir($outsideDirectory);

    $outsideFile = $outsideDirectory.'/backup_outside.backup';
    file_put_contents($outsideFile, 'outside backup');

    try {
        $command = new class($this->backupDirectory) extends Backup
        {
            public function __construct(private string $testBackupDirectory)
            {
                parent::__construct();
            }

            public function attemptDeletion(string $path): void
            {
                $this->deleteBackupFile($path, $this->testBackupDirectory);
            }
        };

        $command->setLaravel(app());
        $command->attemptDeletion($this->backupDirectory.'/../'.basename($outsideDirectory).'/'.basename($outsideFile));

        expect(file_exists($outsideFile))->toBeTrue();
    } finally {
        File::deleteDirectory($outsideDirectory);
    }
});
