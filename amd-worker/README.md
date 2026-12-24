# AMD Worker

A Java/Vert.x 5 microservice for real-time Answering Machine Detection (AMD) using stream-based audio analysis. The service receives live audio streams from Cloudonix CPaaS via WebSocket, recognizes English voicemail greetings and beep tones, and posts detection results back to the OPBX Laravel backend.

---

## Table of Contents

- [Overview](#overview)
- [Architecture](#architecture)
- [Technology Stack](#technology-stack)
- [Directory Structure](#directory-structure)
- [Build Instructions](#build-instructions)
- [Configuration](#configuration)
- [Detection Pipeline](#detection-pipeline)
- [Cloudonix Integration](#cloudonix-integration)
- [Environment Variables](#environment-variables)
- [Testing](#testing)

---

## Overview

The AMD Worker solves the problem of detecting voicemail systems during outbound calls. When a call connects, the caller may reach a human or a voicemail greeting followed by a beep tone. The AMD Worker:

1. **Receives** a live audio stream from Cloudonix CPaaS via WebSocket using the `<Start><Stream>` CXML verb.
2. **Decodes** the mu-law audio into PCM and resamples to 16 kHz.
3. **Recognizes** the greeting with an offline speech recognizer (`speech` detector).
4. **Watches** for the voicemail beep with an FFT-based tone detector (`tone_energy` detector).
5. **Reports** to the Laravel backend with HTTP POST to `/api/voice/amd-action`: `voicemail` when the greeting or the beep says so (the `beep` field tells which), `unknown` when the timeout passes without either. (The protocol also has `human`, but the worker never sends it.)

Before it reports anything, the worker checks the stream's session token with Laravel (`POST /api/voice/amd-session`) and closes streams for unknown or inactive sessions.

The service is designed for low latency, high concurrency (up to 100 concurrent streams by default), and it keeps working with the beep detector alone if the speech model fails to load.

---

## Architecture

```mermaid
graph TB
    subgraph "Cloudonix CPaaS"
        CXML[CXML Application]
        STREAM[WebSocket Audio Stream]
    end

    subgraph "AMD Worker (Java/Vert.x 5)"
        WS[WebSocket Server<br/>port 8082]
        HTTP[HTTP Health Server<br/>port 8083]
        SH[StreamHandler]
        SS[StreamSession]
        VAD[EnergyVAD]
        DP[DetectionPipeline]
        SPEECH[SpeechChecker<br/>one worker thread]
        TED[ToneEnergyDetector]
        CB[Callback Client]
    end

    subgraph "OPBX Backend (Laravel)"
        API['/api/voice/amd-action']
        SESS['/api/voice/amd-session']
    end

    CXML -->|&lt;Start&gt;&lt;Stream&gt;| STREAM
    STREAM -->|wss://WEBHOOK_BASE/ws/amd/detect<br/>via nginx to amd-worker:8082/ws/detect| WS
    WS --> SH
    SH --> SS
    SS --> VAD
    SS --> DP
    SH --> SPEECH
    DP --> TED
    SPEECH --> VOSK[Vosk recognizer<br/>+ phrase rules]
    SPEECH --> CB
    TED -->|FFT + Energy| EA[EnergyAnalyzer]
    DP --> CB
    CB -->|HTTP POST + Bearer| API
    SH -->|Session check + Bearer| SESS
    HTTP -->|GET /health| METRICS[Metrics JSON]
```

### Key Design Decisions

| Decision | Rationale |
|----------|-----------|
| **Speech and beep** | Speech answers early, so a campaign that hangs up on voicemail can do it at once. The beep tells when a message can start. |
| **One recognizer per process** | Creating a recognizer per call costs CPU and memory. Checks queue for one thread; when 10 are waiting, a check is skipped and the beep detector still decides. |
| **Rolling buffer for tones** | Voicemail beeps often occur after silence (post-greeting), which VAD may miss. A 5-second rolling buffer enables tone detection outside VAD segments. |
| **Vert.x event loop** | Non-blocking I/O scales to hundreds of concurrent WebSocket streams on a single thread. |
| **Recognition runs on a worker thread** | It is CPU-bound and must not block the event loop. |
| **Fire-and-forget callback** | The HTTP callback is best-effort; the stream does not wait for it. |

---

## Technology Stack

| Component | Technology | Version | Purpose |
|-----------|------------|---------|---------|
| Runtime | Java (Eclipse Temurin) | 21 | Language runtime |
| Framework | Eclipse Vert.x | 5.2.3 | Async event-driven framework |
| Serialization | Jackson | 2.23.0 | JSON parsing for stream protocol |
| Speech recognition | Vosk | 0.3.45 | Model `vosk-model-small-en-us-0.15` (Apache 2.0, see `NOTICE`) |
| FFT / DSP | JTransforms | 3.2 | Fast Fourier Transform for spectral analysis |
| Logging | SLF4J + Logback + logstash-logback-encoder | 2.0.20 / 1.6.7 / 9.0 | JSON logs on stdout (collected by the log stack) |
| Testing | JUnit Jupiter | 6.1.3 | Unit tests |
| Build | Apache Maven | 3.9+ | Dependency management & packaging |
| Container | Docker | — | Multi-stage build (Maven → JRE) |

---

## Directory Structure

```
amd-worker/
├── Dockerfile                          # Multi-stage Docker build
├── pom.xml                             # Maven build configuration
├── NOTICE                              # Third-party notices, copied into the image
├── scripts/                            # test-websocket.ts (WebSocket test client)
├── src/
│   ├── main/java/com/cloudonix/opbx/amd/
│   │   ├── Main.java                   # Entry point: loads Config, deploys verticle
│   │   ├── Config.java                 # Environment-based configuration
│   │   ├── worker/
│   │   │   └── AmdWorkerVerticle.java  # Vert.x verticle: starts WS + HTTP servers
│   │   ├── stream/
│   │   │   ├── StreamHandler.java      # WebSocket lifecycle & message routing
│   │   │   ├── StreamSession.java      # Per-stream state (VAD, pipeline, buffers)
│   │   │   └── StreamMessage.java      # DTO for Cloudonix stream protocol
│   │   ├── audio/
│   │   │   ├── AudioDecoder.java       # Base64 + mu-law → PCM16 → float64
│   │   │   ├── AudioResampler.java     # Linear resampling (8 kHz → 16 kHz)
│   │   │   ├── AudioMath.java          # RMS, energy utilities
│   │   │   ├── EnergyVad.java          # Energy-based voice activity detection
│   │   │   └── AudioDumper.java        # Optional WAV dump for debugging
│   │   ├── feature/
│   │   │   └── EnergyAnalyzer.java     # FFT band-energy analysis
│   │   ├── speech/
│   │   │   ├── SpeechAudio.java        # Per-stream audio and the 5/10/15 s check times
│   │   │   ├── SpeechChecker.java      # Queue in front of the one recognizer
│   │   │   ├── VoskTranscriber.java    # Vosk model and recognizer
│   │   │   └── VoicemailPhrases.java   # Phrase rules
│   │   ├── detector/
│   │   │   ├── DetectionPipeline.java  # Runs the beep detector on VAD segments
│   │   │   ├── ToneEnergyDetector.java # Energy/FFT-based tone detector
│   │   │   ├── Detector.java           # Detector interface
│   │   │   ├── DetectionResult.java    # Result record (type, confidence, reason)
│   │   │   └── ResultType.java         # Enum: VOICEMAIL, HUMAN, UNKNOWN
│   │   └── metrics/
│   │       └── MetricsService.java     # Atomic metrics (streams, detections, errors)
│   ├── main/resources/logback.xml      # JSON console logging
│   └── test/java/com/cloudonix/opbx/amd/
│       ├── ConfigTest.java, LogFormatTest.java, DebugToneDetector.java
│       ├── audio/                        # AudioDumperTest, EnergyVadTest
│       ├── stream/                       # CallbackPostTest, StreamHandlerAuthTest
│       ├── speech/                       # Unit tests, AccuracyRun (offline accuracy tool)
│       └── detector/
│           ├── OfflineToneTest.java      # Offline analysis of dumped WAV files
│           ├── AnalyzeFalsePositive.java # False-positive analysis tool
│           ├── AnalyzeAllBeeps.java      # Batch beep analysis
│           └── CompareBeepCharacteristics.java # Beep characteristic comparison
└── target/                             # Maven build output (gitignored)
```

---

## Build Instructions

### Prerequisites

- Java 21 JDK (Eclipse Temurin recommended)
- Apache Maven 3.9+
- Docker (optional, for containerized builds)

### Local Build

```bash
cd amd-worker

# Compile
mvn compile

# Run tests
mvn test

# Package shaded JAR (includes all dependencies)
mvn package -DskipTests -B

# Run locally. The speech model is read from ./vosk-model (the image has it); without it only beeps are detected.
# On ARM, add -Djna.library.path=<directory with libvosk.so>.
java -jar target/amd-worker-1.0.0.jar
```

### Docker Build

```bash
# Build image
docker build -t amd-worker:latest .

# Run container
docker run -p 8082:8082 -p 8083:8083 \
  -e AMD_WORKER_API_TOKEN=your-token \
  -e AMD_ACTION_CALLBACK_URL=http://host.docker.internal/api/voice/amd-action \
  amd-worker:latest
```

### Docker Compose (within OPBX stack)

The service is typically started as part of the full OPBX stack:

```bash
cd /path/to/opbx
./opbx.sh start            # or: docker compose up -d amd-worker
```

> **Important:** Wait 120 seconds after a Docker Compose restart before testing, to allow all services to fully initialize.

The container publishes no host ports. Cloudonix reaches it through nginx at `/ws/amd/` (rewritten to `/ws/` on
`amd-worker:8082`); the health port 8083 is internal.

---

## Configuration

All configuration is provided via environment variables. No secrets are hardcoded; the service fails safe if required variables are missing.

### Minimal Configuration

```bash
export AMD_WORKER_API_TOKEN="secure-random-token"
export AMD_ACTION_CALLBACK_URL="http://nginx/api/voice/amd-action"
```

### Full Configuration

```bash
export AMD_WEBSOCKET_PORT=8082
export AMD_HTTP_PORT=8083
export AMD_MAX_CONCURRENT_STREAMS=100
export AMD_DEFAULT_TIMEOUT_SECONDS=30
export AMD_MIN_BEEP_START_MS=2000
export AMD_DETECTORS="speech,tone_energy"
export AMD_LOG_LEVEL="info"
export AMD_DUMP_AUDIO="false"
export AMD_DUMP_AUDIO_PATH="/tmp/amd-dumps"
export AMD_WORKER_API_TOKEN="your-api-token"
export AMD_ACTION_CALLBACK_URL="http://nginx/api/voice/amd-action"
# Optional; defaults to AMD_ACTION_CALLBACK_URL with /amd-action replaced by /amd-session.
# Each stream's start.session is checked here; unknown/inactive sessions are closed with 1008.
export AMD_SESSION_CHECK_URL="http://nginx/api/voice/amd-session"
```

---

## Detection Pipeline

The worker decides in two ways, and both run at the same time:

1. **Speech** (`speech`): an offline speech recognizer (Vosk, small US English model) listens to the greeting after 5, 10 and 15 seconds of audio. Voicemail phrases such as "leave a message" or "after the tone" give the result `voicemail` with `beep: false`. A live question such as "how can I help" blocks that result. The stream stays open.
2. **Beep** (`tone_energy`): a steady tone in the 300 to 1000 Hz band that starts after `AMD_MIN_BEEP_START_MS` gives `voicemail` with `beep: true`. The worker then closes the stream.

Speech recognition is **English only**. Calls in other languages rely on the beep.

```mermaid
flowchart TD
    A[Audio chunk<br/>20 ms mu-law] --> C[Decode, resample to 16 kHz]
    C --> S{5, 10 or 15 s of audio?}
    S -->|Yes| R[Recognize all audio so far<br/>phrase rules]
    R -->|voicemail| V1[Callback<br/>voicemail, beep=false]
    V1 --> K[Stream stays open]
    C --> T{Beep tone?}
    T -->|Yes| V2[Callback<br/>voicemail, beep=true]
    V2 --> X[Close WebSocket]
```

### Pipeline Details

1. **Audio**: every 20 ms a Base64 mu-law chunk arrives. It is decoded and resampled to 16 kHz.
2. **Speech checks**: at 5, 10 and 15 seconds of audio the worker recognizes all audio so far, in 0.5 s pieces; long silence is skipped. The 10 and 15 second checks run only if something was heard since the last check. Checks stop after a voicemail decision, and the audio is freed after the last one. The recognized text is never logged or sent.
3. **Load**: one recognizer serves all calls. One CPU core handles about 3 answered calls per second. When 10 checks are already waiting, a new check is skipped and logged.
4. **Beep**: from `AMD_MIN_BEEP_START_MS` (default 2 s) on, `ToneEnergyDetector` scans the last 1.5 seconds every 500 ms, and also runs on the speech segments that `EnergyVad` cuts.
5. **Results**: a speech result is sent once and the stream stays open. A beep is sent once and the worker closes the stream.
6. **Timeout** (default 30 s): with no voicemail result, `unknown`. After a speech result with no beep, nothing more is sent. The stream is closed in both cases.
7. **Stop**: if Cloudonix sends `stop` first (the call ended), pending VAD segments are checked once more for a beep.

---

## Cloudonix Integration

```mermaid
sequenceDiagram
    participant L as Laravel Backend
    participant C as Cloudonix CPaaS
    participant N as nginx
    participant A as AMD Worker

    L->>C: Campaign call CXML with <Start><Stream>
    Note over L,C: Stream URL: wss://WEBHOOK_BASE/ws/amd/detect
    C->>N: WebSocket CONNECT /ws/amd/detect
    N->>A: Proxy to amd-worker:8082/ws/detect
    A-->>C: connected event
    C->>A: start event (callSid, streamSid, session, customParameters)
    A->>L: POST /api/voice/amd-session (session token)
    Note over A,L: Unknown or inactive session: close with 1008

    loop Every 20ms
        C->>A: media event (Base64 mu-law audio)
        A->>A: Decode, resample, detect
    end

    opt Voicemail greeting recognized
        A->>L: POST /api/voice/amd-action
        Note over A,L: {result:"voicemail", beep:false}
    end

    alt Beep detected
        A->>L: POST /api/voice/amd-action
        Note over A,L: {result:"voicemail", beep:true}
        A->>C: Close WebSocket
    else Timeout, no voicemail result
        A->>L: POST /api/voice/amd-action
        Note over A,L: {result:"unknown", beep:false}
        A->>C: Close WebSocket
    else Timeout after speech result, or stop
        A->>C: Close WebSocket (no further callback)
    end
```

### CXML Stream Verb

For campaigns with AMD on, Laravel (`AutoDialerCloudonixService`) prepends a `<Start><Stream>` to the call's CXML. The
URL is the organization's webhook base URL with `ws://`/`wss://` and `/ws/amd/detect`:

```xml
<Response>
  <Start>
    <Stream url="wss://opbx.example.com/ws/amd/detect"/>
  </Start>
  <!-- the call's own CXML follows -->
</Response>
```

The worker reads no action parameters. Laravel alone decides what to do from the campaign's settings.

### Callback Payload

When a detection is made, the AMD Worker POSTs the following JSON to `AMD_ACTION_CALLBACK_URL`:

```json
{
  "callSid": "call-uuid",
  "streamSid": "stream-uuid",
  "session": "session-token",
  "result": "voicemail",
  "beep": true,
  "confidence": 0.9,
  "detectionTimeMs": 12500,
  "reason": "Tone detected in 300-1000Hz for 400ms (cv=0.050 ratio=40.0)"
}
```

A speech result has `beep: false`, no `confidence`, and a reason such as `speech: strong phrase at 5 s`.

---

## Environment Variables

| Variable | Default | Required | Description |
|----------|---------|----------|-------------|
| `AMD_WEBSOCKET_PORT` | `8082` | No | Port for the WebSocket audio stream server |
| `AMD_HTTP_PORT` | `8083` | No | Port for the HTTP health/metrics endpoint |
| `AMD_MAX_CONCURRENT_STREAMS` | `100` | No | Maximum concurrent WebSocket connections |
| `AMD_DEFAULT_TIMEOUT_SECONDS` | `30` | No | Detection timeout per stream |
| `AMD_MIN_BEEP_START_MS` | `2000` | No | Tones that start earlier than this are ignored (greeting tones) |
| `AMD_DETECTORS` | `speech,tone_energy` | No | Comma-separated detector list; unknown names are ignored with a warning |
| `AMD_LOG_LEVEL` | `info` | No | SLF4J log level (`trace`, `debug`, `info`, `warn`, `error`) |
| `AMD_DUMP_AUDIO` | `false` | No | If `true`, dumps raw audio to WAV files for debugging |
| `AMD_DUMP_AUDIO_PATH` | `/tmp/amd-dumps` | No | Directory for audio dump files |
| `AMD_WORKER_API_TOKEN` | *(none)* | **Yes** | Bearer token for the callback and session check; the worker refuses to start when it is empty or a shipped default |
| `AMD_ACTION_CALLBACK_URL` | `http://nginx/api/voice/amd-action` | No | Laravel callback endpoint URL |
| `AMD_SESSION_CHECK_URL` | `AMD_ACTION_CALLBACK_URL` with `/amd-action` replaced by `/amd-session` | No | Session admission check |

### Health Endpoint

```bash
docker compose exec amd-worker wget -qO- http://localhost:8083/health   # port 8083 is not published
```

Response:

```json
{
  "status": "healthy",
  "model_loaded": true,
  "active_streams": 3,
  "max_streams": 100,
  "total_detections": 42,
  "detection_breakdown": {
    "voicemail": 30,
    "human": 10,
    "unknown": 2
  },
  "avg_detection_time_ms": 12500,
  "errors_total": 0,
  "uptime_seconds": 3600
}
```

---

## Testing

### Unit Tests

```bash
cd amd-worker
mvn test
```

### Offline Analysis Tools

The `src/test/java/` directory contains diagnostic tools for analyzing dumped audio:

#### `OfflineToneTest`

Analyzes all WAV files in `../volumes/amd-dumps/` for beep tones using the same algorithm as the production `ToneEnergyDetector`.

```bash
# First, enable audio dumping
export AMD_DUMP_AUDIO=true
export AMD_DUMP_AUDIO_PATH=/path/to/dumps

# Run the tool via Maven exec plugin or IDE
mvn exec:java -Dexec.mainClass="com.cloudonix.opbx.amd.detector.OfflineToneTest"
```

Example output:

```
call_123_stream_456.wav -> duration=15.2s beeps=1 first_at_ms=12300
   BEEP start=12300ms end=12700ms cv=0.142

=== SUMMARY ===
Files with beep after 10500ms: 1/1
```

#### Other Diagnostic Tools

| Tool | Purpose |
|------|---------|
| `AnalyzeFalsePositive.java` | Investigate specific audio files that caused false positives |
| `AnalyzeAllBeeps.java` | Batch-process and summarize beep characteristics across a dataset |
| `CompareBeepCharacteristics.java` | Compare spectral features between different beep samples |
| `DebugToneDetector.java` | Step-through debugging of the tone detection algorithm |

#### `speech/AccuracyRun`

Runs folders of 8 kHz mu-law clips (`*.ul`) through the decoder, resampler, recognizer and phrase rules and prints counts.
Run it in the built image with the test classes mounted:

```bash
mvn test-compile
docker run --rm -v "$PWD/target/test-classes:/t:ro" -v /path/to/clips:/clips:ro --entrypoint java amd-worker:latest \
  -Djna.library.path=/app/native -cp app.jar:/t com.cloudonix.opbx.amd.speech.AccuracyRun vosk-model /clips/voicemail
```

### Integration Testing

1. Ensure the full OPBX stack is running:
   ```bash
   ./opbx.sh start
   ```
2. Wait 120 seconds for all services to initialize.
3. Place an outbound call through OPBX that triggers AMD.
4. Monitor logs:
   ```bash
   docker compose logs -f amd-worker
   ```
5. Verify the callback was received by the Laravel backend:
   ```bash
   docker compose logs -f app | grep amd-action
   ```

### Load Testing

To verify concurrent stream handling:

```bash
# Check active streams via health endpoint
watch -n 1 'docker compose exec -T amd-worker wget -qO- http://localhost:8083/health | jq .active_streams'
```

The service will reject new WebSocket connections with code `1013` if `max_streams` is reached.

---

## Operational Notes

### Log Levels

Set `AMD_LOG_LEVEL=debug` to see per-chunk audio processing details. Set `AMD_LOG_LEVEL=warn` for production to reduce noise.

### Audio Dumps

Enable `AMD_DUMP_AUDIO=true` only for debugging. Each stream produces one WAV file (~1.6 MB per minute at 16 kHz mono). The dumper includes path-traversal protection and filename sanitization.

### Model Failures

If the speech model or its library fails to load, the worker logs an error and runs with the beep detector only; `/health` shows `model_loaded: false`.

### Memory Safety

- The speech model and recognizer add about 250 MB of memory, once per process.
- Audio kept for speech checks is capped at 15 seconds (~480 KB per stream) and freed after the last check.
- Rolling audio buffer is capped at 5 seconds.
- Base64 payloads larger than 1 MiB are rejected.
- VAD segments are clipped at 3 seconds to prevent unbounded buffers.

---

## License

This component is part of the OPBX open-source business PBX platform. See the repository root for license details.
