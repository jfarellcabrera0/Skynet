# One-off downloader. The only model-stack container with internet access;
# the serving containers run on an internal network and read what this wrote.
FROM python:3.12-slim

ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1

RUN pip install "huggingface_hub[hf_xet]>=0.34"

COPY fetch.sh /usr/local/bin/fetch
RUN sed -i 's/\r$//' /usr/local/bin/fetch && chmod +x /usr/local/bin/fetch

ENTRYPOINT ["fetch"]
