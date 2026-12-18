#!/bin/sh
# Development-only; build the pinned SQLite 3.40.1 test oracle from the supplied source archive.
set -eu
if [ "$#" -ne 2 ]; then echo "Usage: $0 sqlite-src-3400100.zip /absolute/output/libsqlite3.so" >&2; exit 2; fi
archive=$(realpath "$1"); output=$(realpath -m "$2"); work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT HUP INT TERM
unzip -q "$archive" -d "$work"
cd "$work/sqlite-src-3400100"
# 3.40.1 predates C23, which newer compilers use by default.
./configure --disable-shared --enable-static --disable-readline --disable-tcl CC='gcc -std=gnu17'
make -j2 sqlite3.c BCC='gcc -std=gnu17'
mkdir -p "$(dirname "$output")"
# O0 reproduces the functional oracle build; never use its speed as a fair benchmark.
# Math functions are on in the distribution builds the tests were written against.
gcc -std=gnu17 -O0 -fPIC -shared -DSQLITE_ENABLE_MATH_FUNCTIONS sqlite3.c -o "$output" -lpthread -ldl -lm
printf '%s\n' "$output"
