<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

use WpasmPhp\Cpu\Cpu;
use WpasmPhp\Elf\ElfImage;
use WpasmPhp\Memory\Memory;

/** A guest process: ELF image loaded into a fresh address space, initial stack, CPU and kernel. */
final class Process
{
    public const STACK_TOP = 0x7ffffffff000;
    public const STACK_SIZE = 8 << 20;

    public readonly Memory $mem;
    public readonly Cpu $cpu;
    public readonly Kernel $kernel;

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    public function __construct(public readonly ElfImage $elf, array $argv, array $env, KernelConfig $config)
    {
        $this->mem = new Memory();
        $imageEnd = $this->load($elf);
        $this->kernel = new Kernel($this->mem, $config, $imageEnd);
        $this->cpu = new Cpu($this->mem, $this->kernel);
        $this->cpu->rip = $elf->entry;
        $this->cpu->r[4] = $this->buildStack($argv, $env);
    }

    private function load(ElfImage $elf): int
    {
        $end = 0;
        foreach ($elf->loadSegments as $seg) {
            $prot = (($seg['flags'] & ElfImage::PF_R) !== 0 ? Memory::PROT_READ : 0)
                | (($seg['flags'] & ElfImage::PF_W) !== 0 ? Memory::PROT_WRITE : 0)
                | (($seg['flags'] & ElfImage::PF_X) !== 0 ? Memory::PROT_EXEC : 0);
            $start = $seg['vaddr'] & ~Memory::PAGE_MASK;
            $stop = $seg['vaddr'] + $seg['memsz'];
            // Map writable first so the file contents can be copied in, then apply the real protection.
            $this->mem->map($start, $stop - $start, Memory::PROT_READ | Memory::PROT_WRITE);
            if ($seg['filesz'] > 0) {
                $this->mem->writeBytes($seg['vaddr'], substr($elf->data, $seg['offset'], $seg['filesz']));
            }
            $this->mem->map($start, $stop - $start, $prot);
            $end = max($end, $stop);
        }
        return $end;
    }

    /**
     * Linux initial process stack: argc, argv[], NULL, envp[], NULL, auxv, then the strings.
     *
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private function buildStack(array $argv, array $env): int
    {
        $this->mem->map(self::STACK_TOP - self::STACK_SIZE, self::STACK_SIZE, Memory::PROT_READ | Memory::PROT_WRITE);
        $sp = self::STACK_TOP;
        $put = function (string $bytes) use (&$sp): int {
            $sp -= strlen($bytes);
            $this->mem->writeBytes($sp, $bytes);
            return $sp;
        };
        $put("\0\0\0\0\0\0\0\0");
        $execfn = $put(($argv[0] ?? 'guest') . "\0");
        $envPtrs = [];
        foreach ($env as $k => $v) {
            $envPtrs[] = $put("$k=$v\0");
        }
        $argPtrs = [];
        foreach (array_reverse($argv) as $a) {
            $argPtrs[] = $put($a . "\0");
        }
        $argPtrs = array_reverse($argPtrs);
        $random = $put(random_bytes(16));
        $platform = $put("x86_64\0");
        $sp &= ~15;
        $auxv = [
            [6, Memory::PAGE_SIZE],         // AT_PAGESZ
            [3, $this->programHeaderAddr()], // AT_PHDR
            [4, 56],                         // AT_PHENT
            [5, $this->programHeaderCount()], // AT_PHNUM
            [9, $this->elf->entry],          // AT_ENTRY
            [11, 1000], [12, 1000], [13, 1000], [14, 1000], // AT_UID, EUID, GID, EGID
            [23, 0],                         // AT_SECURE
            [25, $random],                   // AT_RANDOM
            [15, $platform],                 // AT_PLATFORM
            [31, $execfn],                   // AT_EXECFN
            [0, 0],                          // AT_NULL
        ];
        $words = [count($argv), ...$argPtrs, 0, ...$envPtrs, 0];
        foreach ($auxv as [$k, $v]) {
            $words[] = $k;
            $words[] = $v;
        }
        // rsp must be 16-byte aligned at the entry point (pointing at argc).
        if ((count($words) & 1) === 1) {
            $words[] = 0;
        }
        $sp -= count($words) * 8;
        $this->mem->writeBytes($sp, pack('P*', ...$words));
        return $sp;
    }

    private function programHeaderAddr(): int
    {
        $phoff = unpack('P', $this->elf->data, 32)[1];
        $first = $this->elf->loadSegments[0];
        return $first['vaddr'] - $first['offset'] + $phoff;
    }

    private function programHeaderCount(): int
    {
        return unpack('v', $this->elf->data, 56)[1];
    }
}
