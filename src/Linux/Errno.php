<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

/** Linux errno values used by the syscall layer (returned negated in RAX). */
final class Errno
{
    public const EPERM = 1;
    public const ENOENT = 2;
    public const EINTR = 4;
    public const EIO = 5;
    public const EBADF = 9;
    public const EAGAIN = 11;
    public const ENOMEM = 12;
    public const EACCES = 13;
    public const EFAULT = 14;
    public const EEXIST = 17;
    public const ENOTDIR = 20;
    public const EISDIR = 21;
    public const EINVAL = 22;
    public const EMFILE = 24;
    public const ENOTTY = 25;
    public const EFBIG = 27;
    public const ESPIPE = 29;
    public const EROFS = 30;
    public const EPIPE = 32;
    public const ERANGE = 34;
    public const ENOSYS = 38;
    public const ENOTSOCK = 88;
    public const EAFNOSUPPORT = 97;
    public const EADDRINUSE = 98;
    public const ETIMEDOUT = 110;
    public const ECONNREFUSED = 111;
    public const ENOTCONN = 107;
}
