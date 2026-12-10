; A REP STOSB with a huge count faults at the first unmapped page instead of building a
; terabyte buffer or looping: the emulator reports a page fault (exit 139) promptly.
bits 64
section .text
global _start
_start:
    lea rdi, [rel buf]
    mov rcx, 1 << 40
    xor eax, eax
    rep stosb
    mov eax, 231
    xor edi, edi
    syscall
section .bss
buf: resb 4096
