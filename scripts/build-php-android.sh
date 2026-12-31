#!/usr/bin/env bash
#
# build-php-android.sh — cross-compile a self-contained PHP CLI for Android.
#
# Plan: todo/STANDALONE-APP-PLAN.md — P0-T1 (decisions D5, D6, D7, D30).
#
# Why the output is called libphp.so although it is an executable: Android 10+ refuses
# exec() on files inside the app's writable home directory, so the runtime has to be
# unpacked into applicationInfo.nativeLibraryDir — where the APK installer only puts
# files named lib*.so (D5). Everything PHP needs is linked in *statically* (D30), so that
# single file is the whole runtime: no extension_dir, no dlopen, nothing else to ship.
#
# Usage:
#   scripts/build-php-android.sh <abi>          # arm64-v8a (phones) | x86_64 (CI emulator)
#
# Environment:
#   ANDROID_NDK_ROOT (or NDK / ANDROID_NDK_HOME)  required — NDK r27+ (CI uses r28)
#   ANDROID_API=28        API level the runtime is compiled for (app minSdk, D3)
#   PHP_VERSION=8.6.1     D6: same major.minor as the Dockerfile; PHP_SHA256 overrides the pin
#   JOBS=$(nproc)
#   WORK_DIR  default $TMPDIR/php-android-build   (sources + build trees)
#   PREFIX    default $WORK_DIR/<abi>/prefix      (installed static deps)
#   OUT_DIR   default dist/php-android
#   SKIP_DEPS=1   reuse an existing $PREFIX (PHP only — used by the CI cache hit)
#
# Output:
#   $OUT_DIR/<abi>/libphp.so        stripped, sha256 recorded
#   $OUT_DIR/<abi>/build-info.json  version + abi + api + flags + sha256 + size
#
# Requires on the build machine: NDK (clang, llvm-ar, llvm-readelf, llvm-strip),
# cmake + ninja (libjpeg-turbo), GNU make, curl, tar, and a *host* php >= 8.1 in PATH
# (php-src's `PHP_PROG_PHP` needs it for build/gen_stub.php).
#
set -euo pipefail

