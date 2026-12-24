package com.cloudonix.opbx.amd.speech;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;

import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.ExecutionException;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;

import io.vertx.core.Future;
import io.vertx.core.Vertx;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;

class SpeechCheckerTest {
    private final Vertx vertx = Vertx.vertx();
    private final CountDownLatch running = new CountDownLatch(1);
    private final CountDownLatch release = new CountDownLatch(1);
    private final AtomicInteger calls = new AtomicInteger();
    private final SpeechChecker checker = new SpeechChecker(vertx.createSharedWorkerExecutor("speech-test", 1), audio -> {
        calls.incrementAndGet();
        running.countDown();
        try {
            release.await(5, TimeUnit.SECONDS);
        } catch (InterruptedException e) {
            throw new IllegalStateException(e);
        }
        return "please leave a message";
    });

    @AfterEach
    void tearDown() throws Exception {
        await(vertx.close());
    }

    @Test
    void isBusyWhenTenChecksWaitAndSkipsUnwantedOnesWithoutRecognizing() throws Exception {
        Future<String> first = checker.check(new short[0], () -> true);
        assertTrue(running.await(5, TimeUnit.SECONDS));

        List<Future<String>> waiting = new ArrayList<>();
        for (int i = 0; i < SpeechChecker.MAX_WAITING; i++) {
            assertFalse(checker.busy());
            waiting.add(checker.check(new short[0], () -> false)); // stream ended while waiting
        }
        assertTrue(checker.busy());

        release.countDown();
        assertEquals("strong phrase", await(first));
        for (Future<String> f : waiting) {
            assertNull(await(f));
        }
        assertFalse(checker.busy());
        assertEquals(1, calls.get());
    }

    @Test
    void aRecognizerThatThrowsDoesNotBlockLaterChecks() throws Exception {
        SpeechChecker failing = new SpeechChecker(vertx.createSharedWorkerExecutor("speech-fail", 1), audio -> {
            if (audio.length == 0) {
                throw new IllegalStateException("boom");
            }
            return "please leave a message";
        });
        for (int i = 0; i <= SpeechChecker.MAX_WAITING; i++) {
            Future<String> check = failing.check(new short[0], () -> true);
            assertThrows(ExecutionException.class, () -> await(check));
        }
        assertFalse(failing.busy());
        assertEquals("strong phrase", await(failing.check(new short[1], () -> true)));
    }

    private static <T> T await(Future<T> f) throws Exception {
        return f.toCompletionStage().toCompletableFuture().get(5, TimeUnit.SECONDS);
    }
}
