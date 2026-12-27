#!/usr/bin/env python3
"""Says how long a phone heard sound and which tone was strongest: python3 heard.py recordings/1004-heard.wav"""
import math, struct, sys, wave

for path in sys.argv[1:]:
    with wave.open(path) as w:
        rate, ch = w.getframerate(), w.getnchannels()
        raw = w.readframes(w.getnframes())
    s = struct.unpack(f"<{len(raw) // 2}h", raw)[::ch]
    win = rate // 5
    loud = sum(max(map(abs, s[i:i + win]), default=0) > 300 for i in range(0, len(s), win)) / 5
    def power(hz, part):
        k = 2 * math.cos(2 * math.pi * hz / rate); a = b = 0.0
        for x in part:
            a, b = x + k * a - b, a
        return a * a + b * b - k * a * b
    mid = s[len(s) // 2:len(s) // 2 + rate]
    best = max(range(200, 1300, 50), key=lambda hz: power(hz, mid)) if mid else 0
    print(f"{path}: {len(s) / rate:.1f}s long, {loud:.1f}s with sound, strongest tone about {best} Hz")
