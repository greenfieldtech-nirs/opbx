package com.cloudonix.opbx.amd.stream;

import com.cloudonix.opbx.amd.audio.AudioDecoder;
import com.cloudonix.opbx.amd.audio.AudioResampler;
import com.cloudonix.opbx.amd.audio.EnergyVad;
import com.cloudonix.opbx.amd.detector.*;
import com.cloudonix.opbx.amd.metrics.MetricsService;
import com.cloudonix.opbx.amd.speech.SpeechChecker;
import com.fasterxml.jackson.databind.ObjectMapper;
import io.vertx.core.Future;
import io.vertx.core.Vertx;
import io.vertx.core.buffer.Buffer;
import io.vertx.core.http.HttpClient;
import io.vertx.core.http.HttpClientOptions;
import io.vertx.core.http.HttpMethod;
import io.vertx.core.http.HttpServerOptions;
import io.vertx.core.http.PoolOptions;
import io.vertx.core.http.RequestOptions;
import io.vertx.core.http.ServerWebSocket;
import io.vertx.core.json.JsonObject;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.util.List;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.TimeUnit;

public class StreamHandler {
    private static final Logger logger = LoggerFactory.getLogger(StreamHandler.class);
    static final long START_TIMEOUT_MS = 5000;
    /** Per attempt, for the session check and the result callback. */
    private static final long REQUEST_TIMEOUT_MS = 5000;
    private static final long RETRY_DELAY_MS = 1000;
    private static final long SHED_LOG_INTERVAL_MS = 10_000;

    private final Vertx vertx;
    private final int maxConcurrentStreams;
    private final int defaultTimeoutMs;
    private final List<String> detectors;
    /** Null when speech detection is off or its model did not load. */
    private final SpeechChecker speechChecker;
    private final MetricsService metrics;
    private final ObjectMapper mapper;
    private final boolean dumpAudio;
    private final String dumpAudioPath;
    private final String apiToken;
    private final String actionCallbackUrl;
    private final String sessionCheckUrl;
    private final HttpClient httpClient;
    private final Map<String, StreamSession> activeStreams = new ConcurrentHashMap<>();
    private final Map<ServerWebSocket, String> wsToStreamSid = new ConcurrentHashMap<>();
    private final int minBeepStartMs;
    private final ToneEnergyDetector toneEnergyDetector;
    private long lastShedLogMs;
    private int shedSinceLog;

    public StreamHandler(Vertx vertx, int maxConcurrentStreams, int defaultTimeoutMs,
                         List<String> detectors, SpeechChecker speechChecker,
                         MetricsService metrics, ObjectMapper mapper,
                         boolean dumpAudio, String dumpAudioPath, String apiToken,
                         String actionCallbackUrl, String sessionCheckUrl, int minBeepStartMs) {
        this.vertx = vertx;
        this.minBeepStartMs = minBeepStartMs;
        this.toneEnergyDetector = new ToneEnergyDetector(minBeepStartMs);
        this.maxConcurrentStreams = maxConcurrentStreams;
        this.defaultTimeoutMs = defaultTimeoutMs;
        this.detectors = detectors;
        this.speechChecker = speechChecker;
        this.metrics = metrics;
        this.mapper = mapper;
        this.dumpAudio = dumpAudio;
        this.dumpAudioPath = dumpAudioPath;
        this.apiToken = apiToken;
        this.actionCallbackUrl = actionCallbackUrl;
        this.sessionCheckUrl = sessionCheckUrl;
        // One shared client for session checks and action callbacks (was one leaked client per callback).
        this.httpClient = vertx.createHttpClient(new HttpClientOptions(), new PoolOptions().setHttp1MaxSize(20));
    }

    /**
     * Options of the public WebSocket server. A media message is about 400 bytes and start about 1 KB;
     * larger input would let one unauthenticated socket hog the event loop.
     */
    public static HttpServerOptions serverOptions() {
        // No compression: the frame limit counts compressed bytes, so a small frame could inflate past it.
        return new HttpServerOptions().setMaxWebSocketFrameSize(16384).setMaxWebSocketMessageSize(16384)
            .setPerMessageWebSocketCompressionSupported(false)
            .setPerFrameWebSocketCompressionSupported(false);
    }

