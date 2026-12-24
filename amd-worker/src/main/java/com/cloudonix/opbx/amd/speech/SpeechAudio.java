package com.cloudonix.opbx.amd.speech;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

/**
 * One stream's audio for speech checks: the first 15 s as 16-bit 16 kHz samples, and when to check them
 * (at 5, 10 and 15 s). Confined to the stream's event loop.
 *
 * It upsamples from 8 kHz itself: the linear resampler the beep detector uses leaves mirror images above
 * 4 kHz that cost the recognizer about one voicemail in six.
 */
public final class SpeechAudio {
    private static final int[] CHECK_AT = {80_000, 160_000, 240_000};
    /** 0.5 s */
    private static final int PIECE = 8000;
    private static final double QUIET_RMS = 0.006;
    /** Weights of the 20 input samples around the midpoint of the middle two (Kaiser-windowed sinc). */
    private static final double[] MIDPOINT = midpointWeights();

    private short[] samples = new short[CHECK_AT[CHECK_AT.length - 1]];
    private int length;
    /** The newest input samples, oldest first. */
    private final double[] history = new double[MIDPOINT.length];
    /** Input samples still needed before the first output: without this the output would lag the input. */
    private int lead = MIDPOINT.length / 2;
    private int next;
    /** End of the audio the last submitted check covered. */
    private int checkedUpTo;

    /**
     * Appends 8 kHz decoder output (-1..1). Returns a copy of all audio so far (16 kHz) when a check is
     * due, else null. The 10 s and 15 s checks are not due when nothing but quiet arrived since the last one.
     */
    public short[] append(double[] pcm8k) {
        if (samples == null) {
            return null;
        }
        int middle = history.length / 2 - 1;
        for (int i = 0; i < pcm8k.length && length < samples.length; i++) {
            System.arraycopy(history, 1, history, 0, history.length - 1);
            history[history.length - 1] = pcm8k[i];
            if (lead > 0) {
                lead--;
                continue;
            }
            double between = 0;
            for (int k = 0; k < history.length; k++) {
                between += MIDPOINT[k] * history[k];
            }
            samples[length++] = toSample(history[middle]);
            samples[length++] = toSample(between);
        }
        short[] due = null;
        while (due == null && next < CHECK_AT.length && length >= CHECK_AT[next]) {
            int at = CHECK_AT[next];
            if (next == 0 || hasSpeech(samples, checkedUpTo, at)) {
                due = Arrays.copyOf(samples, at);
            }
            next++;
        }
        if (next == CHECK_AT.length) {
            samples = null;
        }
        return due;
    }

    /**
     * AudioDecoder yields 14-bit G.711 values (a quarter of 16-bit); x4 is the standard 16-bit decode that
     * the recognizer and the quiet threshold expect.
     */
    private static short toSample(double v) {
        return (short) Math.max(-32768, Math.min(32767, Math.round(v * 4 * 32768)));
    }

    private static double[] midpointWeights() {
        double[] weights = new double[20];
        double sum = 0;
        for (int k = 0; k < weights.length; k++) {
            double distance = k - 9.5;
            double edge = distance / 10;
            weights[k] = Math.sin(Math.PI * distance) / (Math.PI * distance) * besselI0(5 * Math.sqrt(1 - edge * edge));
            sum += weights[k];
        }
        for (int k = 0; k < weights.length; k++) {
            weights[k] /= sum;
        }
        return weights;
    }

    /** Zeroth-order modified Bessel function, for the Kaiser window. */
    private static double besselI0(double x) {
        double term = 1;
        double sum = 1;
        for (int n = 1; n < 25; n++) {
            term *= (x / 2 / n) * (x / 2 / n);
            sum += term;
        }
        return sum;
    }

    /** The window append returned went to the recognizer (not shed). */
    public void submitted(short[] window) {
        checkedUpTo = window.length;
    }

    /** The pieces worth feeding the recognizer: a quiet piece only directly after a non-quiet one. */
    static List<short[]> piecesToFeed(short[] audio) {
        List<short[]> pieces = new ArrayList<>();
        boolean previousQuiet = true;
        for (int from = 0; from < audio.length; from += PIECE) {
            int to = Math.min(from + PIECE, audio.length);
            boolean quiet = quiet(audio, from, to);
            if (!quiet || !previousQuiet) {
                pieces.add(Arrays.copyOfRange(audio, from, to));
            }
            previousQuiet = quiet;
        }
        return pieces;
    }

    private static boolean hasSpeech(short[] audio, int from, int to) {
        for (int start = from; start < to; start += PIECE) {
            if (!quiet(audio, start, Math.min(start + PIECE, to))) {
                return true;
            }
        }
        return false;
    }

    private static boolean quiet(short[] audio, int from, int to) {
        double sum = 0;
        for (int i = from; i < to; i++) {
            double v = audio[i] / 32768.0;
            sum += v * v;
        }
        return Math.sqrt(sum / (to - from)) <= QUIET_RMS;
    }
}
