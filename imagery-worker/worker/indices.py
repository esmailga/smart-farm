"""Vegetation indices, cloud masks and per-area statistics (pure numpy, no I/O)."""

from __future__ import annotations

import numpy as np

# Sentinel-2 scene classification (SCL) values that are a clear view of the ground:
# 2 dark area (kept: dark volcanic soils are common in Yemen's highlands), 4 vegetation,
# 5 bare soil, 6 water, 7 unclassified. Everything else (no data, saturated, cloud
# shadow, medium/high cloud, thin cirrus, snow) is masked out.
CLEAR_SCL = (2, 4, 5, 6, 7)

INDICES = ("ndvi", "ndre", "ndwi", "evi")


def _ratio(a: np.ndarray, b: np.ndarray) -> np.ndarray:
    with np.errstate(divide="ignore", invalid="ignore"):
        out = (a - b) / (a + b)
    out[~np.isfinite(out)] = np.nan
    return out


def compute(bands: dict[str, np.ndarray]) -> dict[str, np.ndarray]:
    """Indices from surface reflectance (0–1) on one 10 m grid.

    - NDVI: plant vigour, (NIR − red) / (NIR + red)
    - NDRE: chlorophyll / nitrogen, (NIR − red edge) / (NIR + red edge)
    - NDWI: leaf water (Gao, also called NDMI), (NIR narrow − SWIR) / (NIR narrow + SWIR)
    - EVI: vigour that saturates less over dense canopy
    """
    red, nir, blue = bands["red"], bands["nir"], bands["blue"]
    with np.errstate(divide="ignore", invalid="ignore"):
        evi = 2.5 * (nir - red) / (nir + 6 * red - 7.5 * blue + 1)
    evi[~np.isfinite(evi)] = np.nan
    return {
        "ndvi": _ratio(nir, red),
        "ndre": _ratio(nir, bands["rededge1"]),
        "ndwi": _ratio(bands["nir08"], bands["swir16"]),
        "evi": np.clip(evi, -1, 1),
    }


def clear_mask(scl: np.ndarray) -> np.ndarray:
    return np.isin(scl, CLEAR_SCL)


def area_stats(values: np.ndarray, inside: np.ndarray, clear: np.ndarray) -> dict:
    """Statistics of one index inside an area, using only clear pixels.

    Returns cloud_pct (share of the area's pixels that were not clear) and, when any
    clear pixel is left, mean/min/max/p10/p90/std rounded to 4 decimals.
    """
    total = int(inside.sum())
    if total == 0:
        return {"pixels": 0, "cloud_pct": None}
    usable = inside & clear & np.isfinite(values)
    count = int(usable.sum())
    cloud_pct = round(float(100.0 * (1 - (inside & clear).sum() / total)), 1)
    if count == 0:
        return {"pixels": 0, "cloud_pct": cloud_pct}
    v = values[usable]
    return {
        "pixels": count,
        "cloud_pct": cloud_pct,
        "mean": round(float(v.mean()), 4),
        "min": round(float(v.min()), 4),
        "max": round(float(v.max()), 4),
        "p10": round(float(np.percentile(v, 10)), 4),
        "p90": round(float(np.percentile(v, 90)), 4),
        "std": round(float(v.std()), 4),
    }
