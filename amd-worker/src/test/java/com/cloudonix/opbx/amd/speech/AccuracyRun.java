package com.cloudonix.opbx.amd.speech;

import com.cloudonix.opbx.amd.audio.AudioDecoder;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Arrays;
import java.util.List;

/**
 * Offline accuracy tool: runs 8 kHz mu-law clips (*.ul) through the worker's decode, upsample, recognizer
 * and phrase rules in 20 ms chunks. Prints counts only, never text.
 *
 * Args: model dir, then clip dirs. Env PART="i/n" runs every n-th clip starting at i.
 */
public class AccuracyRun {
    public static void main(String[] args) throws Exception {
        String[] part = System.getenv().getOrDefault("PART", "0/1").split("/");
        int first = Integer.parseInt(part[0]);
        int step = Integer.parseInt(part[1]);
        try (VoskTranscriber transcriber = new VoskTranscriber(args[0])) {
            for (String dir : Arrays.copyOfRange(args, 1, args.length)) {
                List<Path> clips;
                try (var files = Files.list(Path.of(dir))) {
                    clips = files.filter(p -> p.toString().endsWith(".ul")).sorted().toList();
                }
                int total = 0;
                int[] at = new int[3];
                long nanos = System.nanoTime();
                for (int i = first; i < clips.size(); i += step) {
                    total++;
                    int seconds = detectedAt(transcriber, Files.readAllBytes(clips.get(i)));
                    if (seconds > 0) {
                        at[seconds / 5 - 1]++;
                    }
                }
                System.out.printf("RESULT %s total=%d at5=%d at10=%d at15=%d seconds=%.1f%n", Path.of(dir).getFileName(),
                    total, at[0], at[1], at[2], (System.nanoTime() - nanos) / 1e9);
            }
        }
    }

    /** The check (5, 10 or 15 s) that found a voicemail, or 0. */
    private static int detectedAt(VoskTranscriber transcriber, byte[] mulaw) {
        SpeechAudio audio = new SpeechAudio();
        for (int from = 0; from < mulaw.length; from += 160) {
            byte[] chunk = Arrays.copyOfRange(mulaw, from, Math.min(from + 160, mulaw.length));
            short[] due = audio.append(AudioDecoder.pcm16ToDouble(AudioDecoder.decodeMulawToPcm16(chunk)));
            if (due != null) {
                audio.submitted(due);
                if (VoicemailPhrases.match(transcriber.apply(due)) != null) {
                    return due.length / 16000;
                }
            }
        }
        return 0;
    }
}
