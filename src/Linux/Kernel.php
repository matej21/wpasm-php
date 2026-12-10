<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

use WpasmPhp\Cpu\Cpu;
use WpasmPhp\Cpu\SyscallHandler;
use WpasmPhp\Linux\Fd\FileDescription;
use WpasmPhp\Linux\Fd\FileFd;
use WpasmPhp\Linux\Fd\SocketFd;
use WpasmPhp\Linux\Fd\StreamFd;
use WpasmPhp\Linux\Fd\VirtualConnFd;
use WpasmPhp\Memory\Memory;
use WpasmPhp\Memory\MemoryFault;

/**
 * Minimal Linux x86-64 syscall layer for a single-process, single-threaded guest.
 *
 * Filesystem access is confined to the configured mounts (read-only). Outgoing TCP is allowed
 * only to the configured database endpoint. Listening sockets are virtual: accept() hands out
 * the connections queued in the config, and the run stops when the queue is exhausted.
 */
final class Kernel implements SyscallHandler
{
    /** @var array<int, FileDescription> */
    public array $fds = [];
    public ?int $exitCode = null;
    public string $haltReason = '';
    /** @var list<VirtualConnFd> accepted virtual connections */
    public array $accepted = [];
    /** @var array<int, int> syscall number => count */
    public array $syscallStats = [];
    /** @var list<SocketFd> */
    private array $dbSockets = [];

    /** End of the x86-64 user address space (47 bits). */
    private const USER_TOP = 0x800000000000;

    private int $outputBytes = 0;
    private int $brkStart;
    private int $brk;
    private int $mmapHint = 0x100000000000;
    /** @var array<int, array{int, int, int}> signal => [handler, flags, restorer] */
    private array $sigactions = [];

    public function __construct(
        private readonly Memory $mem,
        private readonly KernelConfig $config,
        int $imageEnd,
    ) {
        $this->brkStart = ($imageEnd + Memory::PAGE_MASK) & ~Memory::PAGE_MASK;
        $this->brk = $this->brkStart;
        $this->fds[0] = new StreamFd($config->stdin, static function (string $s): void {
        });
        $this->fds[1] = new StreamFd('', $config->stdout);
        $this->fds[2] = new StreamFd('', $config->stderr);
    }

    /** Seconds the guest spent blocked on database sockets. */
    public function dbWaitSeconds(): float
    {
        $t = 0.0;
        foreach ($this->dbSockets as $s) {
            $t += $s->waitSeconds;
        }
        return $t;
    }

    public function syscall(Cpu $cpu, int $nr, int $a1, int $a2, int $a3, int $a4, int $a5, int $a6): int
    {
        if ($this->config->collectStats) {
            $this->syscallStats[$nr] = ($this->syscallStats[$nr] ?? 0) + 1;
        }
        try {
            $ret = $this->dispatch($cpu, $nr, $a1, $a2, $a3, $a4, $a5, $a6);
        } catch (MemoryFault $e) {
            $ret = -Errno::EFAULT;
        }
        if ($this->config->trace !== null) {
            ($this->config->trace)(sprintf('syscall %s(%s) = %d', Syscalls::name($nr), implode(', ', array_map(
                static fn (int $v): string => $v >= 0 && $v < 4096 ? (string) $v : sprintf('0x%x', $v),
                [$a1, $a2, $a3],
            )), $ret));
        }
        return $ret;
    }

