package com.cloudonix.opbx.amd.stream;

import com.cloudonix.opbx.amd.Config;
import com.cloudonix.opbx.amd.metrics.MetricsService;
import com.cloudonix.opbx.amd.speech.SpeechChecker;
import com.fasterxml.jackson.databind.ObjectMapper;
import io.vertx.core.Context;
import io.vertx.core.Future;
import io.vertx.core.http.WebSocketFrame;
import io.vertx.core.buffer.Buffer;
import io.vertx.core.Vertx;
import io.vertx.core.VerticleBase;
import io.vertx.core.http.HttpServerRequest;
import io.vertx.core.http.WebSocket;
import io.vertx.core.http.WebSocketClientOptions;
import io.vertx.core.http.WebSocketClient;
import io.vertx.core.json.JsonObject;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

import java.util.List;
import java.util.concurrent.BlockingQueue;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.LinkedBlockingQueue;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.function.BooleanSupplier;
import java.util.function.Function;

import static org.junit.jupiter.api.Assertions.*;

/**
 * Drives StreamHandler over a real WebSocket against a fake Laravel that holds the
 * session-check response until the test releases it.
 */
class StreamHandlerAuthTest {
    private static final String TOKEN = "tok-abcdefghijklmnop";

    private Vertx vertx;
    /** A field, not per connect: Vert.x 5 closes an unreachable client, which can drop a handshake mid-flight. */
    private WebSocketClient wsClient;
    private int laravelPort;
    private volatile StreamHandler handler;
    private volatile Context handlerContext;
    private final MetricsService metrics = new MetricsService();
    /** Session-check requests waiting for the test to answer, with the context to answer on. */
    private final BlockingQueue<Pending> sessionChecks = new LinkedBlockingQueue<>();
    private final BlockingQueue<JsonObject> actionCallbacks = new LinkedBlockingQueue<>();

    private record Pending(HttpServerRequest req, JsonObject body, String auth, Context ctx) {
        void respond(int status, String json) {
            ctx.runOnContext(v -> req.response().setStatusCode(status)
                .putHeader("Content-Type", "application/json").end(json));
        }

        /** Closes the connection without an answer. */
        void drop() {
            ctx.runOnContext(v -> req.connection().close());
        }
    }

    @BeforeEach
    void setUp() throws Exception {
        vertx = Vertx.vertx();
        wsClient = vertx.createWebSocketClient();
        laravelPort = await(vertx.createHttpServer().requestHandler(req -> {
            Context ctx = Vertx.currentContext();
            req.body().onSuccess(buf -> {
                JsonObject body = buf.toJsonObject();
                if (req.path().equals("/api/voice/amd-session")) {
                    sessionChecks.add(new Pending(req, body, req.getHeader("Authorization"), ctx));
                } else {
                    actionCallbacks.add(body);
                    req.response().end("{}");
                }
            });
        }).listen(0, "127.0.0.1")).actualPort();
    }

    @AfterEach
    void tearDown() throws Exception {
        await(vertx.close());
    }

    @Test
    void sessionCheckUrlIsDerivedFromActionUrl() {
        assertEquals("http://nginx/api/voice/amd-session",
            Config.deriveSessionCheckUrl("http://nginx/api/voice/amd-action", null));
        assertEquals("https://x/check",
            Config.deriveSessionCheckUrl("http://nginx/api/voice/amd-action", "https://x/check"));
        assertEquals("http://nginx/api/voice/amd-session",
            Config.deriveSessionCheckUrl("http://nginx/api/voice/amd-action", " "));
        assertEquals("", Config.deriveSessionCheckUrl("http://nginx/api/voice/other", null));
    }

