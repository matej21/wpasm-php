<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

/** Syscall names for traces and statistics. */
final class Syscalls
{
    private const NAMES = [
        0 => 'read', 1 => 'write', 2 => 'open', 3 => 'close', 4 => 'stat', 5 => 'fstat', 6 => 'lstat',
        7 => 'poll', 8 => 'lseek', 9 => 'mmap', 10 => 'mprotect', 11 => 'munmap', 12 => 'brk',
        13 => 'rt_sigaction', 14 => 'rt_sigprocmask', 15 => 'rt_sigreturn', 16 => 'ioctl', 19 => 'readv',
        20 => 'writev', 21 => 'access', 35 => 'nanosleep', 39 => 'getpid', 41 => 'socket', 42 => 'connect',
        43 => 'accept', 44 => 'sendto', 45 => 'recvfrom', 48 => 'shutdown', 49 => 'bind', 50 => 'listen',
        54 => 'setsockopt', 55 => 'getsockopt', 57 => 'fork', 60 => 'exit', 61 => 'wait4', 62 => 'kill',
        72 => 'fcntl', 79 => 'getcwd', 80 => 'chdir', 82 => 'rename', 83 => 'mkdir', 87 => 'unlink',
        90 => 'chmod', 96 => 'gettimeofday', 102 => 'getuid', 158 => 'arch_prctl', 201 => 'time',
        217 => 'getdents64', 228 => 'clock_gettime', 231 => 'exit_group', 232 => 'epoll_wait',
        233 => 'epoll_ctl', 257 => 'openat', 288 => 'accept4', 291 => 'epoll_create1', 318 => 'getrandom',
        425 => 'io_uring_setup', 426 => 'io_uring_enter', 427 => 'io_uring_register',
    ];

    public static function name(int $nr): string
    {
        return self::NAMES[$nr] ?? "sys_$nr";
    }
}
