package com.cloudonix.opbx.amd.detector;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotNull;
import static org.junit.jupiter.api.Assertions.assertNull;

import java.util.ArrayList;
import java.util.List;
import java.util.function.DoubleUnaryOperator;

import com.cloudonix.opbx.amd.audio.AudioDecoder;
import com.cloudonix.opbx.amd.audio.AudioResampler;
import org.junit.jupiter.api.Test;

class ToneEnergyDetectorTest {
    private final ToneEnergyDetector detector = new ToneEnergyDetector(2000);

    @Test
    void aBeepOfAnyUsualFrequencyAndLevelIsDetected() {
        List<String> missed = new ArrayList<>();
        List<Integer> frequencies = new ArrayList<>(List.of(975, 990));
        for (int f = 350; f <= 2000; f += 50) {
            frequencies.add(f);
        }
        for (int f : frequencies) {
            for (int level : new int[]{8000, 800}) {
                for (double phase : new double[]{0, 1.3, 2.9}) {
                    // 1.5 s rolling buffer from 2.0 s: 0.5 s silence, 0.8 s beep, 0.2 s silence
                    double[] audio = asTheWorkerHearsIt(1500,
                        t -> t < 0.5 || t >= 1.3 ? 0 : level * Math.sin(2 * Math.PI * f * t + phase));
                    if (detect(audio) == null) {
                        missed.add(f + "Hz level=" + level + " phase=" + phase);
                    }
                }
            }
        }
        assertEquals(List.of(), missed);
    }

    @Test
    void aToneAlreadyPlayingWithShortDipsIsNotABeep() {
        // Seen on real dumps: a network tone from the start of the stream, dropping out for 20 to 40 ms.
        double[] audio = asTheWorkerHearsIt(1500,
            t -> t >= 0.2 && t < 0.24 ? 0 : 8000 * Math.sin(2 * Math.PI * 480 * t));
        assertNull(detect(audio));
    }

    @Test
    void aToneWhoseDipOpensTheAnalyzedAudioIsNotABeep() {
        // The scan starts inside a dip, so nothing before the onset shows the tone was already playing.
        double[] audio = asTheWorkerHearsIt(1500,
            t -> t < 0.04 ? 0 : 8000 * Math.sin(2 * Math.PI * 480 * t));
        assertNull(detect(audio));
    }

    @Test
    void aMusicNoteThatFadesAwayIsNotABeep() {
        // Seen on a real IVR: a plucked note after a fainter one, losing over a third of its level in 400 ms.
        double[] audio = asTheWorkerHearsIt(1500, t -> {
            if (t < 0.3) {
                return 0;
            }
            double level = t < 0.7 ? 4000 * Math.pow(0.63, (t - 0.3) / 0.4) : 8000 * Math.pow(0.63, (t - 0.7) / 0.4);
            return level * Math.sin(2 * Math.PI * (t < 0.7 ? 521 : 621) * t);
        });
        assertNull(detect(audio));
    }

    @Test
    void aBeepOverAHumIsDetected() {
        // Needs the Hann window: without it the beep's own leakage plus the hum fails the purity ratio.
        double[] audio = asTheWorkerHearsIt(1500, t -> 2000 * Math.sin(2 * Math.PI * 200 * t)
            + (t < 0.5 || t >= 1.3 ? 0 : 8000 * Math.sin(2 * Math.PI * 975 * t)));
        assertNotNull(detect(audio));
    }

    private DetectionResult detect(double[] audio) {
        return detector.process(new Detector.AudioSegment(audio, 16000, audio.length / 16.0, 2000));
    }

    /** 8 kHz mu-law in 20 ms chunks, each decoded and resampled as StreamHandler does. */
    private static double[] asTheWorkerHearsIt(int ms, DoubleUnaryOperator wave) {
        double[] out = new double[16 * ms];
        for (int chunk = 0; chunk < ms / 20; chunk++) {
            byte[] mulaw = new byte[160];
            for (int i = 0; i < 160; i++) {
                mulaw[i] = mulaw((int) wave.applyAsDouble((chunk * 160 + i) / 8000.0));
            }
            double[] pcm = AudioDecoder.pcm16ToDouble(AudioDecoder.decodeMulawToPcm16(mulaw));
            System.arraycopy(AudioResampler.resampleLinear(pcm, 8000, 16000), 0, out, chunk * 320, 320);
        }
        return out;
    }

    private static byte mulaw(int sample) {
        int sign = sample < 0 ? 0x80 : 0;
        int s = Math.min(Math.abs(sample), 32635) + 0x84;
        int exponent = 7;
        for (int mask = 0x4000; (s & mask) == 0 && exponent > 0; exponent--, mask >>= 1) {
        }
        return (byte) ~(sign | (exponent << 4) | ((s >> (exponent + 3)) & 0x0F));
    }
}
