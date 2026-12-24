package com.cloudonix.opbx.amd.speech;

import java.util.Arrays;
import java.util.List;
import java.util.regex.Pattern;

/**
 * English voicemail phrase rules: one strong phrase, or two different weak ones, is a voicemail;
 * a live question vetoes. The text is caller speech: never log or send it.
 */
public final class VoicemailPhrases {
    private static final List<Pattern> STRONG = compile(
        "\\b(?:leave|drop|send) (?:\\w+ ){0,5}(?:messages?|name|number|details|voice ?mail|text)\\b",
        "\\b(?:after|at|for|hear|following) (?:the )?(?:\\w+ )?(?:tone|beep|bleep|signal)\\b",
        "\\brecord (?:\\w+ ){0,2}message",
        "\\bvoice ?mail(?: ?box)?\\b|\\bmail ?box\\b|\\bvoice messaging\\b|\\banswer ?phone\\b|\\banswering (?:machine|service)\\b|\\btalk to the machine\\b",
        "\\b(?:can't|cannot|can not|unable to|couldn't|not able to) (?:come to|get to|take|answer|pick up)\\b",
        "\\b(?:no one|nobody|no-one) (?:is|can|here)\\b",
        "\\bnumber you(?: have|'ve)? (?:dialed|called|reached|are)",
        "\\b(?:person|customer|party|subscriber) you(?:'re| are|'ve| have)? (?:calling|trying|called|dialed)",
        "\\bcannot be reached\\b|\\bcan't be reached\\b",
        "\\byou know (?:the drill|what to do)\\b",
        "\\byou(?:'ve)? just missed (?:me|us)\\b");
    private static final List<Pattern> WEAK = compile(
        "\\byou(?:'ve| have)? reached\\b|\\bgot through to\\b|\\bthrough to\\b",
        "\\b(?:not|un) ?available\\b",
        "\\b(?:return your call|call you (?:right )?back|get back to you|ring you back|be in touch|call you when)\\b",
        "\\bmissed (?:you|your call)\\b",
        "\\b(?:is|are|we're|now|currently) closed\\b|\\boutside (?:of )?(?:business|office|our) hours\\b|\\bafter hours\\b|\\b(?:business|office|opening) hours\\b",
        "\\b(?:try|call) (?:\\w+ ){0,3}(?:again )?later\\b",
        "\\b(?:not here|away from|on the other line|out of the office|on (?:vacation|holiday|annual leave)|not (?:at home|in right now|around))\\b",
        "\\bthank(?:s| you) for (?:calling|ringing)\\b",
        "\\bis on the phone\\b|\\bas soon as (?:i|we|possible)\\b");
    private static final List<Pattern> VETO = compile(
        "\\b(?:want|like|wish|care|need) (?:me )?to (?:leave|call|take|send)",
        "\\b(?:can|could|may|shall|should) i (?:take|help|ask|get|tell|have|put)",
        "\\bwho(?:'s| is|'m| am i)? (?:this|calling|speaking|it)\\b",
        "\\bhow (?:can|may) (?:i|we) (?:help|direct)",
        "\\bdo you want\\b|\\bwould you like\\b|\\bdid you\\b");

    private VoicemailPhrases() {
    }

    /** What made {@code text} a voicemail, safe to log, or null when it is not one. */
    public static String match(String text) {
        if (any(VETO, text)) {
            return null;
        }
        if (any(STRONG, text)) {
            return "strong phrase";
        }
        return WEAK.stream().filter(p -> p.matcher(text).find()).count() >= 2 ? "two weak phrases" : null;
    }

    private static boolean any(List<Pattern> patterns, String text) {
        return patterns.stream().anyMatch(p -> p.matcher(text).find());
    }

    private static List<Pattern> compile(String... regexes) {
        return Arrays.stream(regexes).map(Pattern::compile).toList();
    }
}
