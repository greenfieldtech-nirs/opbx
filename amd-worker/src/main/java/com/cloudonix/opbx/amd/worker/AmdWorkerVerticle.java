package com.cloudonix.opbx.amd.worker;

import com.cloudonix.opbx.amd.Config;
import com.cloudonix.opbx.amd.metrics.MetricsService;
import com.cloudonix.opbx.amd.speech.SpeechChecker;
import com.cloudonix.opbx.amd.speech.VoskTranscriber;
import com.cloudonix.opbx.amd.stream.StreamHandler;
import com.fasterxml.jackson.databind.ObjectMapper;
import io.vertx.core.AbstractVerticle;
import io.vertx.core.Future;
import io.vertx.core.Promise;
import io.vertx.core.WorkerExecutor;
import io.vertx.core.http.HttpServer;
import io.vertx.core.http.HttpServerOptions;
import io.vertx.core.json.JsonObject;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.util.Set;

public class AmdWorkerVerticle extends AbstractVerticle {
    private static final Logger logger = LoggerFactory.getLogger(AmdWorkerVerticle.class);

    /** In the image: /app/vosk-model (WORKDIR /app). */
    private static final String SPEECH_MODEL_DIR = "vosk-model";
    private static final Set<String> DETECTORS = Set.of("speech", "tone_energy");

    private final Config config;
    private final ObjectMapper mapper = new ObjectMapper();
    private final MetricsService metrics = new MetricsService();
    private HttpServer wsServer;
    private HttpServer httpServer;
    private SpeechChecker speechChecker;
    private StreamHandler streamHandler;

    public AmdWorkerVerticle(Config config) {
        this.config = config;
    }

    @Override
    public void start(Promise<Void> startPromise) {
        metrics.setMaxStreams(config.maxConcurrentStreams);

        config.detectors.stream().filter(name -> !DETECTORS.contains(name))
            .forEach(name -> logger.warn("Unknown detector in AMD_DETECTORS ignored name={}", name));

        loadSpeechChecker().onComplete(ar -> {
            speechChecker = ar.result();
            startServers(startPromise);
        });
    }

    /** Loads off the event loop; completes with null (beep detector only) when off or not loadable. */
    private Future<SpeechChecker> loadSpeechChecker() {
        if (!config.detectors.contains("speech")) {
            return Future.succeededFuture();
        }
        WorkerExecutor executor = vertx.createSharedWorkerExecutor("amd-speech", 1);
        // Vert.x fails the future on any Throwable, so a missing native library lands in recover too.
        return executor.executeBlocking(() -> new VoskTranscriber(SPEECH_MODEL_DIR))
            .map(transcriber -> {
                metrics.setModelLoaded(true);
                logger.info("Speech model loaded path={}", SPEECH_MODEL_DIR);
                return new SpeechChecker(executor, transcriber);
            })
            .recover(err -> {
                logger.error("Failed to load speech model, speech detector disabled path={} error={}",
                    SPEECH_MODEL_DIR, err.toString());
                return executor.close().map(v -> (SpeechChecker) null);
            });
    }

    private void startServers(Promise<Void> startPromise) {
        streamHandler = new StreamHandler(
            vertx,
            config.maxConcurrentStreams,
            config.defaultTimeoutSeconds * 1000,
            config.detectors,
            speechChecker,
            metrics,
            mapper,
            config.dumpAudio,
            config.dumpAudioPath,
            config.apiToken,
            config.actionCallbackUrl,
            config.sessionCheckUrl,
            config.minBeepStartMs
        );
        if (config.sessionCheckUrl.isEmpty()) {
            logger.error("No AMD session check URL (set AMD_SESSION_CHECK_URL or an AMD_ACTION_CALLBACK_URL ending in /amd-action); every stream will be rejected");
        }

        wsServer = vertx.createHttpServer(StreamHandler.serverOptions().setPort(config.websocketPort));
        wsServer.webSocketHandler(streamHandler::handleConnection);

        httpServer = vertx.createHttpServer(new HttpServerOptions().setPort(config.httpPort));
        httpServer.requestHandler(req -> {
            if (req.method().name().equals("GET") && "/health".equals(req.path())) {
                MetricsService.MetricsSnapshot m = metrics.getMetrics();
                JsonObject json = new JsonObject()
                    .put("status", "healthy")
                    .put("model_loaded", m.modelLoaded())
                    .put("active_streams", m.activeStreams())
                    .put("max_streams", m.maxStreams())
                    .put("total_detections", m.totalDetections())
                    .put("detection_breakdown", new JsonObject()
                        .put("voicemail", m.voicemailDetections())
                        .put("human", m.humanDetections())
                        .put("unknown", m.unknownDetections()))
                    .put("avg_detection_time_ms", m.avgDetectionTimeMs())
                    .put("errors_total", m.errorsTotal())
                    .put("uptime_seconds", m.uptimeSeconds());
                req.response().putHeader("Content-Type", "application/json").end(json.encode());
            } else {
                req.response().setStatusCode(404).end("Not Found");
            }
        });

        Future<HttpServer> wsFuture = wsServer.listen().mapEmpty();
        Future<HttpServer> httpFuture = httpServer.listen().mapEmpty();

        Future.all(wsFuture, httpFuture).onComplete(ar -> {
            if (ar.succeeded()) {
                logger.info("AMD Worker started websocket_port={} http_port={} max_streams={} timeout_seconds={} detectors={} min_beep_start_ms={}",
                    config.websocketPort, config.httpPort, config.maxConcurrentStreams,
                    config.defaultTimeoutSeconds, config.detectors, config.minBeepStartMs);
                startPromise.complete();
            } else {
                startPromise.fail(ar.cause());
            }
        });
    }

    @Override
    public void stop(Promise<Void> stopPromise) {
        Future<? > wsClose = wsServer != null ? wsServer.close() : Future.succeededFuture();
        Future<? > httpClose = httpServer != null ? httpServer.close() : Future.succeededFuture();
        Future<Void> clientClose = streamHandler != null ? streamHandler.close() : Future.succeededFuture();
        Future<Void> speechClose = speechChecker != null ? speechChecker.close() : Future.succeededFuture();
        Future.all(wsClose, httpClose, clientClose, speechClose).onComplete(ar -> stopPromise.complete());
    }
}
