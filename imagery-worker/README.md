# Imagery worker

A small Python service that turns free Sentinel-2 L2A images into vegetation
indices for a farm's areas (see `docs/ARCHITECTURE.md` §10).

- Scenes are found with the Earth Search STAC API (`STAC_URL`, default
  `https://earth-search.aws.element84.com/v1`) and read straight from the public
  cloud-optimised GeoTIFFs on AWS Open Data. No account or key is needed.
- For each scene it reads only the pixels over the farm, masks clouds and cloud
  shadows with the scene classification layer, and returns per-area statistics of
  NDVI, NDRE, NDWI (leaf water, Gao) and EVI, plus a coloured PNG of each index
  clipped to the farm.
- When asked (`weak_spots`), it also outlines patches inside each area that are well below the
  rest of that area (`worker/spots.py`).
- Reflectance: the items always list an offset of -0.1, but part of the archive was
  reprocessed without it, so the offset is only applied when the data still carries it.
- Areas with more than `max_area_cloud` % of their pixels under cloud are not used.

The Laravel app calls `POST /process` (see `worker/app.py` for the request) from
the `imagery:refresh` command.

```
pip install -r requirements-dev.txt
pytest
uvicorn worker.app:app --port 8001
```
