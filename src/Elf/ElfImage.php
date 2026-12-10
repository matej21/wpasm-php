<?php

declare(strict_types=1);

namespace WpasmPhp\Elf;

/** A parsed ELF64 little-endian static executable (ET_EXEC, x86-64). */
final class ElfImage
{
    public const PF_X = 1;
    public const PF_W = 2;
    public const PF_R = 4;

    /**
     * @param list<array{vaddr: int, memsz: int, filesz: int, offset: int, flags: int}> $loadSegments
     * @param array<string, int> $symbols name => address (diagnostics only)
     */
    private function __construct(
        public readonly string $data,
        public readonly int $entry,
        public readonly array $loadSegments,
        public readonly array $symbols,
    ) {
    }

    public static function fromFile(string $path): self
    {
        $data = file_get_contents($path);
        if ($data === false) {
            throw new ElfError("cannot read $path");
        }
        return self::fromString($data);
    }

    public static function fromString(string $data): self
    {
        if (strlen($data) < 64 || substr($data, 0, 4) !== "\x7fELF") {
            throw new ElfError('not an ELF file');
        }
        if (ord($data[4]) !== 2 || ord($data[5]) !== 1) {
            throw new ElfError('only ELF64 little-endian is supported');
        }
        $h = unpack('vtype/vmachine/Vversion/Pentry/Pphoff/Pshoff/Vflags/vehsize/vphentsize/vphnum/vshentsize/vshnum/vshstrndx', $data, 16);
        if ($h === false) {
            throw new ElfError('truncated ELF header');
        }
        if ($h['type'] !== 2) {
            throw new ElfError('only ET_EXEC executables are supported (no PIE, no dynamic linking)');
        }
        if ($h['machine'] !== 62) {
            throw new ElfError('not an x86-64 executable');
        }
        $segments = [];
        for ($i = 0; $i < $h['phnum']; $i++) {
            $off = $h['phoff'] + $i * $h['phentsize'];
            $ph = unpack('Vtype/Vflags/Poffset/Pvaddr/Ppaddr/Pfilesz/Pmemsz/Palign', $data, $off);
            if ($ph === false) {
                throw new ElfError('truncated program header');
            }
            if ($ph['type'] === 3) {
                throw new ElfError('PT_INTERP present: dynamically linked executables are not supported');
            }
            if ($ph['type'] !== 1 || $ph['memsz'] === 0) {
                continue;
            }
            if ($ph['filesz'] > $ph['memsz'] || $ph['offset'] + $ph['filesz'] > strlen($data)) {
                throw new ElfError('invalid PT_LOAD segment');
            }
            $segments[] = [
                'vaddr' => $ph['vaddr'],
                'memsz' => $ph['memsz'],
                'filesz' => $ph['filesz'],
                'offset' => $ph['offset'],
                'flags' => $ph['flags'],
            ];
        }
        if ($segments === []) {
            throw new ElfError('no PT_LOAD segments');
        }
        return new self($data, $h['entry'], $segments, self::readSymbols($data, $h));
    }

    /**
     * @param array<string, int> $h
     * @return array<string, int>
     */
    private static function readSymbols(string $data, array $h): array
    {
        $symbols = [];
        $sections = [];
        for ($i = 0; $i < $h['shnum']; $i++) {
            $sh = unpack('Vname/Vtype/Pflags/Paddr/Poffset/Psize/Vlink/Vinfo/Paddralign/Pentsize', $data, $h['shoff'] + $i * $h['shentsize']);
            if ($sh === false) {
                return [];
            }
            $sections[] = $sh;
        }
        foreach ($sections as $sh) {
            if ($sh['type'] !== 2 || $sh['entsize'] !== 24 || !isset($sections[$sh['link']])) {
                continue;
            }
            $strtab = $sections[$sh['link']];
            $count = intdiv($sh['size'], 24);
            for ($i = 1; $i < $count; $i++) {
                $s = unpack('Vname/Cinfo/Cother/vshndx/Pvalue/Psize', $data, $sh['offset'] + $i * 24);
                if ($s === false || $s['value'] === 0 || $s['shndx'] === 0) {
                    continue;
                }
                $nameOff = $strtab['offset'] + $s['name'];
                $end = strpos($data, "\0", $nameOff);
                if ($end === false) {
                    continue;
                }
                $symbols[substr($data, $nameOff, $end - $nameOff)] = $s['value'];
            }
        }
        return $symbols;
    }
}
