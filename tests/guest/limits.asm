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
    ; 5: rep stosb over 4 MiB (several resumed executions) fills every byte
    mov eax, 9
    xor edi, edi
    mov esi, 4 << 20
    mov edx, 3
    mov r10d, 0x22
    mov r8, -1
    xor r9d, r9d
    syscall
    mov rbx, rax
    mov rdi, rbx
    mov ecx, 4 << 20
    mov al, 0x5a
    rep stosb
    test rcx, rcx
    mov edi, 5
    jne fail
    cmp byte [rbx + (4 << 20) - 1], 0x5a
    jne fail
    ; 6: rep movsb of 2 MiB lands entirely; RSI/RDI end past the ranges
    mov byte [rbx], 0x11
    mov byte [rbx + (2 << 20) - 1], 0x22
    mov rsi, rbx
    lea rdi, [rbx + (2 << 20)]
    mov ecx, 2 << 20
    rep movsb
    mov r12, rdi
    mov edi, 6
    cmp byte [rbx + (2 << 20)], 0x11
    jne fail
    cmp byte [rbx + (4 << 20) - 1], 0x22
    jne fail
    lea rax, [rbx + (4 << 20)]
    cmp r12, rax
    jne fail
    ; 7: backward rep stosd over 10000 elements (element loop, resumed 3 times)
    std
    lea rdi, [rbx + 40000 - 4]
    mov ecx, 10000
    mov eax, 0x01020304
    rep stosd
    cld
    mov r12, rdi
    mov edi, 7
    cmp dword [rbx], 0x01020304
    jne fail
    lea rax, [rbx - 4]
    cmp r12, rax
    jne fail
    xor edi, edi
fail:
    mov eax, 231
    syscall