    public void handleConnection(ServerWebSocket ws) {
        if (!"/ws/detect".equals(ws.path())) {
            ws.close((short) 1000, "Not Found");
            return;
        }
        if (activeStreams.size() >= maxConcurrentStreams) {
            ws.close((short) 1013, "Max concurrent streams reached");
            metrics.incrementErrors();
            return;
        }

        ws.exceptionHandler(err -> {
            String streamSid = wsToStreamSid.get(ws);
            logger.error("WebSocket error stream_sid={} error={}", streamSid, err.getMessage(), err);
            metrics.incrementErrors();
            // Vert.x reports an oversized fragmented message here but leaves the socket open.
            if (err instanceof IllegalStateException && !ws.isClosed()) {
                ws.close((short) 1009, "Message too large");
            }
        });

        // Cloudonix sends start right after connecting; idle sockets would hold stream slots.
        long startTimer = vertx.setTimer(START_TIMEOUT_MS, id -> {
            if (!wsToStreamSid.containsKey(ws) && !ws.isClosed()) {
                logger.warn("No start event within {} ms, closing remote={}", START_TIMEOUT_MS, ws.remoteAddress());
                metrics.incrementErrors();
                ws.close((short) 1008, "No start event");
            }
        });

        ws.closeHandler(v -> {
            vertx.cancelTimer(startTimer);
            String streamSid = wsToStreamSid.remove(ws);
            if (streamSid != null) {
                cleanupSession(streamSid);
            }
        });

        ws.textMessageHandler(text -> {
            // Log raw JSON for debugging, but skip media events (arrive every 20ms and are huge).
            if (!text.contains("\"event\":\"media\"")) {
                logger.info("RAW: {}", text);
            }
            StreamMessage msg = StreamMessage.parse(text, mapper);
            if (msg == null || msg.event == null) {
                logger.error("Failed to parse message: {}", text.substring(0, Math.min(text.length(), 200)));
                return;
            }
            switch (msg.event) {
                case "connected" -> handleConnected(msg);
                case "start" -> {
                    vertx.cancelTimer(startTimer);
                    handleStart(ws, msg);
                }
                case "media" -> handleMedia(ws, msg);
                case "stop" -> handleStop(ws, msg);
                case "dtmf" -> handleDtmf(msg);
                default -> logger.warn("Unknown event type={} seq={}", msg.event, msg.sequenceNumber);
            }
        });
    }

    /** For tests: whether the stream's session check has passed. */
    boolean isVerified(String streamSid) {
        StreamSession session = activeStreams.get(streamSid);
        return session != null && Boolean.TRUE.equals(session.sessionVerified);
    }

    private void handleConnected(StreamMessage msg) {
        logger.info("EVENT: connected protocol={} version={}", msg.protocol, msg.version);
    }

    private void handleStart(ServerWebSocket ws, StreamMessage msg) {
        if (msg.start == null || wsToStreamSid.containsKey(ws)) {
            logger.warn("Invalid or repeated start event stream_sid={} remote={}", msg.streamSid, ws.remoteAddress());
            metrics.incrementErrors();
            ws.close((short) 1008, "Invalid start");
            return;
        }
        String streamSid = msg.streamSid;
        String callSid = msg.start.callSid;
        org.slf4j.MDC.put("session_token", msg.start.session);
        org.slf4j.MDC.put("call_id", callSid);
        try {
            logger.info("EVENT: start seq={} stream_sid={} call_sid={} session={} tracks={} custom_params={}",
                msg.sequenceNumber, streamSid, callSid, msg.start.session,
                msg.start.tracks, msg.start.customParameters);
        } finally {
            org.slf4j.MDC.clear();
        }

        // Only 8 kHz is supported; other rates make resampleLinear allocate huge arrays.
        if (msg.start.mediaFormat != null && msg.start.mediaFormat.sampleRate != 8000) {
            logger.warn("Unsupported sample rate, closing call_sid={} stream_sid={} sample_rate={}",
                callSid, streamSid, msg.start.mediaFormat.sampleRate);
            metrics.incrementErrors();
            ws.close((short) 1003, "Unsupported sample rate");
            return;
        }

        StreamSession session = new StreamSession(
            callSid, streamSid, defaultTimeoutMs, detectors,
            dumpAudio, dumpAudioPath, minBeepStartMs, msg.start.session, speechChecker != null
        );

        // Atomically register this stream. If another connection already registered
        // the same streamSid, reject this new connection to prevent duplicate streams
        // from corrupting VAD state and producing duplicate log output.
        StreamSession existing = activeStreams.putIfAbsent(streamSid, session);
        if (existing != null) {
            logger.warn("Duplicate stream rejected call_sid={} stream_sid={} — already has active session",
                callSid, streamSid);
            ws.close((short) 1008, "Duplicate stream");
            return;
        }
        wsToStreamSid.put(ws, streamSid);

        if (msg.start.mediaFormat != null) {
            session.sampleRate = msg.start.mediaFormat.sampleRate;
            logger.info("Stream media format call_sid={} stream_sid={} encoding={} sample_rate={} channels={}",
                callSid, streamSid,
                msg.start.mediaFormat.encoding,
                msg.start.mediaFormat.sampleRate,
                msg.start.mediaFormat.channels);
        }

        session.onResultLogged = result -> {
            logResultAndClose(ws, session, result);
        };

        session.onTimeout = v -> {
            handleTimeout(ws, session);
        };

        session.startTimeoutTimer(vertx);
        metrics.incrementActiveStreams();
        verifySession(ws, session);

        logger.info("Stream started call_sid={} stream_sid={} timeout_ms={} detectors={} dump_audio={}",
            callSid, streamSid, defaultTimeoutMs, detectors, dumpAudio);
    }

