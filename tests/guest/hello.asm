; Minimal static Hello World: write(1, msg, len); exit_group(0)
bits 64
section .rodata
msg: db "Hello, World!", 10
len equ $ - msg
section .text
global _start
_start:
    mov eax, 1
    mov edi, 1
    lea rsi, [rel msg]
    mov edx, len
    syscall
    mov eax, 231
    xor edi, edi
    syscall
