# Sentinel-2 imagery worker. rasterio's wheels include GDAL, but not libexpat, which the slim image lacks.
FROM python:3.13-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends libexpat1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY worker ./worker

ENV PYTHONUNBUFFERED=1
EXPOSE 8001
CMD ["uvicorn", "worker.app:app", "--host", "0.0.0.0", "--port", "8001"]
