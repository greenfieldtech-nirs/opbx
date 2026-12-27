package com.cloudonix.opbx.amd.speech;

import io.vertx.core.json.JsonObject;
import org.vosk.LibVosk;
import org.vosk.LogLevel;
import org.vosk.Model;
import org.vosk.Recognizer;

import java.io.IOException;
import java.util.function.Function;

/**
 * The process's one Vosk model and recognizer, reused for every check (creating them is what costs CPU
 * and memory). Not thread-safe: SpeechChecker runs it on its single worker thread.
 */
public final class VoskTranscriber implements Function<short[], String>, AutoCloseable {
    private final Model model;
    private final Recognizer recognizer;

    public VoskTranscriber(String modelDir) throws IOException {
        LibVosk.setLogLevel(LogLevel.WARNINGS);
        model = new Model(modelDir);
        recognizer = new Recognizer(model, 16000f);
    }

    @Override
    public String apply(short[] audio) {
        recognizer.reset();
        StringBuilder text = new StringBuilder();
        for (short[] piece : SpeechAudio.piecesToFeed(audio)) {
            if (recognizer.acceptWaveForm(piece, piece.length)) {
                append(text, recognizer.getResult());
            }
        }
        append(text, recognizer.getFinalResult());
        return text.toString().trim();
    }

    private static void append(StringBuilder text, String resultJson) {
        String part = new JsonObject(resultJson).getString("text", "");
        if (!part.isEmpty()) {
            text.append(part).append(' ');
        }
    }

    @Override
    public void close() {
        recognizer.close();
        model.close();
    }
}