    private function dispatch(Cpu $cpu, int $nr, int $a1, int $a2, int $a3, int $a4, int $a5, int $a6): int
    {
        switch ($nr) {
            case 0: // read
                return $this->sysRead($a1, $a2, $a3);
            case 1: // write
                return $this->sysWrite($cpu, $a1, $a2, $a3);
            case 2: // open
                return $this->sysOpen($this->mem->readCString($a1), $a2);
            case 257: // openat (AT_FDCWD only)
                if ($a1 !== -100 && ($a1 & 0xFFFFFFFF) !== 0xFFFFFF9C) {
                    return -Errno::ENOSYS;
                }
                return $this->sysOpen($this->mem->readCString($a2), $a3);
            case 3: // close
                if (!isset($this->fds[$a1])) {
                    return -Errno::EBADF;
                }
                $this->fds[$a1]->close();
                unset($this->fds[$a1]);
                return 0;
            case 4: // stat
            case 6: // lstat
                return $this->sysStat($this->mem->readCString($a1), $a2);
            case 5: // fstat
                if (!isset($this->fds[$a1])) {
                    return -Errno::EBADF;
                }
                $fd = $this->fds[$a1];
                $this->writeStat($a2, $fd->mode(), $fd->size(), time());
                return 0;
            case 7: // poll
                return $this->sysPoll($a1, $a2, $a3);
            case 8: // lseek
                return isset($this->fds[$a1]) ? $this->fds[$a1]->seek($a2, $a3) : -Errno::EBADF;
            case 9: // mmap
                $ret = $this->sysMmap($a1, $a2, $a3, $a4, $a5, $a6);
                if (($a4 & 0x10) !== 0) { // MAP_FIXED may have replaced executed code
                    $cpu->flushCode();
                }
                return $ret;
            case 10: // mprotect
                if (!$this->mem->protect($a1, $a2, $a3 & 7)) {
                    return -Errno::ENOMEM;
                }
                $cpu->flushCode();
                return 0;
            case 11: // munmap
                if (($a1 & Memory::PAGE_MASK) !== 0 || !self::userRange($a1, $a2)) {
                    return -Errno::EINVAL;
                }
                $this->mem->unmap($a1, $a2);
                $cpu->flushCode();
                return 0;
            case 12: // brk
                $old = $this->brk;
                $ret = $this->sysBrk($a1);
                if ($ret < $old) { // shrinking unmapped pages that may hold decoded code
                    $cpu->flushCode();
                }
                return $ret;
            case 13: // rt_sigaction
                return $this->sysSigaction($a1, $a2, $a3);
            case 14: // rt_sigprocmask
                if ($a3 !== 0) {
                    $this->mem->writeBytes($a3, str_repeat("\0", 8));
                }
                return 0;
            case 16: // ioctl
                return -Errno::ENOTTY;
            case 19: // readv
                return $this->sysReadv($a1, $a2, $a3);
            case 20: // writev
                return $this->sysWritev($cpu, $a1, $a2, $a3);
            case 21: // access
                return $this->sysAccess($this->mem->readCString($a1), $a2);
            case 35: // nanosleep
                return 0;
            case 39: // getpid
                return $this->config->pid;
            case 41: // socket
                return $this->sysSocket($a1, $a2);
            case 42: // connect
                return $this->sysConnect($a1, $a2, $a3);
            case 43: // accept
            case 288: // accept4
                return $this->sysAccept($cpu, $a1, $a2, $a3);
            case 44: // sendto
                return $this->sysWrite($cpu, $a1, $a2, $a3);
            case 45: // recvfrom
                return $this->sysRead($a1, $a2, $a3);
            case 48: // shutdown
                return isset($this->fds[$a1]) ? 0 : -Errno::EBADF;
            case 49: // bind
                return $this->sysBind($a1);
            case 50: // listen
                if (!isset($this->fds[$a1]) || !$this->fds[$a1] instanceof SocketFd) {
                    return -Errno::ENOTSOCK;
                }
                $this->fds[$a1]->state = SocketFd::LISTENING;
                return 0;
            case 54: // setsockopt
                return isset($this->fds[$a1]) ? 0 : -Errno::EBADF;
            case 55: // getsockopt
                if ($a5 !== 0) {
                    $this->mem->write32($a4, 0);
                    $this->mem->write32($a5, 4);
                }
                return 0;
            case 60: // exit
            case 231: // exit_group
                $this->exitCode = $a1 & 0xFF;
                $this->haltReason = 'exit';
                $cpu->halted = true;
                return 0;
            case 72: // fcntl
                return isset($this->fds[$a1]) ? 0 : -Errno::EBADF;
            case 79: // getcwd
                $cwd = $this->config->cwd . "\0";
                if (strlen($cwd) > $a2) {
                    return -Errno::ERANGE;
                }
                $this->mem->writeBytes($a1, $cwd);
                return strlen($cwd);
            case 80: // chdir
                return 0;
            case 82: // rename
            case 83: // mkdir
            case 87: // unlink
            case 90: // chmod
                return -Errno::EROFS;
            case 96: // gettimeofday
                if ($a1 !== 0) {
                    [$sec, $nsec] = $this->now(0);
                    $this->mem->write64($a1, $sec);
                    $this->mem->write64($a1 + 8, intdiv($nsec, 1000));
                }
                return 0;
            case 102: // getuid
            case 104: // getgid
            case 107: // geteuid
            case 108: // getegid
                return 1000;
            case 158: // arch_prctl
                if ($a1 === 0x1002) { // ARCH_SET_FS
                    $cpu->fsBase = $a2;
                    return 0;
                }
                return -Errno::EINVAL;
            case 201: // time
                $t = $this->now(0)[0];
                if ($a1 !== 0) {
                    $this->mem->write64($a1, $t);
                }
                return $t;
            case 217: // getdents64
                return $this->sysGetdents64($a1, $a2, $a3);
            case 228: // clock_gettime
                [$sec, $nsec] = $this->now($a1);
                $this->mem->write64($a2, $sec);
                $this->mem->write64($a2 + 8, $nsec);
                return 0;
            case 318: // getrandom
                $this->mem->writeBytes($a1, random_bytes(max(0, min($a2, 256))));
                return max(0, min($a2, 256));
            default:
                if ($this->config->trace !== null) {
                    ($this->config->trace)(sprintf('unsupported syscall %d (%s) -> ENOSYS', $nr, Syscalls::name($nr)));
                }
                return -Errno::ENOSYS;
        }
    }

