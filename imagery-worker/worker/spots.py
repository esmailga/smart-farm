"""Weak spots: patches inside an area whose index is well below the rest of that area."""

from __future__ import annotations

import numpy as np
from pyproj import Transformer
from rasterio.features import geometry_mask, shapes
import shapely
from shapely.geometry import mapping, shape

PIXEL_SIDE = 10.0  # metres


def own_masks(insides: list[np.ndarray], cores: list[np.ndarray]) -> list[np.ndarray]:
    """The pixels each area is judged on: its core (pixels wholly inside it, so roads and
    neighbours do not mix in) without any area drawn inside it. A field with blocks would
    otherwise show a whole block of a paler crop as one weak spot.

    `insides` decides which area lies in which; of two areas with the same pixels the later
    one counts as the inner one."""
    counts = [int(m.sum()) for m in insides]
    own = []
    for a, core in enumerate(cores):
        mask = core.copy()
        for b, other in enumerate(insides):
            smaller = counts[b] < counts[a] or (counts[b] == counts[a] and b > a)
            if a != b and smaller and counts[b] and (other & insides[a]).sum() >= 0.5 * counts[b]:
                mask &= ~other
        own.append(mask)
    return own


def find(values: np.ndarray, usable: np.ndarray, deep: np.ndarray, transform, crs: str, min_difference: float, spread: float = 1.5,
         min_pixels: int = 4, min_area_pixels: int = 20, limit: int = 30) -> list[dict]:
    """Patches of touching pixels that are weak for this area, largest first.

    A pixel is weak when it is below the area's median by at least `min_difference` and by
    `spread` times the area's own normal variation (from the median absolute deviation, which a
    few very weak pixels do not inflate). A patch needs a third of its pixels in `deep`, more than
    a pixel away from the area's edge: thin strips along the edge are mostly roads and walls
    blurred into the crop by the 20 m bands. Patches smaller than `min_pixels` are left out, and
    areas with fewer than `min_area_pixels` usable pixels have no reliable "rest of the area"."""
    usable = usable & np.isfinite(values)
    if int(usable.sum()) < min_area_pixels:
        return []
    inside = values[usable]
    usual = float(np.median(inside))
    variation = 1.4826 * float(np.median(np.abs(inside - usual)))
    weak = usable & (np.nan_to_num(values, nan=np.inf) <= usual - max(min_difference, spread * variation))

    to_lonlat = Transformer.from_crs(crs, "EPSG:4326", always_xy=True)
    found = []
    for geometry, _ in shapes(weak.astype("uint8"), mask=weak, connectivity=4, transform=transform):
        patch = shape(geometry)
        pixels = round(patch.area / PIXEL_SIDE**2)
        if pixels < min_pixels:
            continue
        where = ~geometry_mask([geometry], out_shape=values.shape, transform=transform, all_touched=False)
        if (where & deep).sum() * 3 < pixels:
            continue
        lonlat = shapely.transform(patch, lambda xy: np.round(np.column_stack(to_lonlat.transform(xy[:, 0], xy[:, 1])), 7))
        found.append({
            "geometry": mapping(lonlat),
            "area_m2": round(patch.area),
            "value": round(float(values[where].mean()), 4),
            "usual": round(usual, 4),
        })
    return sorted(found, key=lambda s: -s["area_m2"])[:limit]