die()  { echo "FAILED: $*" >&2; exit 1; }
log()  { printf '\n=== %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }

usage() {
    sed -n '3,32p' "$0" | sed 's/^# \{0,1\}//'
}

# ── pinned inputs ───────────────────────────────────────────────────────────────
# Every tarball is verified: this step builds the binary that ships inside the APK.
PHP_VERSION=${PHP_VERSION:-8.6.1}
PHP_SHA256=${PHP_SHA256:-32684d9c10e9a412d7eec42697010f08eeef7fa225f28fef20fda95740c24018}
ANDROID_API=${ANDROID_API:-28}
SKIP_DEPS=${SKIP_DEPS:-0}
JOBS=${JOBS:-$(nproc)}

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
WORK_DIR=${WORK_DIR:-${TMPDIR:-/tmp}/php-android-build}
OUT_DIR=${OUT_DIR:-$ROOT_DIR/dist/php-android}
SRC_DIR=$WORK_DIR/src

# ── helpers ─────────────────────────────────────────────────────────────────────
# fetch <name> <top-dir> <url> <sha256>
# Downloads once into $SRC_DIR, verifies the checksum, extracts, exports DEP_DIR.
fetch() {
    local name=$1 topdir=$2 url=$3 sha=$4 tgz="$SRC_DIR/$1.tar.gz"
    mkdir -p "$SRC_DIR"
    if [ ! -f "$tgz" ] || [ "$(sha256sum "$tgz" | awk '{print $1}')" != "$sha" ]; then
        note "download $name"
        curl -fsSL --retry 3 -o "$tgz.part" "$url" || die "download failed: $url"
        echo "$sha  $tgz.part" | sha256sum -c - >/dev/null || die "sha256 mismatch: $name"
        mv "$tgz.part" "$tgz"
    fi
    if [ ! -d "$WORK_DIR/$topdir" ]; then
        note "extract $name"
        tar -xzf "$tgz" -C "$WORK_DIR"
    fi
    [ -d "$WORK_DIR/$topdir" ] || die "unexpected tarball layout for $name (want $topdir/)"
    DEP_DIR=$WORK_DIR/$topdir
}

# dep_step <name> <command...> — run one configure/make step with a clear failure line.
dep_step() {
    local name=$1; shift
    local rc=0
    "$@" || rc=$?
    [ "$rc" -eq 0 ] || die "$name failed (exit $rc)"
}

# ── dependencies ────────────────────────────────────────────────────────────────
# Order matters (D30): zlib first (openssl, curl, libpng, freetype all want it),
# openssl before curl, libpng before freetype, sqlite3 before PHP (pdo_sqlite and
# sqlite3 go through pkg-config), everything before PHP.
# All of them are built static: PHP links them into libphp.so.

build_zlib() {
    log 'zlib 1.3.2'
    fetch zlib zlib-1.3.2 \
        'https://github.com/madler/zlib/releases/download/v1.3.2/zlib-1.3.2.tar.gz' \
        'bb329a0a2cd0274d05519d61c667c062e06990d72e125ee2dfa8de64f0119d16'
    cd "$DEP_DIR"
    # zlib's hand-written configure honours CC/AR/RANLIB from the environment.
    dep_step zlib env CC="$CC" AR="$AR" RANLIB="$RANLIB" CFLAGS="$CFLAGS" \
        ./configure --prefix="$PREFIX" --static
    dep_step zlib make -j"$JOBS"
    dep_step zlib make install
}

build_openssl() {
    log 'openssl 3.5.10 (LTS)'
    fetch openssl openssl-3.5.10 \
        'https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz' \
        '809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03'
    cd "$DEP_DIR"
    # OpenSSL finds the NDK itself through ANDROID_NDK_ROOT (Configurations/15-android.conf)
    # and takes the API level from -D__ANDROID_API__.
    # no-dso: the engines/providers are linked in, nothing is dlopen()ed on the phone.
    dep_step openssl env ANDROID_NDK_ROOT="$NDK" ./Configure "$OPENSSL_TARGET" \
        -D__ANDROID_API__="$ANDROID_API" \
        --prefix="$PREFIX" --openssldir="$PREFIX/etc/ssl" \
        no-shared no-dso no-tests no-docs no-apps
    dep_step openssl make -j"$JOBS" build_libs
    dep_step openssl make install_sw
}

build_curl() {
    log 'curl 8.24.0'
    fetch curl curl-8.24.0 \
        'https://curl.se/download/curl-8.24.0.tar.gz' \
        '879678355aba249bff88332d297dae28c606dbd435720faa52d166c2abf15ef4'
    cd "$DEP_DIR"
    # Only HTTP(S) is needed (OFF, AI providers, weather); everything that would pull in
    # another library is off, so the static archive needs openssl + zlib and nothing else.
    dep_step curl ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static --disable-docs --disable-manual \
        --with-openssl="$PREFIX" --with-zlib="$PREFIX" \
        --without-brotli --without-zstd --without-libidn2 --without-nghttp2 \
        --without-libpsl --disable-ldap --disable-ldaps \
        --enable-ipv6
    dep_step curl make -j"$JOBS"
    dep_step curl make install
}

build_oniguruma() {
    log 'oniguruma 6.9.10 (mbstring)'
    fetch oniguruma onig-6.9.10 \
        'https://github.com/kkos/oniguruma/releases/download/v6.9.10/onig-6.9.10.tar.gz' \
        '2a5cfc5ae259e4e97f86b68dfffc152cdaffe94e2060b770cb827238d769fc05'
    cd "$DEP_DIR"
    dep_step oniguruma ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static
    dep_step oniguruma make -j"$JOBS"
    dep_step oniguruma make install
}

build_libpng() {
    log 'libpng 1.6.59 (gd)'
    fetch libpng libpng-1.6.59 \
        'https://github.com/pnggroup/libpng/archive/refs/tags/v1.6.59.tar.gz' \
        '2540302a1844ad2b2b501977abecfa850f265f97b78f065a712ab4074a89f5b5'
    cd "$DEP_DIR"
    dep_step libpng ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static
    dep_step libpng make -j"$JOBS"
    dep_step libpng make install
}

build_libjpeg_turbo() {
    log 'libjpeg-turbo 3.2.2 (gd)'
    fetch libjpeg-turbo libjpeg-turbo-3.2.2 \
        'https://github.com/libjpeg-turbo/libjpeg-turbo/releases/download/3.2.2/libjpeg-turbo-3.2.2.tar.gz' \
        '6d47c2b56790451c118a7a5d6a905c7a0f0ca51ba7adeaf5321f576d95ed385a'
    cd "$DEP_DIR"
    # cmake project: use the NDK's own toolchain file instead of autoconf --host.
    local gen=()
    command -v ninja >/dev/null 2>&1 && gen=(-G Ninja)
    dep_step libjpeg-turbo cmake -S . -B _build ${gen[@]+"${gen[@]}"} \
        -DCMAKE_TOOLCHAIN_FILE="$NDK/build/cmake/android.toolchain.cmake" \
        -DANDROID_ABI="$ABI" -DANDROID_PLATFORM="android-$ANDROID_API" \
        -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX="$PREFIX" \
        -DENABLE_SHARED=OFF -DENABLE_STATIC=ON \
        -DWITH_TURBOJPEG=OFF -DWITH_TOOLS=OFF -DWITH_TESTS=OFF -DWITH_SIMD=ON
    dep_step libjpeg-turbo cmake --build _build --parallel "$JOBS"
    dep_step libjpeg-turbo cmake --install _build
}

build_freetype() {
    log 'freetype 2.14.3 (gd)'
    fetch freetype freetype-2.14.3 \
        'https://download.savannah.gnu.org/releases/freetype/freetype-2.14.3.tar.gz' \
        'e61b31ab26358b946e767ed7eb7f4bb2e507da1cfefeb7a8861ace7fd5c899a1'
    cd "$DEP_DIR"
    # gd only needs the rasteriser: no shaping (harfbuzz), no compressed font containers.
    dep_step freetype ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static \
        --with-zlib=yes --with-png=yes \
        --without-harfbuzz --without-brotli --without-bzip2
    dep_step freetype make -j"$JOBS"
    dep_step freetype make install
}

build_libiconv() {
    log 'libiconv 1.18'
    fetch libiconv libiconv-1.18 \
        'https://ftp.gnu.org/pub/gnu/libiconv/libiconv-1.18.tar.gz' \
        '3b08f5f4f9b4eb82f151a7040bfd6fe6c6fb922efe4b1659c66ea933276965e8'
    cd "$DEP_DIR"
    # bionic's iconv is a stub with a handful of charsets; the app folds accents with
    # iconv('UTF-8','ASCII//TRANSLIT//IGNORE') (api/index.php, api/lib/product_kind.php),
    # so ship GNU libiconv — same code path as on the server.
    dep_step libiconv ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static --disable-nls
    dep_step libiconv make -j"$JOBS"
    dep_step libiconv make install
}

build_sqlite3() {
    log 'sqlite3 3.55.0'
    fetch sqlite3 sqlite-autoconf-3550000 \
        'https://www.sqlite.org/2026/sqlite-autoconf-3550000.tar.gz' \
        '1d9c4569215c99f8e8e1c4a8aa405a89105de45bb1ce010a6bfba9dfa74049e8'
    cd "$DEP_DIR"
    # php-src no longer ships its own copy of SQLite: ext/sqlite3 and ext/pdo_sqlite both
    # go through pkg-config ("sqlite3 >= 3.7.17", configure dies without it) and link the
    # external library. Building it here also pins the SQLite version the phone runs, so
    # the DB file is the same engine as on the server.
    dep_step sqlite3 ./configure --host="$TRIPLE" --prefix="$PREFIX" \
        --disable-shared --enable-static --disable-readline --disable-editline
    dep_step sqlite3 make -j"$JOBS"
    dep_step sqlite3 make install
}

# ── PHP ─────────────────────────────────────────────────────────────────────────
# Extension set = D7 (pdo_sqlite/sqlite3 bundled, curl, openssl, mbstring, gd,
# iconv, fileinfo, zlib). No zip/intl (D7); no XML (nothing in api/ parses XML).
build_php() {
    log "PHP $PHP_VERSION"
    fetch php "php-$PHP_VERSION" \
        "https://www.php.net/distributions/php-$PHP_VERSION.tar.gz" "$PHP_SHA256"
    cd "$DEP_DIR"

    # Cache variables a cross build cannot measure by running a test program
    # (every AC_RUN_IFELSE in php-src has a cross-compiling fallback — verified — so
    # these only make the outcome deterministic instead of guessed).
    # php_cv_lib_onig_invalid_koi8=yes: our oniguruma has no OnigEncodingKOI8 symbol, and
    # with "no" PHP keeps that entry in the mbstring encoding table → undefined symbol at
    # link time. "yes" is the upstream knob for exactly this (PHP_ONIG_BAD_KOI8_ENTRY).
    dep_step php env \
        php_cv_lib_onig_invalid_koi8=yes \
        php_cv_iconv_implementation='GNU libiconv' \
        ./configure --host="$TRIPLE" --prefix="$PREFIX" \
            --with-config-file-path="$PREFIX/etc" \
            --disable-rpath \
            --disable-cgi --disable-phpdbg --without-pear --disable-phar \
            --without-libxml --disable-dom --disable-simplexml --disable-xml \
            --disable-xmlreader --disable-xmlwriter \
            --with-zlib --with-curl --with-openssl \
            --with-pdo-sqlite --with-sqlite3 \
            --enable-mbstring --enable-gd --with-jpeg --with-freetype \
            --without-webp --without-avif --without-xpm --without-tiff --without-heif \
            --with-iconv="$PREFIX" \
            --without-sodium --without-readline --without-libedit

    # bionic exports the *compat* symbol __res_nsearch, so PHP's PHP_CHECK_FUNC grants
    # HAVE_RES_NSEARCH — but resolv.h has no res_n* declaration and no `struct __res_state`:
    # ext/standard/dns.c would not compile. Switching it off after configure makes PHP use
    # res_search()/res_init() (resolv.h:58-61, both declared by bionic) and drops nothing:
    # HAVE_FULL_DNS_FUNCS only needs HAVE_DN_SKIPNAME, which is handled right below.
    sed -i -E \
        -e 's|^#define HAVE_RES_NSEARCH 1$|/* #undef HAVE_RES_NSEARCH — bionic resolv.h has no res_n* */|' \
        main/php_config.h
    if grep -qE '^#define HAVE_RES_NSEARCH 1' main/php_config.h; then
        die 'HAVE_RES_NSEARCH is still defined in main/php_config.h'
    fi

    # bionic resolves __dn_skipname at link time, so configure defines HAVE_DN_SKIPNAME and
    # therefore HAVE_FULL_DNS_FUNCS (dns_get_record/dns_get_mx) — but resolv.h declares
    # neither spelling, so the call is an implicit declaration (error in C99 clang). The
    # Haiku block a few lines above does the same trick for res_ndestroy: declare the compat
    # symbol and point the BIND8 name at it. Without this, dns.c loses those two functions
    # while the generated function table still references zif_dns_get_record/zif_dns_get_mx
    # and the link fails on undefined symbols.
    if ! grep -q '__dn_skipname' ext/standard/dns.c; then
        sed -i 's|^#include "php_dns.h"$|#if defined(__ANDROID__)\nextern int __dn_skipname(const unsigned char *comp_dn, const unsigned char *eom);\n#define dn_skipname __dn_skipname\n#endif\n#include "php_dns.h"|' \
            ext/standard/dns.c
        grep -q '__dn_skipname' ext/standard/dns.c \
            || die 'failed to patch dns.c (dn_skipname)'
    fi

    # Upstream guards `dtablesize = getdtablesize()` with HAVE_UNISTD_H (php_fopen_wrapper.c),
    # a header bionic does have — while getdtablesize() itself does not exist there and
    # configure correctly leaves HAVE_GETDTABLESIZE undefined. clang turns the implicit
    # declaration into an error, so the php://fd/ sanity check uses sysconf() instead.
    if grep -q 'dtablesize = getdtablesize();' ext/standard/php_fopen_wrapper.c; then
        sed -i 's|dtablesize = getdtablesize();|dtablesize = (int) sysconf(_SC_OPEN_MAX); if (dtablesize <= 0) { dtablesize = INT_MAX; }|' \
            ext/standard/php_fopen_wrapper.c
        grep -q 'sysconf(_SC_OPEN_MAX)' ext/standard/php_fopen_wrapper.c \
            || die 'failed to patch php_fopen_wrapper.c (getdtablesize)'
    else
        note 'php_fopen_wrapper.c: getdtablesize() not found — nothing to patch'
    fi

    # `make` builds every SAPI; only sapi/cli/php is linked (and renamed to libphp.so).
    dep_step php make -j"$JOBS"
    [ -x sapi/cli/php ] || die 'sapi/cli/php was not built'
    PHP_BINARY=$DEP_DIR/sapi/cli/php
}

# ── verification (build machine only — no device needed) ────────────────────────
verify_binary() {
    local bin=$1 readelf="$TOOLCHAIN/bin/llvm-readelf"
    local want
    case "$ABI" in
        arm64-v8a) want='AArch64' ;;
        x86_64)    want='Advanced Micro Devices X86-64' ;;
    esac
    local hdr
    hdr=$("$readelf" -h "$bin")
    grep -q "$want" <<<"$hdr" || die "wrong ELF machine (wanted $want)"
    grep -q 'Type:.*DYN' <<<"$hdr" || die 'not a PIE executable'
    grep -q 'Class:.*ELF64' <<<"$hdr" || die 'not a 64-bit ELF'

    # Self-contained: only Android platform libraries may be resolved at load time.
    # Anything else means a dependency was picked up from the build machine.
    local needed bad
    needed=$("$readelf" -d "$bin" \
        | sed -n 's/.*(NEEDED).*Shared library: \[\(.*\)\]/\1/p' | sort -u)
    [ -n "$needed" ] || die 'no DT_NEEDED entries found — unexpected'
    bad=$(printf '%s\n' "$needed" | grep -vE '^(libc\.so|libm\.so|libdl\.so|liblog\.so)$' || true)
    [ -z "$bad" ] || die "links libraries an Android app cannot load: $(echo "$bad" | tr '\n' ' ')"
    note "needed: $(echo "$needed" | tr '\n' ' ')"

    # Android 15+ devices may run 16 KB pages: every LOAD segment must be aligned.
    grep -q '0x4000' <<<"$("$readelf" -l "$bin")" \
        || die 'not 16 KB page aligned (need -Wl,-z,max-page-size=16384)'
}

