<?php

declare(strict_types=1);

namespace WpasmPhp\Memory;

/**
 * Sparse guest virtual address space.
 *
 * Each 4 KiB page that has been written is a packed PHP array of 512 64-bit words (little-endian
 * byte order inside each word, signed PHP int representation). Mapped pages that were never
 * written are absent from $pages and read as zero. Benchmarks (docs/analysis/memory-bench.md)
 * showed word arrays are 5-20x faster than string pages for the aligned 64-bit accesses that
 * dominate the guest, while byte accesses stay comparable.
 *
 * The CPU inlines the aligned fast paths and calls the methods here for everything else.
 */
final class Memory
{
    public const PAGE_SHIFT = 12;
    public const PAGE_SIZE = 4096;
    public const PAGE_MASK = 4095;
    public const PROT_READ = 1;
    public const PROT_WRITE = 2;
    public const PROT_EXEC = 4;

    /** @var array<int, array<int, int>> page number => 512 words */
    public array $pages = [];

    /** @var array<int, int> page number => PROT_* bits, for every mapped page */
    public array $prot = [];

    /** @var array<int, true> mapped pages without PROT_WRITE (checked by the CPU write fast path) */
    public array $readOnly = [];

    /** @var list<int> */
    private static array $zeroPage = [];

    /** Bytes of the most recent faulting access, for diagnostics. */
    public int $lastFaultAddr = 0;

    public function __construct()
    {
        if (self::$zeroPage === []) {
            self::$zeroPage = array_fill(0, 512, 0);
        }
    }

    public function map(int $addr, int $len, int $prot): void
    {
        if ($len <= 0) {
            return;
        }
        $first = $addr >> self::PAGE_SHIFT;
        $last = ($addr + $len - 1) >> self::PAGE_SHIFT;
        for ($p = $first; $p <= $last; $p++) {
            $this->prot[$p] = $prot;
            if (($prot & self::PROT_WRITE) === 0) {
                $this->readOnly[$p] = true;
            } else {
                unset($this->readOnly[$p]);
            }
        }
    }

    public function unmap(int $addr, int $len): void
    {
        if ($len <= 0) {
            return;
        }
        $first = $addr >> self::PAGE_SHIFT;
        $last = ($addr + $len - 1) >> self::PAGE_SHIFT;
        // A range larger than the mapped set: walk the mapped pages instead of the range.
        $range = $last - $first + 1 > count($this->prot) ? array_keys($this->prot) : range($first, $last);
        foreach ($range as $p) {
            if ($p >= $first && $p <= $last) {
                unset($this->prot[$p], $this->pages[$p], $this->readOnly[$p]);
            }
        }
    }

    public function protect(int $addr, int $len, int $prot): bool
    {
        $first = $addr >> self::PAGE_SHIFT;
        $last = ($addr + $len - 1) >> self::PAGE_SHIFT;
        for ($p = $first; $p <= $last; $p++) {
            if (!isset($this->prot[$p])) {
                return false;
            }
        }
        $this->map($addr, $len, $prot);
        return true;
    }

    public function isMapped(int $addr, int $len = 1): bool
    {
        $first = $addr >> self::PAGE_SHIFT;
        $last = ($addr + max(1, $len) - 1) >> self::PAGE_SHIFT;
        for ($p = $first; $p <= $last; $p++) {
            if (!isset($this->prot[$p])) {
                return false;
            }
        }
        return true;
    }

