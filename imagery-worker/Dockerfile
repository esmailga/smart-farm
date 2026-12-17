# Sentinel-2 imagery worker. rasterio's wheels include GDAL, so no system packages are needed.
FROM python:3.13-slim

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY worker ./worker

ENV PYTHONUNBUFFERED=1
EXPOSE 8001
CMD ["uvicorn", "worker.app:app", "--host", "0.0.0.0", "--port", "8001"]
