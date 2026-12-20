#!/usr/bin/env python3
"""Keep the sandbox copy of the Claude login and the host file in step: whichever holds the newer token wins.
Only the claudeAiOauth entry is ever copied; other entries in the host file are left alone and never enter the sandbox."""
import json, os, sys, tempfile
H = os.path.expanduser("~/.claude/.credentials.json"); C = os.path.join(os.path.dirname(os.path.abspath(__file__)), "cloud-cred", ".credentials.json")
def load(p):
    try: return json.load(open(p))
    except Exception: return {}
h, c = load(H), load(C)
he, ce = h.get("claudeAiOauth", {}).get("expiresAt", 0), c.get("claudeAiOauth", {}).get("expiresAt", 0)
def write(p, d):
    fd, t = tempfile.mkstemp(dir=os.path.dirname(p)); os.write(fd, json.dumps(d).encode()); os.close(fd); os.chmod(t, 0o600); os.replace(t, p)
if he > ce: write(C, {"claudeAiOauth": h["claudeAiOauth"]}); print("cred: host -> sandbox")
elif ce > he: h["claudeAiOauth"] = c["claudeAiOauth"]; write(H, h); print("cred: sandbox -> host")
else: print("cred: in step")
