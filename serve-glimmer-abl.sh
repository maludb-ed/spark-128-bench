#!/usr/bin/env bash
# Muse Glimmer 1.5 30B, ABLITERATED third-party variant, full precision (BF16), served as glimmer-abl on 127.0.0.1:8006.
# Weights: mrfakename/Muse-Glimmer-1.5-30B-abliterated @ ab706eaa (59.6 GB). Meta's weights with the refusal directions
#          projected out of 104 tensors; everything else bit-identical per its card. It complies with harmful requests.
# Draft model: meta-models/Muse-Glimmer-1.5-30B-assistant @ f8417c12 (Meta's BF16 DFlash-2 drafter, unedited).
# Image and flags: the same as serve-glimmer-nvfp4.sh, except the weights, the draft model and the memory limit.
#
# NOT like-for-like with the glimmer-nvfp4 rows: those used Meta's 4-bit NVFP4 build; this is BF16, so the engine is slower
# and uses about four times the memory for weights. Differences in time are precision plus abliteration, not abliteration alone.
#
# Memory limit 0.66. UNTESTED ESTIMATE: 59.6 + 5.5 GB of weights, about 8 GiB of context cache for 2 x 262,144 tokens,
# margin. Do not raise above 0.68 on a Spark.
#
# Start (never alongside another model server):
#   (nohup setsid sg docker -c ./serve-glimmer-abl.sh > logs/vllm-glimmer-abl.log 2>&1 &)
# Stop: docker stop glimmer-abl
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
IMAGE=vllm/vllm-openai@sha256:fe4b7680937b391c393e30c72324cb7cf16e1c2e8955d1989d52c5aee1aaa92f
M=$B/models/Muse-Glimmer-1.5-30B-abliterated; D=$B/models/Muse-Glimmer-1.5-30B-assistant
[ -f "$M/config.json" ] && [ -f "$D/config.json" ] || { echo "weights not found in $M or $D" >&2; exit 1; }
SPEC=(); [ "${GLIMMER_QUANT:-none}" = fp8 ] && SPEC+=(--quantization fp8)   # GLIMMER_QUANT=fp8 converts to 8-bit at load time
[ "${GLIMMER_SPEC:-1}" = 1 ] && SPEC+=(--speculative-config "{\"method\":\"dflash\",\"model\":\"/draft\",\"num_speculative_tokens\":${GLIMMER_SPEC_TOKENS:-15}}")
exec docker run --rm --name glimmer-abl --gpus all --ipc host --network host \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  -v "$M":/model:ro -v "$D":/draft:ro \
  -e HF_HUB_OFFLINE=1 \
  "$IMAGE" /model --served-model-name glimmer-abl \
    --host 127.0.0.1 --port 8006 \
    --generation-config auto --tensor-parallel-size 1 --enable-prefix-caching \
    --max-model-len 262144 --max-num-seqs 2 \
    --gpu-memory-utilization ${GLIMMER_MEM:-0.66} \
    --limit-mm-per-prompt '{"image":0,"video":0}' \
    --enable-auto-tool-choice --tool-call-parser muse_glimmer --reasoning-parser muse_glimmer \
    "${SPEC[@]}"