    /** Lowest page-aligned free range of $len bytes at or above $hint. */
    public function findFree(int $hint, int $len): int
    {
        $pages = ($len + self::PAGE_MASK) >> self::PAGE_SHIFT;
        $p = $hint >> self::PAGE_SHIFT;
        while (true) {
            $ok = true;
            for ($i = 0; $i < $pages; $i++) {
                if (isset($this->prot[$p + $i])) {
                    $p = $p + $i + 1;
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $p << self::PAGE_SHIFT;
            }
        }
    }

    /**
     * Page for reading; zero page for mapped-but-untouched pages.
     *
     * @return array<int, int>
     */
    private function readPage(int $p, int $addr): array
    {
        if (isset($this->pages[$p])) {
            return $this->pages[$p];
        }
        if (!isset($this->prot[$p]) || ($this->prot[$p] & self::PROT_READ) === 0) {
            $this->lastFaultAddr = $addr;
            throw new MemoryFault($addr, 'read');
        }
        return self::$zeroPage;
    }

    private function ensureWritable(int $p, int $addr): void
    {
        if (isset($this->pages[$p]) && !isset($this->readOnly[$p])) {
            return;
        }
        if (!isset($this->prot[$p]) || ($this->prot[$p] & self::PROT_WRITE) === 0) {
            $this->lastFaultAddr = $addr;
            throw new MemoryFault($addr, 'write');
        }
        $this->pages[$p] = self::$zeroPage;
    }

    public function read8(int $a): int
    {
        $page = $this->readPage($a >> 12, $a);
        return ($page[($a >> 3) & 511] >> (($a & 7) << 3)) & 0xFF;
    }

    public function read16(int $a): int
    {
        return $this->readN($a, 2);
    }

    public function read32(int $a): int
    {
        return $this->readN($a, 4);
    }

    public function read64(int $a): int
    {
        return $this->readN($a, 8);
    }

    /** Little-endian unsigned read of 1..8 bytes (64-bit reads return the signed PHP int). */
    public function readN(int $a, int $n): int
    {
        $sh = ($a & 7) << 3;
        $bits = $n << 3;
        $page = $this->readPage($a >> 12, $a);
        $w = ($a >> 3) & 511;
        $word = $page[$w];
        if ($sh + $bits <= 64) {
            if ($bits === 64) {
                return $word;
            }
            return ($word >> $sh) & ((1 << $bits) - 1);
        }
        // Spans two words, possibly two pages.
        $lo = ($word >> $sh) & ((1 << (64 - $sh)) - 1);
        $na = ($a | 7) + 1;
        $next = $w === 511 ? $this->readPage($na >> 12, $na)[0] : $page[$w + 1];
        $v = $lo | ($next << (64 - $sh));
        if ($bits < 64) {
            $v &= (1 << $bits) - 1;
        }
        return $v;
    }

    public function write8(int $a, int $v): void
    {
        $p = $a >> 12;
        $this->ensureWritable($p, $a);
        $w = ($a >> 3) & 511;
        $sh = ($a & 7) << 3;
        $this->pages[$p][$w] = ($this->pages[$p][$w] & ~(0xFF << $sh)) | (($v & 0xFF) << $sh);
    }

    public function write16(int $a, int $v): void
    {
        $this->writeN($a, $v, 2);
    }

    public function write32(int $a, int $v): void
    {
        $this->writeN($a, $v, 4);
    }

    public function write64(int $a, int $v): void
    {
        $this->writeN($a, $v, 8);
    }

    /** Little-endian write of the low $n (1..8) bytes of $v. */
    public function writeN(int $a, int $v, int $n): void
    {
        $sh = ($a & 7) << 3;
        $bits = $n << 3;
        if ($sh + $bits <= 64) {
            $p = $a >> 12;
            $this->ensureWritable($p, $a);
            $w = ($a >> 3) & 511;
            if ($bits === 64) {
                $this->pages[$p][$w] = $v;
                return;
            }
            $mask = ((1 << $bits) - 1) << $sh;
            $this->pages[$p][$w] = ($this->pages[$p][$w] & ~$mask) | (($v << $sh) & $mask);
            return;
        }
        // Split at the word boundary: check both halves before writing either.
        $na = ($a | 7) + 1;
        $loBytes = 8 - ($a & 7);
        $p2 = $na >> 12;
        $this->ensureWritable($a >> 12, $a);
        $this->ensureWritable($p2, $na);
        $this->writeN($a, $v, $loBytes);
        $hi = $v >> ($loBytes << 3);
        $this->writeN($na, $hi, $n - $loBytes);
    }

    /** Copy $len guest bytes out as a binary string. */
    public function readBytes(int $a, int $len): string
    {
        if ($len <= 0) {
            return '';
        }
        $out = '';
        while ($len > 0) {
            $p = $a >> 12;
            $off = $a & self::PAGE_MASK;
            $chunk = min($len, self::PAGE_SIZE - $off);
            $page = $this->readPage($p, $a);
            $w0 = $off >> 3;
            $w1 = ($off + $chunk + 7) >> 3;
            $bytes = pack('P*', ...array_slice($page, $w0, $w1 - $w0));
            $out .= substr($bytes, $off & 7, $chunk);
            $a += $chunk;
            $len -= $chunk;
        }
        return $out;
    }

    /** Copy a binary string into guest memory. */
    public function writeBytes(int $a, string $data): void
    {
        $len = strlen($data);
        $pos = 0;
        // Check every page first so a fault leaves memory unchanged.
        for ($p = $a >> 12, $last = ($a + $len - 1) >> 12; $len > 0 && $p <= $last; $p++) {
            $this->ensureWritable($p, max($a, $p << 12));
        }
        while ($pos < $len) {
            $p = $a >> 12;
            $off = $a & self::PAGE_MASK;
            $chunk = min($len - $pos, self::PAGE_SIZE - $off);
            $w0 = $off >> 3;
            $w1 = ($off + $chunk + 7) >> 3;
            $page = $this->pages[$p];
            $headPad = $off & 7;
            $tailPad = ($w1 << 3) - ($off + $chunk);
            // Merge partial words at both ends with the existing bytes.
            $orig = pack('P*', ...array_slice($page, $w0, $w1 - $w0));
            $merged = substr($orig, 0, $headPad) . substr($data, $pos, $chunk) . ($tailPad > 0 ? substr($orig, -$tailPad) : '');
            $words = unpack('P*', $merged);
            $i = $w0;
            foreach ($words as $word) {
                $page[$i++] = $word;
            }
            $this->pages[$p] = $page;
            $a += $chunk;
            $pos += $chunk;
        }
    }

    public function fill(int $a, int $byte, int $len): void
    {
        if ($len > 0) {
            $this->writeBytes($a, str_repeat(chr($byte & 0xFF), $len));
        }
    }

    /** Read a NUL-terminated string (without the terminator), at most $max bytes. */
    public function readCString(int $a, int $max = 4096): string
    {
        $out = '';
        while (strlen($out) < $max) {
            $chunkLen = min($max - strlen($out), self::PAGE_SIZE - ($a & self::PAGE_MASK));
            $chunk = $this->readBytes($a, $chunkLen);
            $nul = strpos($chunk, "\0");
            if ($nul !== false) {
                return $out . substr($chunk, 0, $nul);
            }
            $out .= $chunk;
            $a += $chunkLen;
        }
        return $out;
    }

    /** Bytes of guest memory currently backed by PHP arrays. */
    public function residentBytes(): int
    {
        return count($this->pages) * self::PAGE_SIZE;
    }
}
