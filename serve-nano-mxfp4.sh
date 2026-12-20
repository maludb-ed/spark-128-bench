#!/usr/bin/env bash
# Mistral 5 Nano Preview (NemoChonk-Nano-95B-A7B, Mistral's own MXFP4 weights) served as nano-mxfp4 on 127.0.0.1:8005.
# Image: maluos-nano-mxfp4:16916ca8-r5, built from engines/nano-mxfp4/ (see SOURCE.txt there): vLLM's nightly image
# of the fork's base commit + Mistral's vLLM fork at commit 16916ca8 + the sm_121 patch. Mistral does not support
# this GPU; everything here depends on that community patch.
# Flags follow the model card and the recipe's tools/serve.sh, changed to: listen on 127.0.0.1 only, weights
# read-only, 2 sequences (one developer), 262,144-token context.
#
# Memory: the context cache is a fixed size (NANO_KV_GIB, default 16 GiB); weights are about 59 GiB, so about 77 GiB
# in use (reported by the recipe's author; check with free -g after the first start). --gpu-memory-utilization is
# only a start-up check here. Leave 10 GB for the sandbox. Never start alongside another model server.
#
# Thinking cannot be switched off for this model: reasoning_effort is low, high (default) or max.
# NANO_EFFORT sets the level for requests that send none.
# Claude Code sends effort values Mistral's tokenizer refuses (medium, xhigh). The -effort1 image adds one edit of our
# own (engines/nano-mxfp4-effort) that maps them: NANO_EFFORT_MAP, default medium=high,xhigh=high,none=low. The bench
# runs Claude Code at xhigh, so by default the model thinks at its own default level, high. Set xhigh=max for its top level.
#
# Start: (nohup setsid sg docker -c ./serve-nano-mxfp4.sh > logs/vllm-nano-mxfp4.log 2>&1 &)
# Stop:  docker stop nano-mxfp4
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
IMAGE=${NANO_IMAGE:-maluos-nano-mxfp4:16916ca8-r5-effort1}
M="$B/models/NemoChonk-Nano-95B-A7B-Preview"
[ -f "$M/params.json" ] || { echo "weights not found in $M" >&2; exit 1; }
HEAD_OPT=',"draft_lm_head_quantization":"fp8"'; [ "${NANO_DRAFT_HEAD:-fp8}" = bf16 ] && HEAD_OPT=
exec docker run --rm --name nano-mxfp4 --gpus all --ipc host --network host --shm-size 16g \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  -v "$M":/model:ro -v "$B/cache/nano-kernels":/root/.cache -v "$B/cache/nano-kernels/triton":/root/.triton -e VLLM_CACHE_ROOT=/root/.cache/vllm \
  -e HF_HUB_OFFLINE=1 -e EFFORT_MAP="${NANO_EFFORT_MAP:-medium=high,xhigh=high,none=low}" -e DEFAULT_REASONING_EFFORT="${NANO_EFFORT:-}" \
  -e VLLM_ML5_FAST_MOE_ACT=1 -e VLLM_ML5_FUSED_MTP_GRAPH=1 -e VLLM_ML5_GDP_RECUR=1 \
  -e VLLM_SPARK_DRAFT_HEAD_QUANT=$([ -n "$HEAD_OPT" ] && echo 1 || echo 0) \
  --entrypoint vllm "$IMAGE" serve /model --served-model-name nano-mxfp4 \
    --tokenizer-mode mistral --config-format mistral --load-format mistral \
    --host 127.0.0.1 --port 8005 \
    --max-model-len 262144 --max-num-seqs 2 --max-num-batched-tokens 8192 \
    --kv-cache-memory-bytes $(( ${NANO_KV_GIB:-16} * 1024 * 1024 * 1024 )) \
    --gpu-memory-utilization ${NANO_MEM:-0.8} \
    --override-generation-config '{"temperature": 1.0, "top_p": 1.0, "min_p": 0.005}' \
    --speculative-config "{\"method\":\"mtp\",\"num_speculative_tokens\":${NANO_MTP:-2}${HEAD_OPT}}" \
    --kernel-config '{"linear_backend_per_quant": {"mxfp8": "b12x"}}' \
    --reasoning-parser mistral --enable-auto-tool-choice --tool-call-parser mistral
