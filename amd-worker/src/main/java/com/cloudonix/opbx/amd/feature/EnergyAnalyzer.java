package com.cloudonix.opbx.amd.feature;

import org.jtransforms.fft.DoubleFFT_1D;

public class EnergyAnalyzer {
    /** Strongest frequency of a window, the energy around it, and that energy over all the rest. */
    public record Peak(double frequency, double energy, double ratio) {}

    /** Holds the main lobe of a pure tone in a Hann-windowed 20 ms window. */
    private static final double PEAK_HALF_WIDTH_HZ = 125;

    public static Peak strongestPeak(double[] pcmData, int sampleRate) {
        int n = (int) Math.pow(2, Math.ceil(Math.log(pcmData.length) / Math.log(2)));
        double[] padded = new double[n];
        for (int i = 0; i < pcmData.length; i++) {
            // Hann window: without it a short tone leaks across the whole spectrum.
            padded[i] = pcmData[i] * (0.5 - 0.5 * Math.cos(2 * Math.PI * i / (pcmData.length - 1)));
        }
        new DoubleFFT_1D(n).realForward(padded);

        double[] energies = new double[n / 2];
        double total = 0;
        int peak = 1;
        for (int i = 1; i < energies.length; i++) { // skip DC
            energies[i] = padded[2 * i] * padded[2 * i] + padded[2 * i + 1] * padded[2 * i + 1];
            total += energies[i];
            if (energies[i] > energies[peak]) {
                peak = i;
            }
        }

        double binSize = (double) sampleRate / n;
        int halfWidth = (int) Math.round(PEAK_HALF_WIDTH_HZ / binSize);
        double near = 0;
        for (int i = Math.max(1, peak - halfWidth); i <= Math.min(energies.length - 1, peak + halfWidth); i++) {
            near += energies[i];
        }
        double other = total - near;
        return new Peak(peak * binSize, near, other > 0 ? near / other : near);
    }
}
