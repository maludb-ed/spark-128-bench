# engines/nano-mxfp4 plus one edit of our own: map Claude Code's effort values onto the three Mistral accepts.
FROM maluos-nano-mxfp4:16916ca8-r5
COPY effort_map.py /opt/effort_map.py
RUN python3 /opt/effort_map.py "$(python3 -P -c 'import os, vllm; print(os.path.dirname(vllm.__file__))')" \
    && python3 -P -c "import vllm.tokenizers.mistral"