    /**
     * Ask Laravel whether start.session is an active OPBX call session. Audio keeps flowing while
     * the check is in flight; sendActionCallback holds any result until it completes.
     */
    private void verifySession(ServerWebSocket ws, StreamSession session) {
        checkSessionActive(session.sessionToken).onComplete(ar -> {
            boolean active = ar.succeeded() && ar.result();
            session.sessionVerified = active;
            Runnable held = session.heldCallback;
            session.heldCallback = null;
            if (active) {
                logger.info("Session verified call_sid={} stream_sid={}", session.callSid, session.streamSid);
                if (held != null) {
                    held.run();
                }
                return;
            }
            logger.warn("Rejecting stream: session not verified call_sid={} stream_sid={} session_prefix={} reason={} held_result_dropped={}",
                session.callSid, session.streamSid, tokenPrefix(session.sessionToken),
                ar.failed() ? ar.cause().getMessage() : "not an active session", held != null);
            metrics.incrementErrors();
            if (activeStreams.get(session.streamSid) == session) {
                cleanupSession(session.streamSid);
            }
            wsToStreamSid.remove(ws);
            if (!ws.isClosed()) {
                ws.close((short) 1008, "Unknown session");
            }
        });
    }

    /** true = 200 {"active":true}, false = 404 or blank token; any other outcome fails. */
    private Future<Boolean> checkSessionActive(String sessionToken) {
        if (sessionToken == null || sessionToken.isBlank()) {
            return Future.succeededFuture(false);
        }
        if (sessionCheckUrl == null || sessionCheckUrl.isEmpty()) {
            return Future.failedFuture("session check URL not configured");
        }
        String body = new JsonObject().put("session", sessionToken).encode();
        return postWithRetry(vertx, httpClient, sessionCheckUrl, apiToken, body)
            .map(response -> switch (response.getKey()) {
                case 200 -> response.getValue().toJsonObject().getBoolean("active", false);
                case 404 -> false;
                default -> throw new IllegalStateException("session check status " + response.getKey());
            });
    }

    private static String tokenPrefix(String token) {
        if (token == null) return "";
        return token.substring(0, Math.min(8, token.length()));
    }