    /** @return array{int, int} */
    private function now(int $clock): array
    {
        if ($clock === 1 || $clock === 4 || $clock === 6 || $clock === 7) { // MONOTONIC(_RAW/_COARSE), BOOTTIME
            $ns = hrtime(true);
            return [intdiv($ns, 1_000_000_000), $ns % 1_000_000_000];
        }
        if ($this->config->fixedTime !== null) {
            return [$this->config->fixedTime, 0];
        }
        [$usec, $sec] = explode(' ', microtime());
        return [(int) $sec, (int) round((float) $usec * 1e9)];
    }

    private function allocFd(FileDescription $fd): int
    {
        for ($n = 3; isset($this->fds[$n]); $n++) {
        }
        $this->fds[$n] = $fd;
        return $n;
    }

    private function sysRead(int $fd, int $buf, int $len): int
    {
        if (!isset($this->fds[$fd])) {
            return -Errno::EBADF;
        }
        if ($len <= 0) {
            return 0;
        }
        if (!$this->mem->isMapped($buf, $len)) {
            return -Errno::EFAULT;
        }
        $data = $this->fds[$fd]->read(min($len, 1 << 20));
        if (is_int($data)) {
            return $data;
        }
        if ($data !== '') {
            $this->mem->writeBytes($buf, $data);
        }
        return strlen($data);
    }

    private function sysWrite(Cpu $cpu, int $fd, int $buf, int $len): int
    {
        if (!isset($this->fds[$fd])) {
            return -Errno::EBADF;
        }
        if (!$this->spendOutput($cpu, $len)) {
            return -Errno::EFBIG;
        }
        return $this->fds[$fd]->write($this->mem->readBytes($buf, $len));
    }

    private function sysWritev(Cpu $cpu, int $fd, int $iov, int $cnt): int
    {
        if (!isset($this->fds[$fd])) {
            return -Errno::EBADF;
        }
        if ($cnt < 0 || $cnt > 1024) { // IOV_MAX
            return -Errno::EINVAL;
        }
        $parts = [];
        $total = 0;
        for ($k = 0; $k < $cnt; $k++) {
            $len = $this->mem->read64($iov + $k * 16 + 8);
            if ($len < 0) {
                return -Errno::EINVAL;
            }
            $parts[] = [$this->mem->read64($iov + $k * 16), $len];
            $total += $len;
        }
        if (!$this->spendOutput($cpu, $total)) {
            return -Errno::EFBIG;
        }
        $data = '';
        foreach ($parts as [$base, $len]) {
            $data .= $this->mem->readBytes($base, $len);
        }
        return $this->fds[$fd]->write($data);
    }

