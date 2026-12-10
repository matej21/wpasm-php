# WPASM-PHP — Running WordPress in PHP by emulating x86-64 assembly

## Mission

Build a pure PHP userspace x86-64 emulator capable of running the
original, unmodified WPASM binary.

Target repository:
https://github.com/cullenwebber/wpasm

WPASM is a reimplementation of WordPress in x86-64 NASM assembly.
It produces a statically linked Linux ELF executable with no libc.

Our goal is to bring WordPress back to PHP in the most unnecessarily
complicated way possible.

The ultimate deliverable is a directory that can be uploaded to a
regular shared PHP hosting provider and serve a working WordPress
website by executing the WPASM binary inside a PHP-based x86-64
emulator.

Yes, this is ridiculous. That's the point.

## Hard requirements

- PHP 8.3+.
- Pure PHP implementation.
- No FFI.
- No native PHP extensions beyond standard commonly available ones.
- No external processes at runtime.
- No shell_exec, exec, system, proc_open, etc. at runtime.
- No QEMU, Unicorn, or other existing CPU emulators at runtime.
- No transpilation of assembly or machine code into PHP.
- No eval-based JIT.
- No modifications to the WPASM source code or binary.
- No replacement of guest functions with PHP implementations.
- No special-casing individual guest instruction addresses.
- Actually fetch, decode, and execute x86-64 machine instructions.
- All guest interaction with the outside world must go through
  emulated Linux syscalls.

Development and testing tools are unrestricted. You may use NASM,
objdump, readelf, GDB, native Linux execution, Docker, Python,
and reference emulators during development.

## Approach

This is a purpose-built userspace emulator for a specific executable.

Do not attempt to implement the entire x86-64 architecture or boot
a Linux kernel.

Implement only what the target binary actually needs, while keeping
the emulator architecture generic and extensible.

Start by cloning and building the target repository. Pin the exact
upstream commit used for development.

Analyze the resulting ELF binary using disassembly and inspect the
upstream assembly sources.

Produce an inventory of:

- Instruction mnemonics
- Actual opcode encodings
- Operand sizes
- Addressing modes
- SIMD instructions
- Linux syscalls
- Memory requirements
- Startup sequence
- FastCGI request lifecycle

Use this inventory to guide implementation.

Do not spend weeks implementing instructions that will never execute.

## Architecture

### 1. ELF loader

Implement a minimal ELF64 Linux executable loader.

Support:

- ELF64 little-endian executables
- PT_LOAD segments
- BSS zero initialization
- Virtual address mappings
- Initial stack
- argc, argv, envp
- Auxiliary vector entries where required
- Execution starting at the original ELF entry point

No dynamic linker is required for the target.

### 2. Guest memory

Implement an efficient virtual address space using PHP binary strings.

Avoid PHP arrays containing individual bytes.

Consider:

- Sparse memory mappings
- Lazy page allocation
- Large contiguous segments
- Efficient little-endian reads and writes
- Fast paths for aligned and unaligned accesses
- Bulk memory operations using native PHP string functions
- Guest memory bounds checking
- Separate read-only, executable and writable mappings

Benchmark different representations before committing to expensive
abstractions.

PHP string copy-on-write behavior is particularly important.

The emulator must never allocate memory proportional to the highest
guest virtual address.

### 3. CPU

Implement:

- 16 general-purpose 64-bit registers
- RIP
- RFLAGS
- XMM registers as needed
- Register aliasing
- Partial register writes
- Correct zero extension of 32-bit register writes
- High-byte registers
- Correct operand-width semantics

Pay special attention to:

- PHP signed integer overflow converting values into floats
- Unsigned comparisons
- Logical vs arithmetic shifts
- Carry and borrow
- Signed overflow
- 64-bit wrapping arithmetic
- 128-bit intermediate results for multiplication and division
- Correct flag behavior

Do not depend on GMP or BCMath.

Implement fixed-width arithmetic using appropriate splitting into
smaller integer components where necessary.

### 4. Instruction decoder