    private void handleMedia(ServerWebSocket ws, StreamMessage msg) {
        // The socket's own stream: a message cannot reach into another call's stream.
        String streamSid = wsToStreamSid.get(ws);
        StreamSession session = streamSid == null ? null : activeStreams.get(streamSid);
        if (session == null || session.resolved.get()) {
            return;
        }

        byte[] payload = AudioDecoder.decodeBase64(msg.media.payload);
        short[] pcm16 = AudioDecoder.decodeMulawToPcm16(payload);
        double[] float32_input = AudioDecoder.pcm16ToDouble(pcm16);
        double[] float32_16k = AudioResampler.resampleLinear(float32_input, session.sampleRate, 16000);

        double chunkDurationMs = (float32_16k.length / 16000.0) * 1000.0;
        double streamElapsedMs = System.currentTimeMillis() - session.startTimeMs;
        double chunkStartMs = Math.max(0, streamElapsedMs - chunkDurationMs);

        session.mediaChunkCounter++;
        session.totalAudioMs += chunkDurationMs;
        session.appendRawAudio(float32_16k);

        if (session.dumper.isEnabled()) {
            session.dumper.append(float32_16k);
        }

        // Run tone detector on rolling buffer to catch beeps that VAD may classify as silence
        // (the detector itself rejects tones starting before minBeepStartMs).
        if (!session.resolved.get()
            && session.totalAudioMs >= minBeepStartMs
            && session.totalAudioMs - session.lastToneCheckMs >= 500) {
            session.lastToneCheckMs = session.totalAudioMs;
            double[] recentAudio = session.getRecentAudio(1500);
            if (recentAudio.length >= 640) { // at least 40ms
                double checkStartMs = Math.max(0, session.totalAudioMs - 1500);
                Detector.AudioSegment toneSeg = new Detector.AudioSegment(
                    recentAudio, 16000, (recentAudio.length / 16000.0) * 1000.0, checkStartMs
                );
                DetectionResult toneResult = toneEnergyDetector.process(toneSeg);
                if (toneResult != null) {
                    logger.info("Tone detected in rolling buffer call_sid={} stream_sid={} start_ms={} reason=\"{}\"",
                        session.callSid, session.streamSid, (int) checkStartMs, toneResult.reason);
                    // resolveWithResult runs onResultLogged (logResultAndClose) itself, once.
                    session.pipeline.resolveWithResult(toneResult);
                }
            }
        }

        boolean shouldLog = session.mediaChunkCounter == 1
            || (System.currentTimeMillis() - session.lastMediaLogMs) >= 5000;
        if (shouldLog) {
            session.lastMediaLogMs = System.currentTimeMillis();
            logger.info("Receiving audio call_sid={} stream_sid={} chunks={} total_audio_ms={} elapsed_ms={}",
                session.callSid, session.streamSid, session.mediaChunkCounter, (int) session.totalAudioMs, (int) streamElapsedMs);
        }

        List<EnergyVad.VadSegment> segments = session.vad.process(float32_16k, chunkStartMs);
        if (!segments.isEmpty()) {
            logger.debug("VAD produced {} segment(s) call_sid={} stream_sid={}",
                segments.size(), session.callSid, session.streamSid);
        }
        processVadSegments(session, segments);

        checkSpeech(session, float32_input);
    }

    /**
     * Stage one: recognize the greeting. A voicemail result is reported at once (beep=false); the stream
     * stays open for the beep detector.
     */
    private void checkSpeech(StreamSession session, double[] pcm8k) {
        if (session.speech == null || session.resolved.get()) {
            return;
        }
        short[] window = session.speech.append(pcm8k);
        if (window == null) {
            return;
        }
        // An unverified stream must not use the shared recognizer. A slow session check can cost the 5 s
        // check, but the 10 s and 15 s windows hold all audio from the start, so it is still recognized.
        if (!Boolean.TRUE.equals(session.sessionVerified)) {
            return;
        }
        int seconds = window.length / 16000;
        if (speechChecker.busy()) {
            shedSinceLog++;
            if (System.currentTimeMillis() - lastShedLogMs >= SHED_LOG_INTERVAL_MS) {
                logger.warn("Speech recognizer busy, checks skipped skipped={} last_call_sid={} last_stream_sid={} check_s={}",
                    shedSinceLog, session.callSid, session.streamSid, seconds);
                lastShedLogMs = System.currentTimeMillis();
                shedSinceLog = 0;
            }
            return;
        }
        session.speech.submitted(window);
        speechChecker.check(window, () -> !session.resolved.get() && !session.speechVoicemail)
            .onSuccess(match -> {
                if (match != null) {
                    handleSpeechVoicemail(session, "speech: " + match + " at " + seconds + " s");
                }
            })
            // Class name only: a message could carry recognized text.
            .onFailure(err -> {
                logger.warn("Speech check failed call_sid={} stream_sid={} check_s={} error={}",
                    session.callSid, session.streamSid, seconds, err.getClass().getName());
                metrics.incrementErrors();
            });
    }

    private void handleSpeechVoicemail(StreamSession session, String reason) {
        if (session.resolved.get() || session.speechVoicemail) {
            return;
        }
        session.speechVoicemail = true;
        session.speech = null;
        long elapsedMs = System.currentTimeMillis() - session.startTimeMs;
        metrics.recordDetection("voicemail", elapsedMs);
        logDecision(session, "DECISION: VOICEMAIL call_sid={} stream_sid={} detector=speech reason=\"{}\" detection_time_ms={}",
            session.callSid, session.streamSid, reason, elapsedMs);
        sendActionCallback(session, "voicemail", false, reason, null, elapsedMs);
    }