    /**
     * Charges $len bytes against the run's output budget (all writes, including database
     * traffic). Over budget, the run halts: the guest is producing unbounded output.
     */
    private function spendOutput(Cpu $cpu, int $len): bool
    {
        if ($len < 0 || $len > $this->config->maxOutputBytes - $this->outputBytes) {
            $this->haltReason = 'output-limit';
            $cpu->halted = true;
            return false;
        }
        $this->outputBytes += $len;
        return true;
    }

    /** A non-empty range inside the 47-bit user address space. */
    private static function userRange(int $addr, int $len): bool
    {
        return $addr >= 0 && $len > 0 && $len <= self::USER_TOP && $addr <= self::USER_TOP - $len;
    }

    private function sysReadv(int $fd, int $iov, int $cnt): int
    {
        $total = 0;
        for ($k = 0; $k < $cnt; $k++) {
            $base = $this->mem->read64($iov + $k * 16);
            $len = $this->mem->read64($iov + $k * 16 + 8);
            $n = $this->sysRead($fd, $base, $len);
            if ($n < 0) {
                return $total > 0 ? $total : $n;
            }
            $total += $n;
            if ($n < $len) {
                break;
            }
        }
        return $total;
    }

    /** Maps a guest path to a host path inside a mount, or null. */
    private function resolve(string $path): ?string
    {
        if ($path === '' || $path[0] !== '/') {
            $path = rtrim($this->config->cwd, '/') . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        $best = null;
        foreach ($this->config->mounts as $guest => $host) {
            if ($guest === '' || $norm === $guest || str_starts_with($norm, $guest . '/')) {
                if ($best === null || strlen($guest) > strlen($best)) {
                    $best = $guest;
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $host = $this->config->mounts[$best];
        $hostPath = $host . substr($norm, strlen($best));
        // Refuse host symlinks that escape the mount.
        $real = realpath($hostPath);
        $realHost = realpath($host);
        if ($real !== false && $realHost !== false && $real !== $realHost && !str_starts_with($real, $realHost . '/')) {
            return null;
        }
        // The canonical path, so later fd operations do not re-follow symlinks.
        return $real !== false ? $real : $hostPath;
    }

    private function sysOpen(string $path, int $flags): int
    {
        if (($flags & 3) !== 0 || ($flags & 0x40) !== 0) { // O_WRONLY/O_RDWR/O_CREAT
            return -Errno::EROFS;
        }
        $host = $this->resolve($path);
        if ($host === null || !file_exists($host)) {
            return -Errno::ENOENT;
        }
        $isDir = is_dir($host);
        if (($flags & 0x10000) !== 0 && !$isDir) { // O_DIRECTORY
            return -Errno::ENOTDIR;
        }
        if (!is_readable($host)) {
            return -Errno::EACCES;
        }
        return $this->allocFd(new FileFd($host, $isDir));
    }

    private function sysStat(string $path, int $buf): int
    {
        $host = $this->resolve($path);
        if ($host === null || !file_exists($host)) {
            return -Errno::ENOENT;
        }
        $isDir = is_dir($host);
        $this->writeStat($buf, $isDir ? 0o040755 : 0o100644, $isDir ? 4096 : (int) filesize($host), (int) filemtime($host));
        return 0;
    }

    private function sysAccess(string $path, int $mode): int
    {
        $host = $this->resolve($path);
        if ($host === null || !file_exists($host)) {
            return -Errno::ENOENT;
        }
        return ($mode & 2) !== 0 ? -Errno::EROFS : 0; // W_OK on the read-only filesystem
    }

    /** struct stat (x86-64, 144 bytes). */
    private function writeStat(int $buf, int $mode, int $size, int $mtime): void
    {
        $st = pack(
            'PPPVVVVPPPP',
            1,          // st_dev
            1,          // st_ino
            1,          // st_nlink
            $mode,      // st_mode
            1000,       // st_uid
            1000,       // st_gid
            0,          // pad
            0,          // st_rdev
            $size,      // st_size
            4096,       // st_blksize
            intdiv($size + 511, 512), // st_blocks
        );
        $st .= pack('PPPPPP', $mtime, 0, $mtime, 0, $mtime, 0) . str_repeat("\0", 24);
        $this->mem->writeBytes($buf, $st);
    }

    private function sysGetdents64(int $fd, int $buf, int $len): int
    {
        $f = $this->fds[$fd] ?? null;
        if (!$f instanceof FileFd) {
            return -Errno::EBADF;
        }
        $out = '';
        $batch = $f->takeDirEntries(64);
        foreach ($batch as $k => [$name, $type]) {
            $reclen = (19 + strlen($name) + 1 + 7) & ~7;
            if (strlen($out) + $reclen > $len) {
                $f->unread(count($batch) - $k);
                break;
            }
            $ent = pack('PPvC', 1, strlen($out) + $reclen, $reclen, $type) . $name . "\0";
            $out .= str_pad($ent, $reclen, "\0");
        }
        if ($out === '') {
            return $batch === [] ? 0 : -Errno::EINVAL; // EOF, or the buffer cannot hold one entry
        }
        $this->mem->writeBytes($buf, $out);
        return strlen($out);
    }

    private function sysPoll(int $fdsAddr, int $nfds, int $timeout): int
    {
        $timeout = $timeout > 0x7FFFFFFF ? -1 : $timeout;
        $ready = 0;
        for ($k = 0; $k < $nfds; $k++) {
            $p = $fdsAddr + $k * 8;
            $fdNum = $this->mem->read32($p);
            $events = $this->mem->read16($p + 4);
            $revents = 0;
            $fd = $this->fds[$fdNum] ?? null;
            if ($fd === null) {
                $revents = 0x20; // POLLNVAL
            } else {
                if (($events & 1) !== 0 && $fd->pollIn($nfds === 1 ? $timeout : 0)) {
                    $revents |= 1;
                }
                if (($events & 4) !== 0) {
                    $revents |= 4;
                }
            }
            $this->mem->write16($p + 6, $revents);
            if ($revents !== 0) {
                $ready++;
            }
        }
        return $ready;
    }

    private function sysMmap(int $addr, int $len, int $prot, int $flags, int $fd, int $off): int
    {
        if ($len <= 0 || $len > self::USER_TOP) {
            return -Errno::EINVAL;
        }
        $len = ($len + Memory::PAGE_MASK) & ~Memory::PAGE_MASK;
        if (!$this->mappingFits($len)) {
            return -Errno::ENOMEM;
        }
        $fixed = ($flags & 0x10) !== 0;
        $anon = ($flags & 0x20) !== 0;
        if ($fixed) {
            if (($addr & Memory::PAGE_MASK) !== 0 || !self::userRange($addr, $len)) {
                return -Errno::EINVAL;
            }
            $this->mem->unmap($addr, $len);
            $base = $addr;
        } else {
            $hint = $addr !== 0 && self::userRange($addr, $len) ? $addr : $this->mmapHint;
            $base = $this->mem->findFree($hint, $len);
            if (!self::userRange($base, $len)) {
                return -Errno::ENOMEM;
            }
            if ($addr === 0) {
                $this->mmapHint = $base + $len;
            }
        }
        $this->mem->map($base, $len, ($prot & 7) | Memory::PROT_READ);
        if (!$anon) {
            $f = $this->fds[$fd & 0xFFFFFFFF] ?? null;
            if (!$f instanceof FileFd) {
                $this->mem->unmap($base, $len);
                return -Errno::EBADF;
            }
            $data = (string) @file_get_contents($f->hostPath(), false, null, $off, $len);
            if ($data !== '') {
                $p = $this->mem->prot[$base >> 12];
                $this->mem->map($base, $len, $p | Memory::PROT_WRITE);
                $this->mem->writeBytes($base, $data);
                $this->mem->map($base, $len, $p);
            }
        }
        return $base;
    }

    private function sysBrk(int $addr): int
    {
        if ($addr === 0 || $addr < $this->brkStart || $addr >= self::USER_TOP) {
            return $this->brk;
        }
        $newEnd = ($addr + Memory::PAGE_MASK) & ~Memory::PAGE_MASK;
        $oldEnd = ($this->brk + Memory::PAGE_MASK) & ~Memory::PAGE_MASK;
        if ($newEnd > $oldEnd) {
            if (!$this->mappingFits($newEnd - $oldEnd) || !$this->isFree($oldEnd, $newEnd - $oldEnd)) {
                return $this->brk;
            }
            $this->mem->map($oldEnd, $newEnd - $oldEnd, Memory::PROT_READ | Memory::PROT_WRITE);
        } elseif ($newEnd < $oldEnd) {
            $this->mem->unmap($newEnd, $oldEnd - $newEnd);
        }
        $this->brk = $addr;
        return $this->brk;
    }

    /** Whether $len more bytes stay within the configured guest memory budget. */
    private function mappingFits(int $len): bool
    {
        return $len <= $this->config->maxMappedBytes - count($this->mem->prot) * Memory::PAGE_SIZE;
    }

    private function isFree(int $addr, int $len): bool
    {
        for ($p = $addr >> 12, $e = ($addr + $len - 1) >> 12; $p <= $e; $p++) {
            if (isset($this->mem->prot[$p])) {
                return false;
            }
        }
        return true;
    }

    private function sysSigaction(int $sig, int $act, int $old): int
    {
        if ($sig < 1 || $sig > 64 || $sig === 9 || $sig === 19) {
            return -Errno::EINVAL;
        }
        if ($old !== 0) {
            [$h, $f, $r] = $this->sigactions[$sig] ?? [0, 0, 0];
            $this->mem->writeBytes($old, pack('PPPP', $h, $f, $r, 0));
        }
        if ($act !== 0) {
            // Handlers are recorded but never invoked: the emulated process receives no signals.
            $this->sigactions[$sig] = [$this->mem->read64($act), $this->mem->read64($act + 8), $this->mem->read64($act + 16)];
        }
        return 0;
    }

    private function sysSocket(int $domain, int $type): int
    {
        if ($domain !== 2 && $domain !== 1) { // AF_INET, AF_UNIX
            return -Errno::EAFNOSUPPORT;
        }
        return $this->allocFd(new SocketFd($domain, $type & 0xF));
    }

    private function sysBind(int $fd): int
    {
        $s = $this->fds[$fd] ?? null;
        if (!$s instanceof SocketFd) {
            return -Errno::ENOTSOCK;
        }
        $s->state = SocketFd::BOUND;
        return 0;
    }

    private function sysConnect(int $fd, int $addr, int $len): int
    {
        $s = $this->fds[$fd] ?? null;
        if (!$s instanceof SocketFd) {
            return -Errno::ENOTSOCK;
        }
        $family = $this->mem->read16($addr);
        if ($family !== 2 || $len < 8) {
            return -Errno::ECONNREFUSED; // only IPv4 TCP to the database endpoint
        }
        $port = unpack('n', $this->mem->readBytes($addr + 2, 2))[1];
        $ip = inet_ntop($this->mem->readBytes($addr + 4, 4));
        $db = $this->config->database;
        if ($db === null || $ip !== $db->ip || $port !== $db->port) {
            if ($this->config->trace !== null) {
                ($this->config->trace)("connect to $ip:$port refused (not the configured database endpoint)");
            }
            return -Errno::ECONNREFUSED;
        }
        if ($db->connector !== null) {
            $this->fds[$fd] = $db->connector->connect();
            return 0;
        }
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client($db->streamUrl(), $errno, $errstr, $this->config->ioTimeout);
        if ($stream === false) {
            return -Errno::ECONNREFUSED;
        }
        stream_set_blocking($stream, true);
        stream_set_read_buffer($stream, 0);
        $s->attach($stream, $this->config->ioTimeout);
        $this->dbSockets[] = $s;
        return 0;
    }

    private function sysAccept(Cpu $cpu, int $fd, int $addr, int $lenPtr): int
    {
        $s = $this->fds[$fd] ?? null;
        if (!$s instanceof SocketFd || $s->state !== SocketFd::LISTENING) {
            return -Errno::EINVAL;
        }
        $input = array_shift($this->config->connections);
        if ($input === null) {
            // No more virtual clients: the guest would block here forever, so the run ends.
            // The guest retries accept() on EINTR, so a later run() continues correctly.
            $this->haltReason = 'accept';
            $cpu->halted = true;
            return -Errno::EINTR;
        }
        $conn = new VirtualConnFd($input);
        $this->accepted[] = $conn;
        if ($addr !== 0 && $lenPtr !== 0) {
            $this->mem->writeBytes($addr, pack('vnN', 2, 40000, 0x7F000001) . str_repeat("\0", 8));
            $this->mem->write32($lenPtr, 16);
        }
        return $this->allocFd($conn);
    }
}
