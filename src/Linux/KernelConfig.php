<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

/** Host-side configuration of the emulated Linux environment. */
final class KernelConfig
{
    /** @var array<string, string> guest path prefix (no trailing slash, '' = root) => host directory */
    public array $mounts = [];
    public ?DatabaseEndpoint $database = null;
    /** @var list<string> byte streams handed out by successive accept() calls */
    public array $connections = [];
    public string $stdin = '';
    public string $cwd = '/';
    public int $pid = 1000;
    /** Fixed wall-clock seconds for reproducible runs (realtime clocks only); null = real time. */
    public ?int $fixedTime = null;
    public bool $collectStats = false;
    /** @var null|\Closure(string): void */
    public ?\Closure $trace = null;
    /** @var \Closure(string): void */
    public \Closure $stdout;
    /** @var \Closure(string): void */
    public \Closure $stderr;

    public function __construct()
    {
        $this->stdout = static function (string $s): void {
            fwrite(STDOUT, $s);
        };
        $this->stderr = static function (string $s): void {
            fwrite(STDERR, $s);
        };
    }

    public function mount(string $guestPrefix, string $hostDir): void
    {
        $real = realpath($hostDir);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("mount source $hostDir is not a directory");
        }
        $this->mounts[rtrim($guestPrefix, '/')] = $real;
    }
}
