# syntax=docker/dockerfile:1
# client PDF conversion service (internal only).
#   docker build -t tdp-convert:rc2 .
# Dependency versions are PINNED by constraints-*.txt (the set the RC1/RC2 tests were run against).
# Every build step FAILS LOUDLY: there is no "|| true". If the models cannot be fetched or are incomplete,
# the build stops, so an image can never ship that silently falls back to downloading at run time.
# Behind a corporate proxy:  docker build --build-arg HTTPS_PROXY=... --secret id=cabundle,src=/path/ca.pem .
FROM python:3.13-slim-bookworm AS base
ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
# Runtime libs needed by opencv/pypdfium (no tesseract: OCR is out of scope).
RUN apt-get update && apt-get install -y --no-install-recommends libgl1 libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /srv/converter

FROM base AS deps
COPY requirements.txt requirements-docling.txt constraints-docling.txt ./
RUN --mount=type=secret,id=cabundle,required=false \
    if [ -f /run/secrets/cabundle ]; then export SSL_CERT_FILE=/run/secrets/cabundle PIP_CERT=/run/secrets/cabundle REQUESTS_CA_BUNDLE=/run/secrets/cabundle; fi; \
    pip install -r requirements.txt -c constraints-docling.txt \
    && pip install -r requirements-docling.txt -c constraints-docling.txt --extra-index-url https://download.pytorch.org/whl/cpu \
    && pip check
# Bake the layout/table models into the image: the running container needs NO outbound network.
ENV HF_HOME=/opt/models DOCLING_ARTIFACTS_PATH=/opt/models/docling
RUN --mount=type=secret,id=cabundle,required=false \
    if [ -f /run/secrets/cabundle ]; then export SSL_CERT_FILE=/run/secrets/cabundle REQUESTS_CA_BUNDLE=/run/secrets/cabundle; fi; \
    python -c "import pathlib; from docling.utils.model_downloader import download_models; download_models(output_dir=pathlib.Path('/opt/models/docling'), with_easyocr=False, with_rapidocr=False)" \
    && test -n "$(find /opt/models/docling -type f -size +1M | head -1)" \
    && du -sh /opt/models

FROM deps AS final
COPY tdp_convert ./tdp_convert
# Fail the build if the package cannot be imported (KI-1: the RC1 image could not even start).
ENV PYTHONPATH=/srv/converter HF_HUB_OFFLINE=1 TRANSFORMERS_OFFLINE=1
RUN python -c "import tdp_convert.server, tdp_convert.cli" \
    && useradd --system --uid 10001 --no-create-home converter \
    && chown -R root:root /srv/converter && chmod -R a+rX /srv/converter /opt/models
USER converter
ENV TDP_BIND=0.0.0.0 TDP_PORT=8765
EXPOSE 8765
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD python -c "import urllib.request,sys;sys.exit(0 if urllib.request.urlopen('http://127.0.0.1:8765/v1/health',timeout=4).status==200 else 1)"
# -I would drop PYTHONPATH and the working directory (the RC1 bug); -s/-B keep user-site and bytecode out.
CMD ["python", "-s", "-B", "-m", "tdp_convert.server"]
