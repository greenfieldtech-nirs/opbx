package com.cloudonix.opbx.amd.speech;

import io.vertx.core.Future;
import io.vertx.core.WorkerExecutor;

import java.util.concurrent.atomic.AtomicInteger;
import java.util.function.BooleanSupplier;
import java.util.function.Function;

/** Queues speech checks in front of the one recognizer, on a worker executor of size 1. */
public final class SpeechChecker {
    static final int MAX_WAITING = 10;

    private final WorkerExecutor executor;
    private final Function<short[], String> transcriber;
    private final AtomicInteger waiting = new AtomicInteger();
    private volatile boolean closed;

    /** @param executor must have exactly one thread: the recognizer is not thread-safe */
    public SpeechChecker(WorkerExecutor executor, Function<short[], String> transcriber) {
        this.executor = executor;
        this.transcriber = transcriber;
    }

    /** True when so many checks are waiting that the next one should be skipped. */
    public boolean busy() {
        return waiting.get() >= MAX_WAITING;
    }

    /**
     * Completes with what made the audio a voicemail, or null. {@code wanted} is read on the worker
     * thread when the check's turn comes; false skips it.
     */
    public Future<String> check(short[] audio, BooleanSupplier wanted) {
        waiting.incrementAndGet();
        return executor.executeBlocking(() -> {
            waiting.decrementAndGet();
            if (closed || !wanted.getAsBoolean()) {
                return null;
            }
            return VoicemailPhrases.match(transcriber.apply(audio));
        }, false);
    }

    public Future<Void> close() {
        closed = true;
        return executor.<Void>executeBlocking(() -> {
            if (transcriber instanceof AutoCloseable c) {
                c.close();
            }
            return null;
        }, false).eventually(executor::close);
    }
}
