#!/usr/bin/env bash
# Assemble and link standalone NASM test programs: tools/nasm-build.sh tests/guest/foo.asm ... -> tests/guest/build/foo
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
mkdir -p "$ROOT/tests/guest/build"
CMDS=""
for src in "$@"; do
    rel="$(realpath --relative-to="$ROOT" "$src")"
    name="$(basename "$src" .asm)"
    CMDS+="nasm -f elf64 -o /tmp/$name.o $rel && ld -static -nostdlib -o tests/guest/build/$name /tmp/$name.o && "
done
docker run --rm --cpus 2 --network none -u "$(id -u):$(id -g)" -v "$ROOT:/work" -w /work wpasm-php-devtools sh -c "${CMDS}true"