    @Test
    void resultIsHeldUntilVerifiedThenSent() throws Exception {
        WebSocket ws = connect(startAmd(200));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));

        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);
        assertNotNull(check);
        assertEquals(TOKEN, check.body().getString("session"));
        assertEquals("Bearer test-token", check.auth());

        // 200 ms detection timeout produced an UNKNOWN result and closed the stream.
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(300, TimeUnit.MILLISECONDS), "callback sent before verification");

        check.respond(200, "{\"active\":true}");
        JsonObject action = actionCallbacks.poll(5, TimeUnit.SECONDS);
        assertNotNull(action, "held callback not sent after verification");
        assertEquals("unknown", action.getString("result"));
        assertEquals(Boolean.FALSE, action.getValue("beep"));
        assertFalse(action.containsKey("action"));
        assertEquals(TOKEN, action.getString("session"));
    }

    @Test
    void heldResultIsDroppedOn404() throws Exception {
        WebSocket ws = connect(startAmd(200));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));

        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);
        assertNotNull(check);
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));

        check.respond(404, "{}");
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "callback sent for unknown session");
    }

    @Test
    void unknownSessionIsClosedWith1008() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));

        sessionChecks.poll(5, TimeUnit.SECONDS).respond(404, "{}");
        assertEquals((short) 1008, closed.get(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(300, TimeUnit.MILLISECONDS));
        assertNoRetry();
    }

    @Test
    void aClientErrorIsNotRetried() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));

        sessionChecks.poll(5, TimeUnit.SECONDS).respond(401, "{}");
        assertEquals((short) 1008, closed.get(5, TimeUnit.SECONDS));
        assertNoRetry();
    }

    @Test
    void aBlankTokenIsRejectedWithoutACheck() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000).replace(TOKEN, " ")));

        assertEquals((short) 1008, closed.get(5, TimeUnit.SECONDS));
        assertNoRetry();
    }

    @Test
    void aSlowSessionCheckStillVerifiesTheStream() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        await(ws.writeTextMessage(start(8000)));
        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);

        Thread.sleep(3000); // a busy Laravel
        check.respond(200, "{\"active\":true}");

        waitFor(() -> handler.isVerified("MZ1"));
        assertNoRetry();
    }

    @Test
    void aTimedOutSessionCheckIsRetried() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        await(ws.writeTextMessage(start(8000)));
        assertNotNull(sessionChecks.poll(5, TimeUnit.SECONDS)); // never answered

        sessionChecks.poll(8, TimeUnit.SECONDS).respond(200, "{\"active\":true}");

        waitFor(() -> handler.isVerified("MZ1"));
    }

    @Test
    void aDroppedConnectionIsRetried() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        await(ws.writeTextMessage(start(8000)));

        sessionChecks.poll(5, TimeUnit.SECONDS).drop();
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(200, "{\"active\":true}");

        waitFor(() -> handler.isVerified("MZ1"));
    }

    @Test
    void aServerErrorIsRetriedAndTheHeldResultIsSentOnce() throws Exception {
        WebSocket ws = connect(startAmd(200));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS)); // result is now held

        check.respond(503, "{}");
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(200, "{\"active\":true}");

        assertNotNull(actionCallbacks.poll(5, TimeUnit.SECONDS), "held callback not sent");
        assertNull(actionCallbacks.poll(500, TimeUnit.MILLISECONDS), "held callback sent twice");
    }

    @Test
    void twoServerErrorsRejectTheStream() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));

        sessionChecks.poll(5, TimeUnit.SECONDS).respond(500, "{}");
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(503, "{}");

        assertEquals((short) 1008, closed.get(5, TimeUnit.SECONDS));
        assertEquals(1, metrics.getMetrics().errorsTotal());
        assertNoRetry();
    }

    @Test
    void twoServerErrorsDropTheHeldResult() throws Exception {
        WebSocket ws = connect(startAmd(200));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS)); // result is now held

        check.respond(500, "{}");
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(500, "{}");

        waitFor(() -> metrics.getMetrics().errorsTotal() == 1);
        assertNull(actionCallbacks.poll(500, TimeUnit.MILLISECONDS), "callback sent for unverified session");
    }

    @Test
    void aStreamVerifiedAfterItsFirstSpeechCheckIsRecognizedAtTenSeconds() throws Exception {
        AtomicInteger calls = new AtomicInteger();
        WebSocket ws = connect(startAmd(30_000, audio -> {
            calls.incrementAndGet();
            return "please leave a message";
        }));
        await(ws.writeTextMessage(start(8000)));
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(503, "{}");
        Pending retry = sessionChecks.poll(5, TimeUnit.SECONDS);

        sendNoise(ws, 5020); // past the 5 s check, still unverified
        awaitProcessed(ws);
        retry.respond(200, "{\"active\":true}");
        waitFor(() -> handler.isVerified("MZ1"));
        sendNoise(ws, 5000);

        JsonObject speech = actionCallbacks.poll(5, TimeUnit.SECONDS);
        assertNotNull(speech);
        assertEquals("speech: strong phrase at 10 s", speech.getString("reason"));
        assertEquals(1, calls.get());
    }

    private void assertNoRetry() throws InterruptedException {
        // Longer than the 1 s retry delay.
        assertNull(sessionChecks.poll(1500, TimeUnit.MILLISECONDS), "session check retried");
    }

    private static void sendNoise(WebSocket ws, int ms) {
        String frame = noise();
        for (int t = 0; t < ms; t += 20) {
            ws.writeTextMessage(frame);
        }
    }

    /** The server answers a ping only after the frames before it. */
    private static void awaitProcessed(WebSocket ws) throws Exception {
        CompletableFuture<Buffer> pong = new CompletableFuture<>();
        ws.pongHandler(pong::complete);
        ws.writePing(Buffer.buffer("sync"));
        pong.get(5, TimeUnit.SECONDS);
    }

    @Test
    void unsupportedSampleRateIsClosedWith1003() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(1)));

        assertEquals((short) 1003, closed.get(5, TimeUnit.SECONDS));
        assertNull(sessionChecks.poll(300, TimeUnit.MILLISECONDS), "rejected stream must not be checked");
    }

    @Test
    void connectionWithoutStartIsClosed() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);

        assertEquals((short) 1008, closed.get(StreamHandler.START_TIMEOUT_MS + 3000, TimeUnit.MILLISECONDS));
    }

    @Test
    void aBeepSendsExactlyOneCallback() throws Exception {
        WebSocket ws = connect(startAmd(30_000));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(200, "{\"active\":true}");

        // 2.5 s silence, 0.8 s beep, 0.5 s silence: caught by the rolling buffer (and the VAD).
        // Not awaited: the worker closes the socket on detection, failing the trailing writes.
        int[] plan = {2500, 800, 500};
        for (int part = 0; part < plan.length; part++) {
            for (int ms = 0; ms < plan[part]; ms += 20) {
                ws.writeTextMessage(media(part == 1));
            }
        }

        JsonObject action = actionCallbacks.poll(5, TimeUnit.SECONDS);
        assertNotNull(action);
        assertEquals("voicemail", action.getString("result"));
        assertEquals(Boolean.TRUE, action.getValue("beep"));
        assertEquals(0.9, action.getDouble("confidence"));
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "second callback for one detection");
    }

    @Test
    void speechThenBeepSendsTwoCallbacksInOrderAndCountsTheCallOnce() throws Exception {
        WebSocket ws = connect(startAmd(30_000, audio -> "please leave a message"));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        verify("MZ1");

        send(ws, "MZ1", false, 5020); // 5 s and the frame that primes the upsampler
        JsonObject speech = actionCallbacks.poll(5, TimeUnit.SECONDS);
        assertNotNull(speech);
        assertEquals("voicemail", speech.getString("result"));
        assertEquals(Boolean.FALSE, speech.getValue("beep"));
        assertFalse(speech.containsKey("confidence"));
        assertEquals("speech: strong phrase at 5 s", speech.getString("reason"));
        assertFalse(closed.isDone(), "stream must stay open for the beep");

        sendBeep(ws);
        JsonObject beep = actionCallbacks.poll(5, TimeUnit.SECONDS);
        assertNotNull(beep);
        assertEquals(Boolean.TRUE, beep.getValue("beep"));
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(500, TimeUnit.MILLISECONDS));
        assertEquals(1, metrics.getMetrics().totalDetections());
    }

    @Test
    void twoMatchingChecksSendOneSpeechCallback() throws Exception {
        CountDownLatch release = new CountDownLatch(1);
        AtomicInteger calls = new AtomicInteger();
        WebSocket ws = connect(startAmd(30_000, blockedUntil(release, calls)));
        await(ws.writeTextMessage(start(8000)));
        verify("MZ1");

        send(ws, "MZ1", false, 5020); // 5 s check, blocked in the recognizer
        String noise = noise();
        for (int t = 0; t < 5000; t += 20) {
            ws.writeTextMessage(noise); // 10 s check, waiting behind it
        }
        waitFor(() -> calls.get() == 1);
        Thread.sleep(300); // let the event loop take the queued audio

        // Hold the event loop until the second check has started, so neither result is handled before both ran.
        handlerContext.runOnContext(v -> {
            release.countDown();
            while (calls.get() < 2) {
                Thread.onSpinWait();
            }
        });

        assertNotNull(actionCallbacks.poll(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "voicemail reported twice");
        assertEquals(1, metrics.getMetrics().totalDetections());
    }

    /** 20 ms of loud noise (fixed seed): not quiet, so the next check is due, and not a tone. */
    private static String noise() {
        java.util.Random random = new java.util.Random(1);
        byte[] mulaw = new byte[160];
        for (int i = 0; i < mulaw.length; i++) {
            mulaw[i] = linearToMulaw((short) (random.nextInt(8000) - 4000));
        }
        return new JsonObject().put("event", "media").put("streamSid", "MZ1")
            .put("media", new JsonObject().put("track", "inbound")
                .put("payload", java.util.Base64.getEncoder().encodeToString(mulaw)))
            .encode();
    }

    @Test
    void aBeepBeforeTheSpeechResultSendsOnlyTheBeep() throws Exception {
        CountDownLatch release = new CountDownLatch(1);
        WebSocket ws = connect(startAmd(30_000, blockedUntil(release, new AtomicInteger())));
        await(ws.writeTextMessage(start(8000)));
        verify("MZ1");

        send(ws, "MZ1", false, 5020); // 5 s and the frame that primes the upsampler
        sendBeep(ws);
        assertEquals(Boolean.TRUE, actionCallbacks.poll(5, TimeUnit.SECONDS).getValue("beep"));

        release.countDown();
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "late speech result sent");
        assertEquals(1, metrics.getMetrics().totalDetections());
    }

    @Test
    void speechThenTimeoutSendsNoUnknown() throws Exception {
        WebSocket ws = connect(startAmd(1500, audio -> "please leave a message"));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        verify("MZ1");

        send(ws, "MZ1", false, 5020); // 5 s and the frame that primes the upsampler
        assertEquals("voicemail", actionCallbacks.poll(5, TimeUnit.SECONDS).getString("result"));
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));
        assertNull(actionCallbacks.poll(500, TimeUnit.MILLISECONDS));
    }

    @Test
    void aPendingSessionNeverReachesTheRecognizerAndItsBeepIsHeld() throws Exception {
        AtomicInteger calls = new AtomicInteger();
        Pending check = sendGreetingAndBeepBeforeTheSessionAnswer(calls);
        assertNull(actionCallbacks.poll(300, TimeUnit.MILLISECONDS), "callback sent before verification");

        check.respond(200, "{\"active\":true}");
        assertEquals(Boolean.TRUE, actionCallbacks.poll(5, TimeUnit.SECONDS).getValue("beep"));
        assertEquals(0, calls.get());
    }

    @Test
    void aRejectedSessionNeverReachesTheRecognizer() throws Exception {
        AtomicInteger calls = new AtomicInteger();
        Pending check = sendGreetingAndBeepBeforeTheSessionAnswer(calls);

        check.respond(404, "{}");
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "callback sent for unknown session");
        assertEquals(0, calls.get());
    }

    /** 5 s of audio and a beep while the session check is unanswered; returns once the beep closed the stream. */
    private Pending sendGreetingAndBeepBeforeTheSessionAnswer(AtomicInteger calls) throws Exception {
        WebSocket ws = connect(startAmd(30_000, audio -> {
            calls.incrementAndGet();
            return "please leave a message";
        }));
        CompletableFuture<Short> closed = closeCode(ws);
        await(ws.writeTextMessage(start(8000)));
        Pending check = sessionChecks.poll(5, TimeUnit.SECONDS);

        send(ws, "MZ1", false, 5020); // 5 s and the frame that primes the upsampler
        sendBeep(ws);
        assertEquals((short) 1000, closed.get(5, TimeUnit.SECONDS));
        return check;
    }

    @Test
    void aStreamThatEndedWhileItsCheckWaitedIsNotRecognized() throws Exception {
        CountDownLatch release = new CountDownLatch(1);
        AtomicInteger calls = new AtomicInteger();
        int port = startAmd(30_000, blockedUntil(release, calls));
        WebSocket busy = connect(port);
        await(busy.writeTextMessage(start(8000)));
        verify("MZ1");
        send(busy, "MZ1", false, 5020); // 5 s and the frame that primes the upsampler
        waitFor(() -> calls.get() == 1);

        WebSocket ended = connect(port);
        await(ended.writeTextMessage(start(8000).replace("MZ1", "MZ2")));
        verify("MZ2");
        send(ended, "MZ2", false, 5020); // 5 s and the frame that primes the upsampler
        await(ended.close());
        waitFor(() -> metrics.getMetrics().activeStreams() == 1);

        release.countDown();
        waitFor(() -> metrics.getMetrics().totalDetections() == 1);
        assertEquals(1, calls.get());
    }

    @Test
    void anOversizedMessageClosesItsSocketAndOtherStreamsKeepWorking() throws Exception {
        int port = startAmd(30_000);
        WebSocket call = connect(port);
        await(call.writeTextMessage(start(8000)));
        verify("MZ1");

        WebSocket oneFrame = connect(port);
        CompletableFuture<Short> closed = closeCode(oneFrame);
        oneFrame.writeFrame(WebSocketFrame.textFrame("x".repeat(20_000), true));
        closed.get(5, TimeUnit.SECONDS);

        WebSocket fragmented = connect(port);
        CompletableFuture<Short> closedToo = closeCode(fragmented);
        fragmented.writeFrame(WebSocketFrame.textFrame("x".repeat(10_000), false));
        fragmented.writeFrame(WebSocketFrame.continuationFrame(Buffer.buffer("x".repeat(10_000)), true));
        closedToo.get(5, TimeUnit.SECONDS);

        send(call, "MZ1", false, 2500); // past minBeepStartMs
        sendBeep(call);
        assertNotNull(actionCallbacks.poll(5, TimeUnit.SECONDS));
    }

    @Test
    void mediaAndStopCannotReachAnotherSocketsStream() throws Exception {
        int port = startAmd(30_000);
        WebSocket call = connect(port);
        CompletableFuture<Short> closed = closeCode(call);
        await(call.writeTextMessage(start(8000)));
        verify("MZ1");

        WebSocket stranger = connect(port);
        send(stranger, "MZ1", false, 2500);
        sendBeep(stranger); // every frame names MZ1
        stranger.writeTextMessage(new JsonObject().put("event", "stop").put("streamSid", "MZ1")
            .put("stop", new JsonObject().put("callSid", "CA1")).encode());
        assertNull(actionCallbacks.poll(1, TimeUnit.SECONDS), "audio of another socket was used");
        assertFalse(closed.isDone());
        assertEquals(1, metrics.getMetrics().activeStreams());

        send(call, "MZ1", false, 2500); // past minBeepStartMs
        sendBeep(call);
        assertNotNull(actionCallbacks.poll(5, TimeUnit.SECONDS));
    }

    @Test
    void compressionIsNotNegotiatedAndAClientOfferingItStillWorks() throws Exception {
        int port = startAmd(30_000);
        WebSocketClient compressing = vertx.createWebSocketClient(
            new WebSocketClientOptions().setTryUsePerMessageCompression(true).setTryUsePerFrameCompression(true));
        WebSocket call = await(compressing.connect(port, "127.0.0.1", "/ws/detect"));
        assertNull(call.headers().get("sec-websocket-extensions"));

        await(call.writeTextMessage(start(8000)));
        verify("MZ1");
        send(call, "MZ1", false, 2500); // past minBeepStartMs
        sendBeep(call);
        assertNotNull(actionCallbacks.poll(5, TimeUnit.SECONDS));
    }

    private static Function<short[], String> blockedUntil(CountDownLatch release, AtomicInteger calls) {
        return audio -> {
            calls.incrementAndGet();
            try {
                release.await(5, TimeUnit.SECONDS);
            } catch (InterruptedException e) {
                throw new IllegalStateException(e);
            }
            return "please leave a message";
        };
    }

    /** Answers the next session check as active and waits until the handler has taken the answer. */
    private void verify(String streamSid) throws Exception {
        sessionChecks.poll(5, TimeUnit.SECONDS).respond(200, "{\"active\":true}");
        waitFor(() -> handler.isVerified(streamSid));
    }

    private static void waitFor(BooleanSupplier condition) throws InterruptedException {
        long deadline = System.nanoTime() + TimeUnit.SECONDS.toNanos(5);
        while (!condition.getAsBoolean()) {
            assertTrue(System.nanoTime() < deadline, "condition not met");
            Thread.sleep(10);
        }
    }

    /** Not awaited: the worker may close the socket on detection, failing the trailing writes. */
    private static void send(WebSocket ws, String streamSid, boolean tone, int ms) {
        String frame = media(tone).replace("MZ1", streamSid);
        for (int t = 0; t < ms; t += 20) {
            ws.writeTextMessage(frame);
        }
    }

    private static void sendBeep(WebSocket ws) {
        send(ws, "MZ1", true, 800);
        send(ws, "MZ1", false, 500);
    }

    /** 20 ms of 8 kHz mu-law: an 850 Hz tone or silence. */
    private static String media(boolean tone) {
        byte[] mulaw = new byte[160];
        for (int i = 0; i < mulaw.length; i++) {
            mulaw[i] = linearToMulaw(tone ? (short) (8000 * Math.sin(2 * Math.PI * 850 * i / 8000.0)) : 0);
        }
        return new JsonObject().put("event", "media").put("streamSid", "MZ1")
            .put("media", new JsonObject().put("track", "inbound")
                .put("payload", java.util.Base64.getEncoder().encodeToString(mulaw)))
            .encode();
    }

    private static byte linearToMulaw(short sample) {
        int sign = (sample >> 8) & 0x80;
        int s = sign != 0 ? -sample : sample;
        s = Math.min(s, 32635) + 0x84;
        int exponent = 7;
        for (int mask = 0x4000; (s & mask) == 0 && exponent > 0; exponent--, mask >>= 1) {
        }
        int mantissa = (s >> (exponent + 3)) & 0x0F;
        return (byte) ~(sign | (exponent << 4) | mantissa);
    }

    /** Deploys a StreamHandler on its own verticle context, as AmdWorkerVerticle does; returns the WS port. */
    private int startAmd(int detectionTimeoutMs) throws Exception {
        return startAmd(detectionTimeoutMs, null);
    }

    private int startAmd(int detectionTimeoutMs, Function<short[], String> transcriber) throws Exception {
        String base = "http://127.0.0.1:" + laravelPort + "/api/voice/amd-action";
        int[] port = new int[1];
        await(vertx.deployVerticle(new VerticleBase() {
            @Override
            public Future<?> start() {
                handlerContext = context;
                SpeechChecker checker = transcriber == null ? null
                    : new SpeechChecker(vertx.createSharedWorkerExecutor("speech-test", 1), transcriber);
                handler = new StreamHandler(vertx, 10, detectionTimeoutMs, List.of("speech", "tone_energy"),
                    checker, metrics, new ObjectMapper(), false, "/tmp", "test-token",
                    base, Config.deriveSessionCheckUrl(base, null), 2000);
                return vertx.createHttpServer(StreamHandler.serverOptions()).webSocketHandler(handler::handleConnection).listen(0, "127.0.0.1")
                    .onSuccess(s -> port[0] = s.actualPort());
            }
        }));
        return port[0];
    }

    private WebSocket connect(int port) throws Exception {
        return await(wsClient.connect(port, "127.0.0.1", "/ws/detect"));
    }

    private static CompletableFuture<Short> closeCode(WebSocket ws) {
        CompletableFuture<Short> f = new CompletableFuture<>();
        ws.closeHandler(v -> f.complete(ws.closeStatusCode()));
        return f;
    }

    private static String start(int sampleRate) {
        return new JsonObject()
            .put("event", "start").put("sequenceNumber", "1").put("streamSid", "MZ1")
            .put("start", new JsonObject()
                .put("streamSid", "MZ1").put("session", TOKEN).put("callSid", "CA1")
                .put("mediaFormat", new JsonObject()
                    .put("encoding", "audio/x-mulaw").put("sampleRate", sampleRate).put("channels", 1)))
            .encode();
    }

    private static <T> T await(Future<T> f) throws Exception {
        return f.toCompletionStage().toCompletableFuture().get(5, TimeUnit.SECONDS);
    }
}
