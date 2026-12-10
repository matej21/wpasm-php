; Host-protection limits of the syscall layer; exits 0 when all hold, else the failed check's number.
bits 64
section .text
global _start
_start:
    ; 1: a 1 TiB anonymous mapping exceeds the guest memory budget -> -ENOMEM
    mov eax, 9
    xor edi, edi
    mov rsi, 1 << 40
    mov edx, 3
    mov r10d, 0x22
    mov r8, -1
    xor r9d, r9d
    syscall
    cmp rax, -12
    mov edi, 1
    jne fail
    ; 2: MAP_FIXED outside the 47-bit user address space -> -EINVAL
    mov eax, 9
    mov rdi, 1 << 62
    mov esi, 4096
    mov edx, 3
    mov r10d, 0x32
    mov r8, -1
    xor r9d, r9d
    syscall
    cmp rax, -22
    mov edi, 2
    jne fail
    ; 3: munmap of a 64 TiB range returns at once (walks mapped pages, not the range)
    mov eax, 11
    mov rdi, 0x100000000000
    mov rsi, 1 << 46
    syscall
    test rax, rax
    mov edi, 3
    jne fail
    ; 4: the stack is still mapped after the huge munmap (it lies outside the range)
    push 7
    pop rax
    cmp rax, 7
    mov edi, 4
    jne fail
    xor edi, edi
fail:
    mov eax, 231
    syscall
