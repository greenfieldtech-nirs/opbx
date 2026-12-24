package com.cloudonix.opbx.amd.speech;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotNull;
import static org.junit.jupiter.api.Assertions.assertNull;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

class SpeechAudioTest {
    private static final double LOUD = 0.01; // low enough that the upsampler's 10-sample overlap stays quiet
    private static final double QUIET = 0.0;

    private final SpeechAudio audio = new SpeechAudio();
    private final List<Integer> checks = new ArrayList<>();

    /** The first 10 input samples only prime the upsampler; after them 8000 inputs are exactly one second. */
    @BeforeEach
    void prime() {
        audio.append(new double[10]);
    }

    /** Appends 20 ms chunks, as the stream does, submitting every due check unless shed. */
    private void feed(double level, int seconds, boolean shed) {
        double[] chunk = new double[160];
        Arrays.fill(chunk, level);
        for (int i = 0; i < seconds * 50; i++) {
            short[] due = audio.append(chunk);
            if (due != null) {
                checks.add(due.length / 16000);
                if (!shed) {
                    audio.submitted(due);
                }
            }
        }
    }

    @Test
    void checksAt5And10And15SecondsOfSpeechThenStops() {
        feed(LOUD, 20, false);
        assertEquals(List.of(5, 10, 15), checks);
    }

    @Test
    void theFirstCheckRunsEvenOnSilenceLaterOnesNeedNewSpeech() {
        feed(QUIET, 20, false);
        assertEquals(List.of(5), checks);
    }

    @Test
    void the15sCheckCountsSpeechSinceTheLastCheckThatRan() {
        feed(LOUD, 5, false);
        feed(QUIET, 5, false); // 10 s skipped
        feed(LOUD, 5, false);
        assertEquals(List.of(5, 15), checks);
    }

    @Test
    void aShedCheckDoesNotCountAsChecked() {
        feed(LOUD, 5, true);
        feed(QUIET, 5, false);
        assertEquals(List.of(5, 10), checks);
    }

    @Test
    void storesStandard16BitSamples() {
        double[] chunk = new double[40_000];
        Arrays.fill(chunk, 8031 / 32768.0); // AudioDecoder's full scale
        short[] due = audio.append(chunk);
        assertNotNull(due);
        assertEquals(32124, due[100]); // G.711 full scale
        assertEquals(32124, due[101]); // and so is a sample between two of them
        assertNull(audio.append(new double[320]));
    }

    @Test
    void upsamplingKeepsAToneAndAddsNoMirrorImage() {
        double[] pcm = new double[40_010];
        for (int i = 0; i < pcm.length; i++) {
            pcm[i] = 0.05 * Math.sin(2 * Math.PI * 3000 * i / 8000.0);
        }
        short[] due = new SpeechAudio().append(pcm); // unprimed: its input starts with the tone
        // Compare with the same tone sampled at 16 kHz: no lag.
        for (int i = 100; i < 1000; i++) {
            double expected = 0.05 * 4 * 32768 * Math.sin(2 * Math.PI * 3000 * i / 16000.0);
            assertEquals(expected, due[i], 100, "sample " + i);
        }
    }

    @Test
    void aQuietPieceIsFedOnlyDirectlyAfterANonQuietOne() {
        short[] samples = new short[6 * 8000];
        Arrays.fill(samples, 8000, 16000, (short) 1000); // loud
        Arrays.fill(samples, 32000, 40000, (short) 1000); // loud
        samples[8000] = 1001;
        samples[32000] = 1002;
        // quiet, loud, quiet, quiet, loud, quiet -> fed: loud, the quiet after it, loud, the quiet after it
        List<short[]> pieces = SpeechAudio.piecesToFeed(samples);
        assertEquals(List.of(1001, 0, 1002, 0), pieces.stream().map(p -> (int) p[0]).toList());
    }
}