    /** MDC tags land in the JSON log contract (session_token = audit key); never left on the shared thread. */
    private static void logDecision(StreamSession session, String format, Object... args) {
        org.slf4j.MDC.put("session_token", session.sessionToken);
        org.slf4j.MDC.put("call_id", session.callSid);
        try {
            logger.info(format, args);
        } finally {
            org.slf4j.MDC.clear();
        }
    }

    private void processVadSegments(StreamSession session, List<EnergyVad.VadSegment> segments) {
        for (EnergyVad.VadSegment segment : segments) {
            if (session.resolved.get()) {
                break;
            }
            double durationMs = segment.endMs() - segment.startMs();
            logger.debug("Processing VAD segment call_sid={} stream_sid={} duration_ms={} start_ms={}",
                session.callSid, session.streamSid, (int) durationMs, (int) segment.startMs());
            Detector.AudioSegment audioSeg = new Detector.AudioSegment(
                segment.pcmData(), 16000, durationMs, segment.startMs()
            );
            session.pipeline.processSegment(audioSeg);
        }
    }

    private void handleStop(ServerWebSocket ws, StreamMessage msg) {
        String streamSid = wsToStreamSid.get(ws);
        if (streamSid == null) {
            logger.warn("Stop event on a socket without a stream, ignored remote={}", ws.remoteAddress());
            return;
        }
        logger.info("EVENT: stop seq={} stream_sid={} call_sid={} session={}",
            msg.sequenceNumber, streamSid, msg.stop.callSid, msg.stop.session);
        StreamSession session = activeStreams.get(streamSid);
        if (session != null && !session.resolved.get()) {
            List<EnergyVad.VadSegment> flushed = session.vad.flush();
            if (!flushed.isEmpty()) {
                logger.info("Flushed {} VAD segments on stop for call_sid={}", flushed.size(), session.callSid);
            }
            processVadSegments(session, flushed);
        }
        // Give detectors a brief moment to process flushed segments before closing
        vertx.setTimer(300, id -> {
            // Already removed when the socket closed first; the ID may be in use again by then.
            if (wsToStreamSid.remove(ws) != null) {
                cleanupSession(streamSid);
            }
            if (!ws.isClosed()) {
                ws.close((short) 1000, "Stopped");
            }
        });
    }

    private void handleDtmf(StreamMessage msg) {
        logger.info("EVENT: dtmf seq={} stream_sid={} track={} digit={}",
            msg.sequenceNumber, msg.streamSid, msg.dtmf.track, msg.dtmf.digit);
    }

    private void handleTimeout(ServerWebSocket ws, StreamSession session) {
        // Same flag as the pipeline: a late detector result after this cannot send a second callback.
        if (!session.resolved.compareAndSet(false, true)) {
            return;
        }
        long elapsedMs = System.currentTimeMillis() - session.startTimeMs;
        if (session.speechVoicemail) {
            // Already reported; the call stays connected.
            logger.info("No beep within timeout after speech voicemail call_sid={} stream_sid={} elapsed_ms={}",
                session.callSid, session.streamSid, elapsedMs);
        } else {
            metrics.recordDetection("unknown", elapsedMs);
            logger.info("DECISION: UNKNOWN (timeout) call_sid={} stream_sid={} elapsed_ms={} reason=\"No voicemail detected within timeout\"",
                session.callSid, session.streamSid, elapsedMs);
            sendActionCallback(session, "unknown", false, "No voicemail detected within timeout", 0.0, elapsedMs);
        }
        closeStream(ws, session, "Timeout - no beep detected");
    }

    /** A detector heard the beep: report it (beep=true) and close. */
    private void logResultAndClose(ServerWebSocket ws, StreamSession session, DetectionResult result) {
        long elapsedMs = System.currentTimeMillis() - session.startTimeMs;
        if (!session.speechVoicemail) {
            metrics.recordDetection(result.result.value, elapsedMs);
        }
        logDecision(session, "DECISION: {} call_sid={} stream_sid={} detector={} confidence={} reason=\"{}\" detection_time_ms={}",
            result.result, session.callSid, session.streamSid, result.detector, result.confidence, result.reason, elapsedMs);
        sendActionCallback(session, result.result.value, true, result.reason, result.confidence, elapsedMs);
        closeStream(ws, session, "Detection complete");
    }

