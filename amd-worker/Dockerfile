# Build stage
FROM maven:3.9-eclipse-temurin-21-alpine AS builder
WORKDIR /build
COPY pom.xml ./
RUN mvn dependency:go-offline -B
COPY src ./src
RUN mvn package -DskipTests -B

# Speech model (and, on ARM, the native library: the vosk jar ships linux-x86-64 only), checksum pinned.
FROM eclipse-temurin:21-jre AS vosk
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl unzip && rm -rf /var/lib/apt/lists/*
WORKDIR /dl
RUN set -eu; \
    curl -fsSL --retry 5 --retry-all-errors -o model.zip https://alphacephei.com/vosk/models/vosk-model-small-en-us-0.15.zip; \
    echo "30f26242c4eb449f948e42cb302dd7a686cb29a3423a8367f99ff41780942498  model.zip" | sha256sum -c -; \
    unzip -q model.zip; \
    mkdir -p /out/native; \
    mv vosk-model-small-en-us-0.15 /out/vosk-model; \
    conf=/out/vosk-model/conf/model.conf; \
    sed -i -e 's/^--beam=.*/--beam=8.0/' -e 's/^--max-active=.*/--max-active=1500/' -e 's/^--lattice-beam=.*/--lattice-beam=2.0/' "$conf"; \
    for line in --beam=8.0 --max-active=1500 --lattice-beam=2.0; do grep -qxe "$line" "$conf"; done; \
    if [ "$(uname -m)" = aarch64 ]; then \
        curl -fsSL --retry 5 --retry-all-errors -o lib.zip https://github.com/alphacep/vosk-api/releases/download/v0.3.45/vosk-linux-aarch64-0.3.45.zip; \
        echo "45e95d37755deb07568e79497d7feba8c03aee5a9e071df29961aa023fd94541  lib.zip" | sha256sum -c -; \
        unzip -q lib.zip; \
        cp vosk-linux-aarch64-0.3.45/libvosk.so /out/native/; \
    fi

# Runtime stage
FROM eclipse-temurin:21-jre
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates libatomic1 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# One recognizer on one thread: keep OpenBLAS from starting its own.
ENV OPENBLAS_NUM_THREADS=1
COPY --from=builder /build/target/amd-worker-1.0.0.jar ./app.jar
COPY NOTICE ./
RUN useradd -r -u 10001 app && chown -R app /app
COPY --from=vosk /out ./
USER app
EXPOSE 8082 8083
ENTRYPOINT ["java", "-Djna.library.path=/app/native", "-jar", "app.jar"]
