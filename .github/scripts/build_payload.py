#!/usr/bin/env python3
"""Build the NVIDIA API payload from a system prompt file. Avoids bash quoting hell.

2026-11-22: temperature raised 0.25 -> 0.7 and max_tokens 2000 -> 4500.
At 0.25 the model collapsed to the same safe structure every time, and
2000 tokens cannot hold the 900-1,100 word article the prompt now demands
plus JSON overhead — truncation was one cause of the parse failures that
the old template fallback then papered over.

2026-11-29: max_tokens 4500 -> 16384. The model (nemotron-3.5-lightning)
now answers as a reasoning model: the completion budget is spent on
reasoning_content first and message.content comes back null when the
budget runs out mid-thought — on 2026-11-29 all 144 responses in a run
were content:null, every parse failed, and the generation loop burned
topic attempts for 2.5 hours without saving a single post. 16384 leaves
room for the reasoning (~3-5k tokens) plus the article JSON (~2.5k).

2026-11-29 (later): 16384 was NOT enough — the reasoning grew to fill
it and the article JSON came back truncated mid-object (parse hint
showed a valid JSON opening that never closed). The correct fix for a
strict-JSON task is to switch the hybrid reasoning OFF:
chat_template_kwargs {"enable_thinking": false} is the Nemotron-3
control the NVIDIA endpoint accepts. With thinking off the model
answers directly in JSON, as it did before 2026-11-29. max_tokens
stays 16384 as headroom; an ignored kwarg would simply reproduce the
truncation, which the workflow's new failure cap now bounds safely.
"""
import json
import sys

with open(sys.argv[1]) as f:
    system = f.read()

payload = {
    "model": "nvidia/nemotron-3.5-lightning-30b-a3b",
    "messages": [{"role": "system", "content": system}],
    "max_tokens": 16384,
    "temperature": 0.7,
    "stream": False,
    "chat_template_kwargs": {"enable_thinking": False},
}

with open(sys.argv[2], "w") as f:
    json.dump(payload, f)
