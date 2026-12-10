; Milestone 2: the smallest program, exit_group(42)
bits 64
section .text
global _start
_start:
    mov eax, 231
    mov edi, 42
    syscall
