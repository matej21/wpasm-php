# Development-only toolbox: NASM, binutils (objdump/readelf/ld), GDB, Python.
FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends \
      nasm binutils gdb python3 make ca-certificates \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /work
