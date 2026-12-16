# client PDF conversion service (internal only). Build:  docker build -t tdp-convert -f Dockerfile .
FROM python:3.12-slim-bookworm
ENV PIP_NO_CACHE_DIR=1 PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
RUN apt-get update && apt-get install -y --no-install-recommends tesseract-ocr tesseract-ocr-eng tesseract-ocr-ell libgl1 libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /srv/converter
COPY requirements.txt requirements-docling.txt ./
RUN pip install -r requirements.txt \
    && pip install -r requirements-docling.txt --extra-index-url https://download.pytorch.org/whl/cpu
COPY tdp_convert ./tdp_convert
# Bake the layout/table models into the image so the running container needs NO outbound network.
ENV HF_HOME=/opt/models DOCLING_ARTIFACTS_PATH=/opt/models/docling
RUN python -c "from docling.utils.model_downloader import download_models; download_models(with_easyocr=False)" || true
ENV HF_HUB_OFFLINE=1
RUN useradd --system --uid 10001 --no-create-home converter && chown -R converter /srv/converter
USER converter
ENV TDP_BIND=0.0.0.0 TDP_PORT=8765
EXPOSE 8765
HEALTHCHECK --interval=30s --timeout=5s CMD python -c "import urllib.request;urllib.request.urlopen('http://127.0.0.1:8765/v1/health',timeout=4)"
CMD ["python", "-I", "-m", "tdp_convert.server"]
