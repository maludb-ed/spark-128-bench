#!/usr/bin/env bash
# Muse Glimmer 1.5 GGUF builds on llama.cpp, on 127.0.0.1:8008. Runs on the host, not in a container.
# Engine: engines/llama.cpp, github.com/ggml-org/llama.cpp @ 532f04bf (23 December 2026), built here with
#   cmake -B build-cuda -DGGML_CUDA=ON -DCMAKE_CUDA_ARCHITECTURES=121 -DCMAKE_BUILD_TYPE=Release -DLLAMA_CURL=OFF
#   cmake --build build-cuda --target llama-server -j 16
#
# GLIMMER_GGUF picks the weights and the served name:
#   abl-q4km    mrfakename/Muse-Glimmer-1.5-30B-abliterated-GGUF @ 765cb7ae, ...-abliterated-Q4_K_M.gguf (16.9 GB).
#               Ordinary 4-bit quantization of the abliterated BF16 weights. Complies with harmful requests.
#   abl-int4    the same repository, ...-abliterated-INT4-Q4_K.gguf (15.7 GB): Meta's trained 4-bit file with the
#               104 edited tensors re-rounded; every other tensor byte-identical to Meta's.
#   meta-int4   meta-models/Muse-Glimmer-1.5-30B-GGUF @ 916bf4e6, ...-INT4-Q4_K.gguf (15.7 GB): Meta's original.
# Draft model for all three: Meta's dflash-Muse-Glimmer-1.5-30B-INT4-Q4_K.gguf (1.9 GB), unedited. GLIMMER_SPEC=0 turns it off.
#
# Settings: 2 slots sharing one 262,144-token context (-kvu), all layers on the GPU, text only (no mmproj),
# Meta's sampling (temperature 1.0, top-p 0.95, top-k 64), reasoning effort xhigh (the model's default, set explicitly).
#
# Start (never alongside another model server):
#   (GLIMMER_GGUF=abl-q4km nohup setsid ./serve-glimmer-gguf.sh > logs/llamacpp-glimmer-abl-q4km.log 2>&1 &)
# Stop: pkill -f "llama-server .*--port 8008"   (from a shell whose own command line does not contain that text)
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
A=$B/models/Muse-Glimmer-1.5-30B-abliterated-GGUF; O=$B/models/Muse-Glimmer-1.5-30B-GGUF
case "${GLIMMER_GGUF:-abl-q4km}" in
  abl-q4km)  M=$A/Muse-Glimmer-1.5-30B-abliterated-Q4_K_M.gguf;    NAME=glimmer-abl-q4km;;
  abl-int4)  M=$A/Muse-Glimmer-1.5-30B-abliterated-INT4-Q4_K.gguf; NAME=glimmer-abl-int4;;
  meta-int4) M=$O/Muse-Glimmer-1.5-30B-INT4-Q4_K.gguf;             NAME=glimmer-meta-int4;;
  *) echo "GLIMMER_GGUF must be abl-q4km, abl-int4 or meta-int4" >&2; exit 1;;
esac
D=$O/dflash-Muse-Glimmer-1.5-30B-INT4-Q4_K.gguf
[ -f "$M" ] && [ -f "$D" ] || { echo "weights not found: $M or $D" >&2; exit 1; }
SPEC=()
[ "${GLIMMER_SPEC:-1}" = 1 ] && SPEC=(--model-draft "$D" --spec-type draft-dflash --spec-draft-n-max ${GLIMMER_SPEC_TOKENS:-15} -ngld 999)
exec "$B/engines/llama.cpp/build-cuda/bin/llama-server" -m "$M" --alias "$NAME" \
  --host 127.0.0.1 --port 8008 \
  -ngl 999 -fa on --ctx-size 262144 --parallel 2 -kvu --jinja \
  --temp 1.0 --top-p 0.95 --top-k 64 --reasoning-effort xhigh \
  "${SPEC[@]}"
