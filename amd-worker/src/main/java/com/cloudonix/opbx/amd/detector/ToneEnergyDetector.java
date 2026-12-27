package com.cloudonix.opbx.amd.detector;

import java.util.Arrays;

import com.cloudonix.opbx.amd.audio.AudioMath;
import com.cloudonix.opbx.amd.feature.EnergyAnalyzer;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

/**
 * Energy-based tone detector for voicemail beep detection.
 *
 * Detection strategy:
 * 1. Divide audio into 20ms windows
 * 2. Find the strongest frequency of each window; the window is tone-like when that peak
 *    is between 300 and 2000 Hz and holds most of the energy
 * 3. Look for a contiguous 400ms run (20 windows) where:
 *    - All windows are above the silence threshold and at least 18 are tone-like
 *    - The RMS amplitude has low coefficient-of-variation (CV ≤ 0.22),
 *      indicating a stable-amplitude tone (not speech)
 *    - The later half of the run keeps at least 90% of the earlier half's median level:
 *      a beep holds, a fading music note does not
 * 4. The tone's onset (walking back over tone-like windows and dips up to 100ms) must be more than
 *    100ms inside the analyzed audio and at ≥ minBeepStartMs (AMD_MIN_BEEP_START_MS, default 2s):
 *    a beep follows a greeting, while a tone already running when the audio began
 *    (in-band ringback/early media at answer) is not a beep
 *
 * This detector is stateless and thread-safe — a single instance can be
 * reused across all streams.
 */
public class ToneEnergyDetector implements Detector {
    private static final Logger logger = LoggerFactory.getLogger(ToneEnergyDetector.class);

    private static final int WINDOW_MS = 20;
    private static final int LOW_FREQ = 300;
    private static final int HIGH_FREQ = 2000;
    private static final int RUN_WINDOWS = 20; // 400ms
    private static final int MIN_TONAL_WINDOWS = 18; // the edges of a short beep may be impure
    private static final int MAX_DIP_WINDOWS = 5; // 100ms
    private static final double SILENCE_THR = 0.0005;
    private static final double MAX_CV = 0.22;
    private static final double MIN_RATIO = 10.0;
    private static final double MIN_LEVEL_KEPT = 0.9; // later half of the run against the earlier half
    private final int minBeepStartMs;

    public ToneEnergyDetector(int minBeepStartMs) {
        this.minBeepStartMs = minBeepStartMs;
    }

    @Override
    public String name() {
        return "tone_energy";
    }

    @Override
    public DetectionResult process(AudioSegment segment) {
        int sampleRate = segment.sampleRate;
        int windowSamples = (int) Math.floor((WINDOW_MS / 1000.0) * sampleRate);
        int numWindows = segment.pcmData.length / windowSamples;
        if (numWindows < RUN_WINDOWS) {
            return null;
        }

        double[] energies = new double[numWindows];
        double[] rmsVals = new double[numWindows];
        double[] freqs = new double[numWindows];
        boolean[] tonal = new boolean[numWindows];
        for (int i = 0; i < numWindows; i++) {
            double[] window = new double[windowSamples];
            System.arraycopy(segment.pcmData, i * windowSamples, window, 0, windowSamples);
            EnergyAnalyzer.Peak peak = EnergyAnalyzer.strongestPeak(window, sampleRate);
            energies[i] = peak.energy();
            freqs[i] = peak.frequency();
            rmsVals[i] = AudioMath.rms(window);
            tonal[i] = peak.energy() > SILENCE_THR && peak.ratio() >= MIN_RATIO
                && peak.frequency() >= LOW_FREQ && peak.frequency() <= HIGH_FREQ;
        }

        for (int start = 0; start <= numWindows - RUN_WINDOWS; start++) {
            int end = start + RUN_WINDOWS;

            boolean allAboveSilence = true;
            int tonalWindows = 0;
            double meanRms = 0;
            double meanSq = 0;
            double meanFreq = 0;
            for (int i = start; i < end; i++) {
                allAboveSilence &= energies[i] > SILENCE_THR;
                tonalWindows += tonal[i] ? 1 : 0;
                meanRms += rmsVals[i];
                meanSq += rmsVals[i] * rmsVals[i];
                meanFreq += freqs[i];
            }
            if (!allAboveSilence || tonalWindows < MIN_TONAL_WINDOWS) {
                continue;
            }
            meanRms /= RUN_WINDOWS;
            meanFreq /= RUN_WINDOWS;
            // Never below zero: identical windows can round to a tiny negative, and sqrt would give NaN.
            double variance = Math.max(0, (meanSq / RUN_WINDOWS) - (meanRms * meanRms));
            double cv = (meanRms > 0) ? Math.sqrt(variance) / meanRms : 999;

            // Short dips do not end a tone: one that was already playing must not look like a new beep.
            // So the onset needs more than a dip's length of audio before it, to show no tone is there.
            int onset = start;
            for (int i = start - 1; i >= 0 && onset - i <= MAX_DIP_WINDOWS + 1; i--) {
                if (tonal[i]) {
                    onset = i;
                }
            }
            double beepStartMs = segment.startTimestampMs + (onset * WINDOW_MS);
            double beepEndMs = segment.startTimestampMs + (end * WINDOW_MS);

            // A beep holds its level, a struck or plucked note fades. Medians ignore the part-filled edge windows.
            int middle = start + RUN_WINDOWS / 2;
            double levelKept = median(rmsVals, middle, end) / median(rmsVals, start, middle);

            if (cv <= MAX_CV && levelKept >= MIN_LEVEL_KEPT && onset > MAX_DIP_WINDOWS && beepStartMs >= minBeepStartMs) {
                logger.info("ToneEnergy detected beep start_ms={} end_ms={} cv={} freq={}Hz",
                    (int) beepStartMs, (int) beepEndMs, String.format("%.3f", cv), (int) meanFreq);
                return new DetectionResult(
                    name(),
                    ResultType.VOICEMAIL,
                    0.90,
                    String.format("Tone detected at %.0fHz for %.0fms (cv=%.3f)", meanFreq, beepEndMs - beepStartMs, cv),
                    (long) beepEndMs
                );
            }
        }

        return null;
    }

    private static double median(double[] values, int from, int to) {
        double[] sorted = Arrays.copyOfRange(values, from, to);
        Arrays.sort(sorted);
        return sorted[sorted.length / 2];
    }

    @Override
    public void reset() {
        // stateless — no per-segment state to reset
    }
}
