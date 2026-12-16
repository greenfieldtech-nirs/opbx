#!/usr/bin/env python3
"""Place a click-to-call call on the local OPBX, follow it to its end, and report what the test phones heard.

Usage: python3 docker/sip-phones/call.py ORIGIN DESTINATION     (the API key is read from .env.click-to-call)
"""
import json, pathlib, subprocess, sys, time, urllib.error, urllib.request

HERE = pathlib.Path(__file__).resolve().parent
URL = "http://localhost/api/v1/call-originations"
KEY = next(line.split("=", 1)[1].strip().strip("'\"")
           for line in (HERE.parents[1] / ".env.click-to-call").read_text().splitlines() if line.startswith("OPBX_KEY="))


def api(url, body=None):
    request = urllib.request.Request(url, json.dumps(body).encode() if body else None, {
        "Authorization": f"Bearer {KEY}", "Accept": "application/json", "Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=15) as response:
            reply = json.load(response)
    except urllib.error.HTTPError as error:
        sys.exit(f"HTTP {error.code}: {error.read().decode()[:500]}")
    return reply.get("data", reply)


if len(sys.argv) != 3:
    sys.exit(__doc__)
started = time.time()
call = api(URL, {"origin": sys.argv[1], "destination": sys.argv[2]})
print("call", call["id"])
seen = None
while time.time() - started < 180:
    if call["status"] != seen:
        seen = call["status"]
        print(f"{time.time() - started:5.0f}s  {seen}  {call['outcome'] or ''}", flush=True)
    if call["ended_at"]:
        break
    time.sleep(1)
    call = api(f"{URL}/{call['id']}")
else:
    print("stopped watching after 3 minutes; the call has not ended")
time.sleep(1)
for wav in sorted((HERE / "recordings").glob("*.wav")):
    if wav.stat().st_mtime >= started:
        subprocess.run([sys.executable, str(HERE / "heard.py"), str(wav)])
