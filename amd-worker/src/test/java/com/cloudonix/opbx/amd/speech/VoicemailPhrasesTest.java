package com.cloudonix.opbx.amd.speech;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;

import org.junit.jupiter.api.Test;

class VoicemailPhrasesTest {
    @Test
    void oneStrongPhraseIsAVoicemail() {
        assertEquals("strong phrase", VoicemailPhrases.match("hi this is dana please leave your name and a short message"));
        assertEquals("strong phrase", VoicemailPhrases.match("speak after the tone"));
        assertEquals("strong phrase", VoicemailPhrases.match("sorry i can't come to the phone"));
        assertEquals("strong phrase", VoicemailPhrases.match("the subscriber you have called is busy"));
    }

    @Test
    void twoDifferentWeakPhrasesAreAVoicemailOneIsNot() {
        assertEquals("two weak phrases", VoicemailPhrases.match("you've reached the garage we are closed"));
        assertNull(VoicemailPhrases.match("you've reached the garage"));
        assertNull(VoicemailPhrases.match("we are closed now closed for the day"));
    }

    @Test
    void aLiveQuestionVetoes() {
        assertNull(VoicemailPhrases.match("do you want to leave a message"));
        assertNull(VoicemailPhrases.match("she is not available can i take your number and have her ring you back"));
        assertNull(VoicemailPhrases.match("thank you for calling how can i help"));
    }

    @Test
    void ordinaryGreetingsAreNot() {
        assertNull(VoicemailPhrases.match("hello"));
        assertNull(VoicemailPhrases.match("good morning this is sam speaking"));
        assertNull(VoicemailPhrases.match(""));
    }
}