    private void closeStream(ServerWebSocket ws, StreamSession session, String reason) {
        cleanupSession(session.streamSid);
        wsToStreamSid.remove(ws);
        if (!ws.isClosed()) {
            ws.close((short) 1000, reason);
        }
    }

    /**
     * Send the AMD result to the Laravel callback endpoint.
     * The callback is fire-and-forget: the stream does not wait for it.
     */
    private void sendActionCallback(StreamSession session, String result, boolean beep, String reason,
                                     Double confidence, long detectionTimeMs) {
        if (session.sessionVerified == null) {
            logger.info("Holding AMD result until session is verified call_sid={} stream_sid={} result={} beep={}",
                session.callSid, session.streamSid, result, beep);
            session.heldCallback = () -> sendActionCallback(session, result, beep, reason, confidence, detectionTimeMs);
            return;
        }
        if (!session.sessionVerified) {
            logger.warn("Dropping AMD result for unverified session call_sid={} stream_sid={} result={}",
                session.callSid, session.streamSid, result);
            return;
        }
        if (actionCallbackUrl == null || actionCallbackUrl.isEmpty()) {
            logger.debug("No action callback URL configured, skipping callback");
            return;
        }

        JsonObject payload = new JsonObject()
            .put("callSid", session.callSid)
            .put("streamSid", session.streamSid)
            .put("session", session.sessionToken)
            .put("result", result)
            .put("beep", beep)
            .put("detectionTimeMs", detectionTimeMs)
            .put("reason", reason);
        if (confidence != null) {
            payload.put("confidence", confidence);
        }

        logDecision(session, "Sending AMD action callback to {} call_sid={} result={} beep={}",
            actionCallbackUrl, session.callSid, result, beep);

        postCallback(vertx, httpClient, actionCallbackUrl, apiToken, payload.encode()).onComplete(ar -> {
            if (ar.succeeded()) {
                logger.info("AMD action callback sent call_sid={} result={} beep={} status={}",
                    session.callSid, result, beep, ar.result());
            } else {
                logger.warn("AMD action callback failed call_sid={} result={} beep={} error={}",
                    session.callSid, result, beep, ar.cause().getMessage());
            }
        });
    }

    /** POST the result callback with {@link #postWithRetry}. Completes with the final status code. */
    static Future<Integer> postCallback(Vertx vertx, HttpClient client, String url, String token, String json) {
        return postWithRetry(vertx, client, url, token, json).map(Map.Entry::getKey);
    }

    /**
     * POST to Laravel (SSL follows the URL scheme) with a 5 s timeout per attempt and one retry
     * after 1 s on a timeout, connection error or 5xx. Completes with the final status and body.
     */
    private static Future<Map.Entry<Integer, Buffer>> postWithRetry(Vertx vertx, HttpClient client, String url,
                                                                    String token, String json) {
        return postOnce(client, url, token, json).transform(ar -> {
            if (ar.succeeded() && ar.result().getKey() < 500) {
                return Future.succeededFuture(ar.result());
            }
            return vertx.timer(RETRY_DELAY_MS).compose(v -> postOnce(client, url, token, json));
        });
    }

    private static Future<Map.Entry<Integer, Buffer>> postOnce(HttpClient client, String url, String token, String json) {
        RequestOptions options = new RequestOptions()
            .setMethod(HttpMethod.POST)
            .setAbsoluteURI(url)
            .setConnectTimeout(REQUEST_TIMEOUT_MS)
            .setIdleTimeout(REQUEST_TIMEOUT_MS)
            .putHeader("Content-Type", "application/json")
            .putHeader("Accept", "application/json")
            .putHeader("Authorization", "Bearer " + token);
        return client.request(options)
            .compose(req -> req.send(json))
            // Reading the body also drains it, so the connection is reused.
            .compose(resp -> resp.body().map(body -> Map.entry(resp.statusCode(), body)))
            .timeout(REQUEST_TIMEOUT_MS, TimeUnit.MILLISECONDS);
    }

    public Future<Void> close() {
        return httpClient.close();
    }

    private void cleanupSession(String streamSid) {
        if (streamSid == null) return;
        StreamSession session = activeStreams.remove(streamSid);
        if (session != null) {
            session.dispose(vertx);
            metrics.decrementActiveStreams();
        }
    }
}
