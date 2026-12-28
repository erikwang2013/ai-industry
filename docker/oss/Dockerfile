# syntax=docker/dockerfile:1
# Build oss-server from the release archive (includes Cargo vendor patches).
FROM rust:1-slim-bookworm AS build
ENV CARGO_HTTP_TIMEOUT=120 \
    CARGO_HTTP_LOW_SPEED_LIMIT=1 \
    CARGO_NET_RETRY=5
RUN apt-get update \
    && apt-get install -y --no-install-recommends protobuf-compiler pkg-config \
    && rm -rf /var/lib/apt/lists/*
ARG OSS_ARCHIVE_URL=https://github.com/erikwang2013/oss/archive/refs/tags/v1.33.0.tar.gz
# Optional expected SHA-256 of the archive; set OSS_ARCHIVE_SHA256 in build args to verify.
ARG OSS_ARCHIVE_SHA256=
ADD ${OSS_ARCHIVE_URL} /tmp/oss.tar.gz
RUN if [ -n "${OSS_ARCHIVE_SHA256}" ]; then echo "${OSS_ARCHIVE_SHA256}  /tmp/oss.tar.gz" | sha256sum -c -; fi \
    && mkdir -p /src && tar -xzf /tmp/oss.tar.gz -C /src --strip-components=1
WORKDIR /src
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    cargo build --release -p oss-server \
    && cp target/release/oss-server /oss-server-bin

FROM debian:bookworm-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates gosu curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd -m -u 10001 oss
WORKDIR /app
COPY --from=build /oss-server-bin /usr/local/bin/oss-server
COPY --from=build /src/docker/entrypoint.sh /usr/local/bin/oss-entrypoint
COPY oss.toml /app/oss.toml
RUN chmod +x /usr/local/bin/oss-entrypoint \
    && mkdir -p /data /staging && chown -R oss:oss /data /staging /app
EXPOSE 9000
ENV OSS_ADMIN_USER=erik
VOLUME ["/data", "/staging"]
ENTRYPOINT ["oss-entrypoint"]
CMD ["serve"]
