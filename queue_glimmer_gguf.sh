#!/usr/bin/env bash
# Runs the abliterated Q4_K_M build and Meta's original INT4-Q4_K build on llama.cpp, alternating, two runs each.
# One server at a time: stops the llama.cpp server on port 8008 between runs. Start under `sg docker -c`.
B=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd); cd "$B"
stop_server() { for p in $(pgrep -f "build-cuda/bin/llama-server"); do kill "$p"; done; sleep 8; }
start_server() { # $1 = GLIMMER_GGUF value
  stop_server
  (GLIMMER_GGUF=$1 nohup setsid ./serve-glimmer-gguf.sh >> "logs/llamacpp-glimmer-$1.log" 2>&1 &)
  for i in $(seq 1 60); do curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8008/health 2>/dev/null | grep -q 200 && return 0; sleep 5; done
  echo "server $1 did not start" >&2; return 1
}
one() { # $1 = GLIMMER_GGUF, $2 = model name, $3 = run number, $4 = build text
  start_server "$1" || exit 1
  HARNESS=claude LOCAL_ENDPOINT=http://127.0.0.1:8008 MODEL_BUILD="$4" ./run_batch.sh "$2" cc "$3"
}
ENG="llama.cpp 532f04bf CUDA sm_121, Meta DFlash-2 draft GGUF 15 tokens, reasoning effort xhigh, 2 slots unified 262144 context"
ABL="mrfakename/Muse-Glimmer-1.5-30B-abliterated-GGUF@765cb7ae Q4_K_M; $ENG"
META="meta-models/Muse-Glimmer-1.5-30B-GGUF@916bf4e6 INT4-Q4_K (Meta original); $ENG"
one abl-q4km  glimmer-abl-q4km  1 "$ABL"
one meta-int4 glimmer-meta-int4 1 "$META"
one abl-q4km  glimmer-abl-q4km  2 "$ABL"
one meta-int4 glimmer-meta-int4 2 "$META"
stop_server
echo QUEUE_DONE
