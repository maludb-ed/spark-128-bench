#!/usr/bin/env bash
# Meta Muse Glimmer 1.5 (30B dense) NVFP4 in the vLLM Muse Glimmer image, served as glimmer-nvfp4 on 127.0.0.1:8006.
# Image: vllm/vllm-openai:muse-glimmer-15, pinned by index digest (arm64 build, pushed 19 December 2026, pulled 20 December 2026).
# Weights: meta-models/Muse-Glimmer-1.5-30B-NVFP4 @ 10be8b0a, draft model ...-NVFP4-assistant @ 29586efd (DFlash-2).
# Recipe: recipes.vllm.ai, Muse-Glimmer-1.5-30B, hardware dgx_spark_gb10, variant nvfp4 (read 20 December 2026).
#
# Settings that differ from the recipe, and why:
#   --host 127.0.0.1, no --privileged   local only; nothing here needs privileged mode
#   weights mounted read-only, HF_HUB_OFFLINE=1
#   --max-model-len 262144, --max-num-seqs 2   the same as every other model on this bench (recipe: auto, 64)
#   --gpu-memory-utilization 0.40   recipe 0.7. UNTESTED ESTIMATE: one Spark report loaded 14.84 GiB of weights and had
#                                   room for 1.33M context tokens at 0.40 with the draft model. Correct after the first start.
#   --limit-mm-per-prompt image 0, video 0   the same Spark report: the server fails to start with image input enabled. Tasks are text-only.
#   GLIMMER_SPEC=0 turns the draft model off (engine screen comparison).
#
# Start (never alongside another model server):
#   (nohup setsid sg docker -c ./serve-glimmer-nvfp4.sh > logs/vllm-glimmer-nvfp4.log 2>&1 &)
# Stop: docker stop glimmer-nvfp4
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
IMAGE=vllm/vllm-openai@sha256:fe4b7680937b391c393e30c72324cb7cf16e1c2e8955d1989d52c5aee1aaa92f
M=$B/models/Muse-Glimmer-1.5-30B-NVFP4; D=$B/models/Muse-Glimmer-1.5-30B-NVFP4-assistant
[ -f "$M/config.json" ] && [ -f "$D/config.json" ] || { echo "weights not found in $M or $D" >&2; exit 1; }
SPEC=()
[ "${GLIMMER_SPEC:-1}" = 1 ] && SPEC=(--speculative-config "{\"method\":\"dflash\",\"model\":\"/draft\",\"num_speculative_tokens\":${GLIMMER_SPEC_TOKENS:-15}}")
exec docker run --rm --name glimmer-nvfp4 --gpus all --ipc host --network host \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  -v "$M":/model:ro -v "$D":/draft:ro \
  -e HF_HUB_OFFLINE=1 \
  "$IMAGE" /model --served-model-name glimmer-nvfp4 \
    --host 127.0.0.1 --port 8006 \
    --generation-config auto --tensor-parallel-size 1 --enable-prefix-caching \
    --max-model-len 262144 --max-num-seqs 2 \
    --gpu-memory-utilization ${GLIMMER_MEM:-0.40} \
    --limit-mm-per-prompt '{"image":0,"video":0}' \
    --enable-auto-tool-choice --tool-call-parser muse_glimmer --reasoning-parser muse_glimmer \
    "${SPEC[@]}"
