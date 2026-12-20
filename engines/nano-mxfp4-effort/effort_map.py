#!/usr/bin/env python3
"""Our own addition on top of engines/nano-mxfp4 (19 December 2026).

Claude Code sends an effort of low, medium, high, xhigh or max, and vLLM's Anthropic endpoint passes it straight
through as reasoning_effort. Mistral's tokenizer accepts only low, high and max and answers HTTP 400 to the rest,
so Claude Code cannot talk to this server at its usual settings. This edit maps the unsupported values before the
check, from the EFFORT_MAP environment variable, e.g. "medium=high,xhigh=high,none=low". Supported values are never
changed. With EFFORT_MAP unset the server behaves as before.

  python3 effort_map.py <site-packages>/vllm
"""
import pathlib, sys
path = pathlib.Path(sys.argv[1]) / "tokenizers/mistral.py"
old = '        request.reasoning_effort = os.environ["DEFAULT_REASONING_EFFORT"]\n'
new = old + ('    _effort_map = dict(p.split("=", 1) for p in os.environ.get("EFFORT_MAP", "").split(",") if "=" in p)  # maluos\n'
             '    if request.reasoning_effort in _effort_map:\n'
             '        request.reasoning_effort = _effort_map[request.reasoning_effort]\n')
text = path.read_text()
if text.count(old) != 1:
    sys.exit("anchor not found exactly once")
path.write_text(text.replace(old, new))
print("patched", path)