write_build_info() {
    local bin=$1 out=$2
    python3 - "$bin" "$out" <<'PY'
import hashlib, json, os, sys, time

bin_path, out_path = sys.argv[1], sys.argv[2]
with open(bin_path, "rb") as fh:
    data = fh.read()
info = {
    "name": "libphp.so",
    "php_version": os.environ["PHP_VERSION"],
    "abi": os.environ["ABI"],
    "triple": os.environ["TRIPLE"],
    "android_api": int(os.environ["ANDROID_API"]),
    "ndk": os.environ.get("NDK_REVISION", "") or "unknown",
    "statically_linked": True,
    "bytes": len(data),
    "sha256": hashlib.sha256(data).hexdigest(),
    "built_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
}
with open(out_path, "w") as fh:
    json.dump(info, fh, indent=2, sort_keys=True)
    fh.write("\n")
print("    " + json.dumps(info, sort_keys=True))
PY
}

# ── main ────────────────────────────────────────────────────────────────────────
main() {
    case "${1:-}" in
        ''|-h|--help|help) usage; exit 2 ;;
    esac
    ABI=$1
    case "$ABI" in
        arm64-v8a) TRIPLE=aarch64-linux-android; OPENSSL_TARGET=android-arm64 ;;
        x86_64)    TRIPLE=x86_64-linux-android;  OPENSSL_TARGET=android-x86_64 ;;
        *) die "unknown ABI '$ABI' (expected arm64-v8a or x86_64)" ;;
    esac

    NDK=${NDK:-${ANDROID_NDK_ROOT:-${ANDROID_NDK_HOME:-}}}
    [ -n "$NDK" ] || die 'set ANDROID_NDK_ROOT (or NDK / ANDROID_NDK_HOME) to an installed NDK'
    [ -d "$NDK/toolchains/llvm/prebuilt" ] || die "not an NDK: $NDK"
    HOST_TAG=$(ls "$NDK/toolchains/llvm/prebuilt" | head -1)
    TOOLCHAIN="$NDK/toolchains/llvm/prebuilt/$HOST_TAG"
    NDK_REVISION=$(sed -n 's/^Pkg\.Revision *= *//p' "$NDK/source.properties" 2>/dev/null || true)
    export NDK NDK_REVISION

    # OpenSSL's own Android config (Configurations/15-android.conf) ignores $CC and probes
    # `clang` on $PATH, accepting it only when it resolves inside $ANDROID_NDK_ROOT/...
    # /prebuilt/<host>/. Without the NDK's llvm bin dir on PATH it falls through to the
    # NDK-r10-era gcc branch and dies with "no NDK <triple>-gcc on $PATH".
    export PATH="$TOOLCHAIN/bin:$PATH"

    export CC="$TOOLCHAIN/bin/${TRIPLE}${ANDROID_API}-clang"
    export CXX="$CC++"
    export AR="$TOOLCHAIN/bin/llvm-ar"
    export RANLIB="$TOOLCHAIN/bin/llvm-ranlib"
    export NM="$TOOLCHAIN/bin/llvm-nm"
    export STRIP="$TOOLCHAIN/bin/llvm-strip"
    [ -x "$CC" ] || die "compiler not found: $CC"
    command -v php >/dev/null 2>&1 || die 'no host php in PATH (php-src configure needs >= 8.1)'
    command -v make >/dev/null 2>&1 || die 'no make in PATH'
    command -v cmake >/dev/null 2>&1 || die 'no cmake in PATH (libjpeg-turbo)'

    export ABI TRIPLE ANDROID_API PHP_VERSION
    export CFLAGS="-O2 -fPIC -D__ANDROID_API__=$ANDROID_API"
    export CXXFLAGS="$CFLAGS"
    export LDFLAGS='-Wl,-z,max-page-size=16384'
    export PREFIX="${PREFIX:-$WORK_DIR/$ABI/prefix}"
    mkdir -p "$PREFIX"
    # Never let the host's .pc files leak into a cross build, and let pkg-config also
    # emit Libs.private: that is how each static archive finds its own dependencies.
    export PKG_CONFIG_LIBDIR="$PREFIX/lib/pkgconfig"
    export PKG_CONFIG='pkg-config --static'
    unset PKG_CONFIG_PATH || true

    log "PHP $PHP_VERSION → $ABI (API $ANDROID_API, NDK ${NDK_REVISION:-?})"
    note "ndk:    $NDK"
    note "cc:     $CC"
    note "prefix: $PREFIX"
    note "out:    $OUT_DIR/$ABI"
    note "jobs:   $JOBS"

    if [ "$SKIP_DEPS" = 1 ]; then
        log 'SKIP_DEPS=1 — reusing the existing prefix'
    else
        build_zlib
        build_openssl
        build_curl
        build_oniguruma
        build_libpng
        build_libjpeg_turbo
        build_freetype
        build_libiconv
        build_sqlite3
        # Marker the CI cache step looks for: a prefix that reached this line is complete,
        # so a PHP-only failure further down never poisons the dependency cache.
        : > "$PREFIX/.deps-complete"
    fi

    PHP_BINARY=''
    build_php
    [ -x "$PHP_BINARY" ] || die 'PHP build produced no CLI binary'

    log 'package'
    mkdir -p "$OUT_DIR/$ABI"
    cp "$PHP_BINARY" "$OUT_DIR/$ABI/libphp.so"
    "$STRIP" --strip-all "$OUT_DIR/$ABI/libphp.so"
    verify_binary "$OUT_DIR/$ABI/libphp.so"
    write_build_info "$OUT_DIR/$ABI/libphp.so" "$OUT_DIR/$ABI/build-info.json"

    log 'done'
    ls -l "$OUT_DIR/$ABI/libphp.so"
}

main "$@"

