"""Finding Sentinel-2 L2A scenes (STAC) and reading the part over a farm (cloud-optimised GeoTIFFs)."""

from __future__ import annotations

import os
from dataclasses import dataclass

import httpx
import numpy as np
import rasterio
from pyproj import Transformer
from rasterio.enums import Resampling
from rasterio.windows import Window, from_bounds

STAC_URL = os.environ.get("STAC_URL", "https://earth-search.aws.element84.com/v1")
COLLECTION = os.environ.get("STAC_COLLECTION", "sentinel-2-l2a")

# Bands needed for the indices: 10 m (red, nir, blue) and 20 m (red edge, narrow NIR, SWIR, SCL).
BANDS = ("red", "nir", "blue", "rededge1", "nir08", "swir16")

GDAL_ENV = {
    "GDAL_DISABLE_READDIR_ON_OPEN": "EMPTY_DIR",
    "CPL_VSIL_CURL_ALLOWED_EXTENSIONS": ".tif,.tiff",
    "GDAL_HTTP_MAX_RETRY": "3",
    "GDAL_HTTP_RETRY_DELAY": "2",
    "AWS_NO_SIGN_REQUEST": "YES",
}


def search(bbox: list[float], start: str, end: str, max_cloud: float, client: httpx.Client | None = None) -> list[dict]:
    """Scenes over the box between two dates with less than max_cloud % cloud over the whole
    tile, oldest first. When the farm sits where tiles overlap, one scene per day is kept:
    the one with the least cloud."""
    client = client or httpx.Client(timeout=60)
    body: dict | None = {
        "collections": [COLLECTION],
        "bbox": bbox,
        "datetime": f"{start}T00:00:00Z/{end}T23:59:59Z",
        "query": {"eo:cloud_cover": {"lt": max_cloud}},
        "sortby": [{"field": "properties.datetime", "direction": "asc"}],
        "limit": 100,
    }
    url = f"{STAC_URL}/search"
    items: list[dict] = []
    for _ in range(50):  # pages
        response = client.post(url, json=body)
        response.raise_for_status()
        page = response.json()
        items.extend(page.get("features", []))
        following = next((link for link in page.get("links", []) if link.get("rel") == "next"), None)
        if not following:
            break
        url = following["href"]
        body = following.get("body", body)

    best: dict[str, dict] = {}
    for item in items:
        day = item["properties"]["datetime"][:10]
        if day not in best or item["properties"].get("eo:cloud_cover", 100) < best[day]["properties"].get("eo:cloud_cover", 100):
            best[day] = item
    return [best[day] for day in sorted(best)]


@dataclass
class Grid:
    """The 10 m pixels of one scene over a farm."""

    crs: str
    transform: rasterio.Affine
    shape: tuple[int, int]
    bands: dict[str, np.ndarray]  # surface reflectance, NaN where there is no data
    scl: np.ndarray


def scene_crs(item: dict) -> str:
    props = item["properties"]
    if props.get("proj:code"):
        return props["proj:code"]
    return f"EPSG:{props['proj:epsg']}"


def read(item: dict, bbox: list[float]) -> Grid:
    """Reads the bands and scene classification over the box (lon/lat) on the 10 m grid."""
    crs = scene_crs(item)
    to_scene = Transformer.from_crs("EPSG:4326", crs, always_xy=True)
    xs, ys = to_scene.transform([bbox[0], bbox[2], bbox[0], bbox[2]], [bbox[1], bbox[1], bbox[3], bbox[3]])
    bounds = (min(xs) - 10, min(ys) - 10, max(xs) + 10, max(ys) + 10)

    with rasterio.Env(**GDAL_ENV):
        with rasterio.open(item["assets"]["red"]["href"]) as src:
            window = from_bounds(*bounds, transform=src.transform).round_offsets().round_lengths()
            window = Window(window.col_off, window.row_off, max(1, window.width), max(1, window.height))
            transform = src.window_transform(window)
            shape = (int(window.height), int(window.width))

        raws, metas = {}, {}
        for name in BANDS:
            asset = item["assets"][name]
            metas[name] = (asset.get("raster:bands") or [{}])[0]
            raws[name] = _read(asset["href"], bounds, shape, Resampling.bilinear)
        apply_offset = offset_in_data(raws["blue"], metas["blue"].get("nodata", 0))

        bands = {}
        for name, raw in raws.items():
            meta = metas[name]
            scale, nodata = meta.get("scale", 0.0001), meta.get("nodata", 0)
            offset = meta.get("offset", 0.0) if apply_offset else 0.0
            # The offset can take very dark pixels slightly below zero.
            values = np.clip(raw.astype("float32") * scale + offset, 0, None)
            values[raw == nodata] = np.nan
            bands[name] = values
        scl = _read(item["assets"]["scl"]["href"], bounds, shape, Resampling.nearest)

    return Grid(crs=crs, transform=transform, shape=shape, bands=bands, scl=scl)


def offset_in_data(blue: np.ndarray, nodata: int = 0) -> bool:
    """Whether the stored numbers still carry the +1000 offset of processing baseline 04.00.

    The item metadata always lists offset -0.1, but part of the archive was reprocessed
    without it. With the offset in the data even the darkest blue pixels (water, deep
    shadow) are stored as 1000 or more; without it, ordinary land is below 1000."""
    valid = blue[blue != nodata]
    if valid.size == 0:
        return True
    return bool(np.percentile(valid, 1) >= 1000)


def _read(href: str, bounds: tuple[float, float, float, float], shape: tuple[int, int], resampling: Resampling) -> np.ndarray:
    with rasterio.open(href) as src:
        window = from_bounds(*bounds, transform=src.transform)
        return src.read(1, window=window, out_shape=shape, resampling=resampling, boundless=True, fill_value=0)