Implement a real x86-64 machine code decoder supporting the subset
required by WPASM.

Include:

- Legacy prefixes
- REX prefixes
- Operand-size overrides
- One-byte and multi-byte opcodes
- ModR/M
- SIB
- Displacements
- Immediate operands
- RIP-relative addressing
- REP and LOCK prefixes
- Relevant SSE encodings

Keep decoding separate from execution where practical.

Decoded instruction caching is allowed and encouraged.

Interpreting cached decoded instructions is allowed.

Generating executable PHP code from guest instructions is forbidden.

### 5. Instruction execution

Implement instructions incrementally based on the actual binary.

Expected categories include:

- MOV, MOVZX, MOVSXD, LEA
- PUSH, POP, CALL, RET
- ADD, ADC, SUB, CMP, INC, DEC, NEG
- AND, OR, XOR, NOT, TEST
- SHL, SHR, ROL and related operations
- MUL, IMUL, DIV, IDIV, CQO
- Conditional jumps and SETcc
- Bit manipulation
- String instructions and REP prefixes
- Atomic instructions under single-threaded execution
- Required SSE2 integer operations
- Required scalar floating-point operations
- SYSCALL

Share implementations between related instruction variants.

Implement correct architectural semantics, including flags.
Undefined flags do not need to match a particular physical CPU.

### 6. Linux syscall emulation

Implement a minimal Linux x86-64 userspace syscall compatibility layer.

Use the actual Linux syscall ABI.

Provide a virtual file descriptor table supporting:

- Standard input/output/error
- Regular files
- Virtual FastCGI sockets
- Real TCP streams for MySQL

Implement only required syscalls.

Expected syscall families include:

- read, write, writev, close
- open, stat, fstat, lseek
- mmap, munmap, mprotect
- clock_gettime, gettimeofday
- socket, connect, poll
- bind, listen, accept, setsockopt
- getpid
- rt_sigaction
- exit_group

Use negative Linux errno results where appropriate.

Unsupported optional syscalls may return ENOSYS where the guest
correctly handles that result.

Avoid implementing process management, io_uring and epoll unless
actually required by the selected execution mode.

Guest filesystem access must be confined to a configured virtual
filesystem root. Network access must be restricted to the configured
database endpoint.

### 7. FastCGI integration

WPASM has a built-in FastCGI server.

Use its existing FastCGI mode with:

WP_HTTP_PORT=0
WP_FCGI_CHILDREN=1
WP_TURBO=0

Verify these settings against the upstream source.

Do not run an actual listening server inside PHP.

Instead, emulate a virtual FastCGI connection at the syscall layer.

For each incoming PHP HTTP request:

1. Construct a valid FastCGI request using PHP request information.
2. Start the guest executable.
3. Emulate socket, bind and listen.
4. Return a virtual client descriptor from accept.
5. Supply FastCGI records through read.
6. Capture outgoing FastCGI records through write and writev.
7. Parse FCGI_STDOUT, FCGI_STDERR and FCGI_END_REQUEST.
8. Forward the resulting HTTP status, headers and body to the client.
9. Stop emulation after the request completes.

Support an equivalent CLI mode for development and testing.

Example desired interface:

php bin/run.php --request=/
php bin/run.php --request=/wp-admin/
php bin/run.php --request=/ --stats

The same guest binary should work under both CLI and web execution.

### 8. Database

Use a real MySQL or MariaDB instance.

WPASM already implements the MySQL wire protocol in assembly.

Allow that implementation to execute normally inside the emulator.

Map guest TCP socket operations to PHP streams.

Do not replace the guest MySQL implementation with PDO, mysqli,
SQL translation or PHP-level database calls.

Provide a reproducible local database setup using the original
WPASM schema and seed data.

## Testing strategy

Build a differential instruction testing harness early.

For each supported instruction or instruction family:

- Generate representative machine code.
- Execute it on a native x86-64 reference CPU or reference emulator.
- Execute it in our PHP emulator.
- Compare registers, defined flags and memory changes.
- Include randomized test cases and edge cases.

