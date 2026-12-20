#!/usr/bin/env bash
# Stack 4 engine: NVIDIA Qwen3.8-Flash-Next-FP4-Local in the community b12x vLLM container.
# Recipe from the NVIDIA model card, changed to: listen on 127.0.0.1 only, mount weights read-only,
# 2 sequences (one developer), served name flash-next.
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
exec docker run --rm --name flashnext \
  --gpus all --ipc host --network host --shm-size=16g \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  --security-opt seccomp=unconfined --security-opt apparmor=unconfined \
  -v $B/models/Qwen3.8-Flash-Next-FP4-Local:/model:ro \
  -v $B/cache/vllm:/root/.cache/vllm -v $B/cache/flashinfer:/root/.cache/flashinfer \
  -v $B/cache/triton:/root/.triton -v $B/cache/b12x:/root/.cache/b12x \
  -e VLLM_PLE_TABLE_MEMORY=disk -e B12X_DISK_BACKEND=io_uring -e CUTE_DSL_ARCH=sm_121a \
  -e SAFETENSORS_FAST_GPU=1 -e VLLM_WORKER_MULTIPROC_METHOD=spawn -e VLLM_SSM_CONV_STATE_LAYOUT=DS \
  -e VLLM_USE_AOT_COMPILE=1 -e VLLM_USE_MEGA_AOT_ARTIFACT=1 -e VLLM_USE_V2_MODEL_RUNNER=1 \
  -e B12X_POLICY_MODE=auto -e VLLM_MXFP8_LM_HEAD=1 -e VLLM_B12X_MOE_FP4_LAYER_MAX_INPUT_SCALE=w13 \
  -e VLLM_B12X_MOE_FP4_FORCE_A16=1 -e B12X_W4A16_A4_PREFILL=1 -e HF_HUB_OFFLINE=1 \
  --entrypoint vllm eugr/spark-vllm-b12x:latest \
  serve /model --served-model-name flash-next \
    --host 127.0.0.1 --port 8001 \
    --tensor-parallel-size 1 --pipeline-parallel-size 1 \
    --mamba-cache-mode align --enable-prefix-caching --enable-chunked-prefill \
    --dtype bfloat16 --kv-cache-dtype fp8 --quantization modelopt_mixed --block-size 16 \
    --load-format b12x --max-model-len 262144 --max-num-seqs 2 --max-num-batched-tokens 4096 \
    --speculative-config '{"method":"mtp","num_speculative_tokens":4}' \
    --gdn-decode-kernel b12x --linear-backend b12x --moe-backend b12x \
    --no-enable-flashinfer-autotune --mm-encoder-tp-mode data \
    --reasoning-parser qwen3 --tool-call-parser qwen3_xml --enable-auto-tool-choice \
    --compilation-config '{"pass_config":{"fuse_act_quant":true}}' \
    --gpu-memory-utilization 0.8
