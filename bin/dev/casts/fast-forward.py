#!/usr/bin/env python3
"""Shorten one stretch of a recording, such as package lists scrolling past.

Usage: fast-forward.py "<first text> .. <last text>" <recording.cast >shorter.cast

From the output that holds the first text to the output that holds the last, no
pause is longer than 0.02 seconds. Nothing on screen is removed or changed. A
text that is not in the recording is an error, so a renamed message is noticed.
"""
import json
import sys

first, last = sys.argv[1].split(" .. ")
header, *lines = sys.stdin.read().splitlines()
if json.loads(header)["version"] != 2:
    sys.exit("fast-forward: only asciicast version 2 is understood")

out, state, before, clock = [header], "waiting", 0.0, 0.0
for time, kind, data in map(json.loads, lines):
    gap = time - before
    before = time
    clock += min(gap, 0.02) if state == "fast" else gap
    out.append(json.dumps([round(clock, 6), kind, data], ensure_ascii=False))
    if state == "waiting" and first in data:
        state = "fast"
    elif state == "fast" and last in data:
        state = "done"
if state != "done":
    sys.exit(f"fast-forward: \"{first if state == 'waiting' else last}\" is not in the recording")
print("\n".join(out))
