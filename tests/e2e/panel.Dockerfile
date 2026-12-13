# Staging panel for the e2e harness: PHP 8.4 (same as prod) with the repo
# mounted at /app. Not a production image.
#
# Built without apt: only GitHub is assumed reachable, so zlib and libzip
# (for ext-zip) are compiled from their GitHub releases.
FROM php:8.4-cli-bookworm

# Optional extra CA (some sandboxes intercept TLS). run.sh copies one in, or
# leaves an empty file.
COPY .runtime/extra-ca.crt /usr/local/share/ca-certificates/extra-ca.crt
RUN update-ca-certificates

ARG ZLIB=1.3.1
ARG LIBZIP=1.11.2
ARG CMAKE=3.30.5
RUN set -eux; cd /tmp; \
    curl -fsSL -o cmake.tgz https://github.com/Kitware/CMake/releases/download/v${CMAKE}/cmake-${CMAKE}-linux-x86_64.tar.gz; \
    tar xzf cmake.tgz; export PATH=/tmp/cmake-${CMAKE}-linux-x86_64/bin:$PATH; \
    curl -fsSL -o zlib.tgz https://github.com/madler/zlib/releases/download/v${ZLIB}/zlib-${ZLIB}.tar.gz; \
    tar xzf zlib.tgz; (cd zlib-${ZLIB} && ./configure --prefix=/usr/local && make -j4 && make install); \
    curl -fsSL -o libzip.tgz https://github.com/nih-at/libzip/releases/download/v${LIBZIP}/libzip-${LIBZIP}.tar.gz; \
    tar xzf libzip.tgz; mkdir libzip-${LIBZIP}/build; \
    (cd libzip-${LIBZIP}/build && cmake .. -DCMAKE_INSTALL_PREFIX=/usr/local -DENABLE_BZIP2=OFF -DENABLE_LZMA=OFF -DENABLE_ZSTD=OFF -DENABLE_GNUTLS=OFF -DENABLE_MBEDTLS=OFF -DENABLE_OPENSSL=OFF -DBUILD_TOOLS=OFF -DBUILD_REGRESS=OFF -DBUILD_EXAMPLES=OFF -DBUILD_DOC=OFF && make -j4 && make install); \
    ldconfig; rm -rf /tmp/*; \
    docker-php-ext-install -j4 pdo_mysql bcmath pcntl zip

RUN { echo 'memory_limit=512M'; echo 'error_reporting=E_ALL & ~E_DEPRECATED'; } > /usr/local/etc/php/conf.d/e2e.ini

WORKDIR /app
