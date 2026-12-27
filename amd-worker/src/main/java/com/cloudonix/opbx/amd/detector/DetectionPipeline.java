package com.cloudonix.opbx.amd.detector;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.function.Consumer;

/** The beep detectors run on VAD segments. */
public class DetectionPipeline {
    private static final Logger logger = LoggerFactory.getLogger(DetectionPipeline.class);

    private final List<Detector> detectors = new ArrayList<>();
    /** Shared with the stream's timeout and stop: whoever CASes it first owns the final callback. */
    private final AtomicBoolean resolved;
    private final int timeoutMs;
    private final Consumer<DetectionResult> onResult;

    public DetectionPipeline(int timeoutMs, List<String> detectorNames, int minBeepStartMs,
                             AtomicBoolean resolved, Consumer<DetectionResult> onResult) {
        this.timeoutMs = timeoutMs;
        this.resolved = resolved;
        this.onResult = onResult;
        if (detectorNames.contains("tone_energy")) {
            detectors.add(new ToneEnergyDetector(minBeepStartMs));
        }
    }

    public int getTimeoutMs() {
        return timeoutMs;
    }

    public void processSegment(Detector.AudioSegment segment) {
        for (Detector detector : detectors) {
            if (resolved.get()) {
                return;
            }
            logger.debug("Running detector detector={} segment_duration_ms={} start_ms={}",
                detector.name(), (int) segment.durationMs, (int) segment.startTimestampMs);
            DetectionResult result = detector.process(segment);
            if (result != null && result.result != ResultType.UNKNOWN) {
                logger.info("Detector positive detector={} result={} reason=\"{}\"",
                    detector.name(), result.result, result.reason);
                resolveWithResult(result);
            } else {
                logger.debug("Detector negative detector={}", detector.name());
            }
        }
    }

    public boolean resolveWithResult(DetectionResult result) {
        if (resolved.compareAndSet(false, true)) {
            onResult.accept(result);
            return true;
        }
        return false;
    }
}
