package com.cloudonix.opbx.amd.detector;

import javax.sound.sampled.AudioInputStream;
import javax.sound.sampled.AudioSystem;
import java.io.File;
import java.util.Arrays;

/** Runs the production tone detector over every dumped WAV file (16 kHz mono), as the rolling buffer does. */
public class OfflineToneTest {
    public static void main(String[] args) throws Exception {
        File dumpDir = new File("../volumes/amd-dumps");
        File[] files = dumpDir.listFiles((dir, name) -> name.endsWith(".wav"));
        if (files == null || files.length == 0) {
            System.out.println("No WAV files found in " + dumpDir.getAbsolutePath());
            return;
        }
        Arrays.sort(files);
        ToneEnergyDetector detector = new ToneEnergyDetector(2000);
        int beeps = 0;
        for (File file : files) {
            double[] pcm;
            try (AudioInputStream audio = AudioSystem.getAudioInputStream(file)) {
                byte[] raw = audio.readAllBytes();
                pcm = new double[raw.length / 2];
                for (int i = 0; i < pcm.length; i++) {
                    pcm[i] = (short) ((raw[i * 2 + 1] << 8) | (raw[i * 2] & 0xFF)) / 32768.0;
                }
            }
            String found = "none";
            for (int end = 32000; end <= pcm.length; end += 8000) {
                DetectionResult result = detector.process(new Detector.AudioSegment(
                    Arrays.copyOfRange(pcm, end - 24000, end), 16000, 1500, (end - 24000) / 16.0));
                if (result != null) {
                    found = end / 16 + "ms " + result.reason;
                    beeps++;
                    break;
                }
            }
            System.out.println(file.getName() + " -> " + found);
        }
        System.out.println("Files with a beep: " + beeps + "/" + files.length);
    }
}
