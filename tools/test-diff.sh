#!/usr/bin/env bash
# Differential instruction tests: generate NASM cases, run them natively (reference) and in the
# emulator, compare register/flag/memory dumps. Exit 1 on any mismatch.
# Usage: tools/test-diff.sh [family ...]   (SEED=n to change the random seed)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
B=tests/diff/build
rm -rf "$B"
tools/php tests/diff/gen.php "${SEED:-20261210}"
FAMS=("$@")
if [[ ${#FAMS[@]} -eq 0 ]]; then
    for f in "$B"/*.asm; do FAMS+=("$(basename "$f" .asm)"); done
fi
CMDS=""
for f in "${FAMS[@]}"; do
    CMDS+="nasm -f elf64 -O1 -o $B/$f.o $B/$f.asm && ld -static -nostdlib -o $B/$f $B/$f.o && ./$B/$f > $B/$f.native && "
done
docker run --rm --cpus 2 --network none -u "$(id -u):$(id -g)" -v "$ROOT:/work" -w /work wpasm-php-devtools sh -c "${CMDS}true"
PHP_CPUS=2 tools/php tests/diff/compare.php "${FAMS[@]}"
