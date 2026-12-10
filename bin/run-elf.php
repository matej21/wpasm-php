<?php

declare(strict_types=1);

// Runs a static x86-64 Linux ELF in the emulator: php bin/run-elf.php [--trace] [--stats] prog [args...]

require __DIR__ . '/../src/autoload.php';

use WpasmPhp\Cpu\CpuFault;
use WpasmPhp\Diag\Diagnostics;
use WpasmPhp\Elf\ElfImage;
use WpasmPhp\Linux\KernelConfig;
use WpasmPhp\Linux\Process;

$args = array_slice($argv, 1);
$trace = false;
$stats = false;
$limit = PHP_INT_MAX;
while ($args !== [] && str_starts_with($args[0], '--')) {
    $opt = array_shift($args);
    if ($opt === '--trace') {
        $trace = true;
    } elseif ($opt === '--stats') {
        $stats = true;
    } elseif (str_starts_with($opt, '--limit=')) {
        $limit = (int) substr($opt, 8);
    } else {
        fwrite(STDERR, "unknown option $opt\n");
        exit(2);
    }
}
if ($args === []) {
    fwrite(STDERR, "usage: run-elf.php [--trace] [--stats] [--limit=N] program [args...]\n");
    exit(2);
}
$config = new KernelConfig();
$config->stdin = stream_get_contents(STDIN) ?: '';
$config->collectStats = $stats;
if ($trace) {
    $config->trace = static function (string $line): void {
        fwrite(STDERR, "[trace] $line\n");
    };
}
$proc = new Process(ElfImage::fromFile($args[0]), $args, [], $config);
$proc->cpu->debug = $stats;
$t = hrtime(true);
try {
    $proc->cpu->run($limit);
} catch (CpuFault $e) {
    fwrite(STDERR, Diagnostics::faultReport($e, $proc));
    exit(139);
}
$secs = (hrtime(true) - $t) / 1e9;
if ($stats) {
    fwrite(STDERR, Diagnostics::statsReport($proc, $secs));
}
if ($proc->kernel->exitCode === null) {
    fwrite(STDERR, "instruction limit reached at rip=0x" . dechex($proc->cpu->rip) . "\n");
    exit(124);
}
exit($proc->kernel->exitCode);
