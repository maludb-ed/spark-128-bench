#!/usr/bin/env bash
# NVIDIA Nemotron-Labs Cascade-3 30B-A3B (Mamba-2 / MoE / attention hybrid), served as cascade3 on 127.0.0.1:8007.
# Weights: nvidia/Nemotron-Labs-Cascade-3-30B-A3B @ 23c98627 (BF16, 59 GiB). NVIDIA publishes no quantized build.
# Draft model (optional): latencylabs/Nemotron-Labs-Cascade-3-30B-A3B-DFlash2 @ 4063803b, a third party's DFlash2 head.
# Image: the vLLM Muse Glimmer image already used for Glimmer (v0.36.0rc1.dev265), pinned by digest. It has
#        NemotronHForCausalLM built in. --trust-remote-code is passed only when the draft model is on: its config class
#        (configuration_dflash2.py, 10 lines) is not in Transformers. The two config files it lets run were read 22 December 2026.
# Recipe: the NVIDIA model card (written for H100/H200/GB200) and the draft model's card (measured on a DGX Spark).
#
# Settings that differ from the model card, and why:
#   --host 127.0.0.1, weights read-only, HF_HUB_OFFLINE=1
#   --max-model-len 262144, --max-num-seqs 2   the same as every other model on this bench (card: 1048576, 512)
#   CASCADE_QUANT=fp8 (default)   converts NVIDIA's weights to 8-bit at load time (--quantization fp8), about 30 GiB;
#                                 CASCADE_QUANT=none serves them in BF16, about 59 GiB
#   --attention-backend FLASHINFER   as in the Spark measurement (card: FLASH_ATTN)
#   --moe-backend                 not set unless CASCADE_MOE is given (card: flashinfer_cutlass, untested on this GPU)
#   CASCADE_SPEC=1 (default) uses the draft model with 7 tokens; CASCADE_SPEC=0 turns it off
#   CASCADE_THINK=true (default)  the chat template's enable_thinking; this model has thinking on or off, no levels
#   --mamba-cache-mode align      on the card, not a flag in this vLLM build (removed); prefix caching for the Mamba layers is left at this build's default
#   The reasoning parser plugin scripts/nano_v3_reasoning_parser.py comes from the weights repository (35 lines, read 22 December 2026).
#
# Memory limit: UNTESTED ESTIMATES, correct after the first start. fp8: 0.45 (30 GiB weights + cache). none: 0.65.
#
# Start (never alongside another model server):
#   (nohup setsid sg docker -c ./serve-cascade3.sh > logs/vllm-cascade3.log 2>&1 &)
# Stop: docker stop cascade3
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
IMAGE=vllm/vllm-openai@sha256:fe4b7680937b391c393e30c72324cb7cf16e1c2e8955d1989d52c5aee1aaa92f
M=$B/models/Nemotron-Labs-Cascade-3-30B-A3B; D=$B/models/Nemotron-Labs-Cascade-3-30B-A3B-DFlash2
[ -f "$M/config.json" ] || { echo "weights not found in $M" >&2; exit 1; }
Q=${CASCADE_QUANT:-fp8}
EXTRA=(); MEM=0.65
[ "$Q" = fp8 ] && { EXTRA+=(--quantization fp8); MEM=0.45; }
[ "${CASCADE_SPEC:-1}" = 1 ] && EXTRA+=(--trust-remote-code --speculative-config "{\"method\":\"dflash\",\"model\":\"/draft\",\"num_speculative_tokens\":${CASCADE_SPEC_TOKENS:-7}}")
[ -n "${CASCADE_MOE:-}" ] && EXTRA+=(--moe-backend "$CASCADE_MOE")
exec docker run --rm --name cascade3 --gpus all --ipc host --network host \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  -v "$M":/model:ro -v "$D":/draft:ro \
  -e HF_HUB_OFFLINE=1 -e VLLM_USE_DEEP_GEMM=0 \
  "$IMAGE" /model --served-model-name cascade3 \
    --host 127.0.0.1 --port 8007 \
    --tensor-parallel-size 1 --dtype bfloat16 --enable-prefix-caching \
    --max-model-len 262144 --max-num-seqs 2 \
    --gpu-memory-utilization ${CASCADE_MEM:-$MEM} \
    --attention-backend ${CASCADE_ATTN:-FLASHINFER} \
    --kv-cache-dtype auto --mamba-ssm-cache-dtype float32 \
    --reasoning-parser nano_v3 --reasoning-parser-plugin /model/scripts/nano_v3_reasoning_parser.py \
    --default-chat-template-kwargs "{\"enable_thinking\":${CASCADE_THINK:-true},\"truncate_history_thinking\":false}" \
    --enable-auto-tool-choice --tool-call-parser qwen3_coder \
    --generation-config vllm --override-generation-config '{"temperature":1.0,"top_p":0.95,"top_k":-1}' \
    "${EXTRA[@]}"