Especially test:

- Zero
- Minus one
- Minimum and maximum signed integers
- Unsigned maximum values
- Carry and overflow
- Sign extension
- Partial register writes
- Division edge cases
- Unaligned memory accesses
- Complex addressing modes

Keep regression tests for every emulator bug discovered while
running WPASM.

Also implement integration tests using small standalone NASM
executables before attempting the complete application.

## Debugging

Provide useful developer tooling:

- Instruction counter
- Instruction execution limits
- Execution timeout
- Register dumps
- Recent instruction history
- Syscall tracing
- Optional instruction tracing
- Unsupported opcode diagnostics
- Memory access diagnostics
- Per-opcode execution statistics
- Guest stack inspection

When encountering an unsupported instruction, print enough
information to immediately implement and test it.

Include guest RIP, raw instruction bytes, relevant registers and
surrounding execution history.

Diagnostics must be optional and cheap when disabled.

## Performance

Correctness comes first, but performance is part of the project.

Measure:

- Guest instructions per second
- Total executed guest instructions per request
- Guest startup time
- Request processing time
- Database waiting time
- Peak PHP memory usage
- Most frequently executed instructions
- Most expensive emulator operations

Potential optimizations include:

- Decoded instruction caching
- Decoded basic block caching
- Flat register storage
- Efficient binary string operations
- Lazy flag evaluation
- Specialized interpreter paths for common operand combinations
- Bulk handling of REP string instructions
- Persistent immutable decode caches

All optimizations must preserve instruction-level emulation.

No replacement of guest application logic with host application logic.

Do not optimize based on assumptions. Profile first.

## Milestones

Work through these milestones autonomously.

1. Build and analyze the original WPASM binary.
2. Load an ELF executable and execute a minimal exit syscall.
3. Execute a standalone assembly Hello World program.
4. Implement and validate the core integer instruction set.
5. Execute WPASM startup.
6. Reach the FastCGI accept loop.
7. Feed a synthetic FastCGI request.
8. Establish a real MySQL connection from the emulated guest.
9. Render the first database-backed WordPress homepage.
10. Serve the homepage through a PHP web entry point.
11. Verify additional routes, posts and admin functionality.
12. Profile and optimize the emulator.
13. Prepare a shared-hosting deployment package.

The primary milestone is a real, database-backed WordPress homepage
rendered entirely by the unmodified WPASM executable running inside
the PHP emulator.

Do not stop after implementing the emulator skeleton.

## Definition of done

The project is successful when:

- The original WPASM ELF executable runs inside pure PHP.
- A real HTTP request produces a real WordPress homepage.
- The HTML is generated by the emulated assembly code.
- Database content comes from a real MySQL instance.
- Changing a post in the database changes the rendered output.
- No external executable is required at runtime.
- The project includes reproducible setup instructions.
- Tests and benchmarks can be run locally.
- Remaining compatibility limitations are documented honestly.

Compare the generated response against native WPASM running with
the same database, configuration and request parameters.

Account for nondeterministic content such as timestamps.

## Working style

You have permission to make implementation decisions autonomously.

Use parallel subagents where useful, particularly for instruction
families, syscall implementation, differential testing and profiling.
Establish shared interfaces before splitting the work.

Maintain a PROGRESS.md with milestones, architectural decisions,
known issues and current execution blockers.

Make incremental git commits at meaningful working milestones.

When execution encounters an unimplemented instruction:

1. Identify it.
2. Implement it.
3. Add a regression test.
4. Run the guest again.
5. Repeat.

When execution encounters incorrect behavior, compare against
native execution and isolate the first point of divergence.

Do not ask me for routine implementation decisions.

Do not stop to present a plan and wait for approval.

Continue implementing, testing and debugging until the primary
milestone is achieved or you encounter a genuine external blocker.

Never claim success without actually running the target binary
and verifying the generated output.

## Project branding

Name: WPASM-PHP

Tagline:

WordPress, rewritten in assembly, running in PHP,
because regular PHP was too fast.