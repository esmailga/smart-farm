"""Turns a farm's areas and a date range into per-area index statistics and map overlays."""

from __future__ import annotations

from typing import Callable

import numpy as np
from pyproj import Transformer
from rasterio.features import geometry_mask
import shapely
from shapely.geometry import mapping, shape
from shapely.ops import unary_union

from . import indices, render, sentinel, spots


def process(request: dict, search: Callable = sentinel.search, read: Callable = sentinel.read) -> dict:
    """request: bbox, from, to, max_scene_cloud, max_area_cloud, max_scenes, skip_scenes,
    areas [{id, geometry}], mask (geometry or null), ramps {index: [[value, colour], ...]} and
    weak_spots (null, or {min_difference: {index: number}, min_ndvi, spread, min_pixels, min_area_pixels, limit})."""
    areas = [{"id": a["id"], "shape": shape(a["geometry"])} for a in request["areas"]]
    mask_shape = shape(request["mask"]) if request.get("mask") else unary_union([a["shape"] for a in areas])
    skip = set(request.get("skip_scenes", []))

    found = [item for item in search(request["bbox"], request["from"], request["to"], request.get("max_scene_cloud", 60)) if item["id"] not in skip]
    limit = request.get("max_scenes", 20)
    scenes = [scene(item, request, areas, mask_shape, read) for item in found[:limit]]

    return {"scenes": scenes, "more": len(found) > limit}


def scene(item: dict, request: dict, areas: list[dict], mask_shape, read: Callable) -> dict:
    grid = read(item, request["bbox"])
    transformer = Transformer.from_crs("EPSG:4326", grid.crs, always_xy=True)
    values = indices.compute(grid.bands)
    clear = indices.clear_mask(grid.scl)

    def project(geometry):
        return shapely.transform(geometry, lambda xy: np.column_stack(transformer.transform(xy[:, 0], xy[:, 1])))

    def inside(geometry) -> np.ndarray:
        projected = project(geometry)
        hit = ~geometry_mask([mapping(projected)], out_shape=grid.shape, transform=grid.transform, all_touched=False)
        if not hit.any():  # an area smaller than a pixel still gets the pixel it touches
            hit = ~geometry_mask([mapping(projected)], out_shape=grid.shape, transform=grid.transform, all_touched=True)
        return hit

    def core(geometry, pixels: float) -> np.ndarray:
        """Pixels whose centre is at least this many pixels inside the area's edge."""
        shrunk = project(geometry).buffer(-spots.PIXEL_SIDE * pixels)
        if shrunk.is_empty:
            return np.zeros(grid.shape, dtype=bool)
        return ~geometry_mask([mapping(shrunk)], out_shape=grid.shape, transform=grid.transform, all_touched=False)

    max_cloud = request.get("max_area_cloud", 20)
    insides = [inside(area["shape"]) for area in areas]
    rules = request.get("weak_spots")
    own = spots.own_masks(insides, [core(area["shape"], 0.5) for area in areas]) if rules else []
    results = []
    for position, area in enumerate(areas):
        where = insides[position]
        first = indices.area_stats(values["ndvi"], where, clear)
        usable = bool(first["pixels"] > 0) and first["cloud_pct"] is not None and first["cloud_pct"] <= max_cloud
        results.append({
            "id": area["id"],
            "cloud_pct": first["cloud_pct"],
            "usable": usable,
            "indices": {name: indices.area_stats(values[name], where, clear) for name in indices.INDICES} if usable else {},
            **({"weak_spots": weak_spots(values, own[position] & clear, core(area["shape"], 1.5), grid, rules) if usable else {}} if rules else {}),
        })

    overlays = {}
    if any(r["usable"] for r in results):
        visible = inside(mask_shape) & clear
        corners = _corners(grid)
        for name, ramp in request.get("ramps", {}).items():
            overlays[name] = {"png": render.png_base64(render.colourize(values[name], visible, ramp)), "coordinates": corners}

    props = item["properties"]
    return {
        "id": item["id"],
        "datetime": props["datetime"],
        "platform": props.get("platform"),
        "cloud_cover": props.get("eo:cloud_cover"),
        "areas": results,
        "overlays": overlays,
    }


def weak_spots(values: dict[str, np.ndarray], usable: np.ndarray, deep: np.ndarray, grid, rules: dict) -> dict[str, list[dict]]:
    """Weak spots per index. Areas that are mostly bare (low NDVI) have no crop to compare."""
    ndvi = values["ndvi"][usable & np.isfinite(values["ndvi"])]
    if ndvi.size == 0 or float(np.median(ndvi)) < rules.get("min_ndvi", 0.2):
        return {}
    options = {key: rules[key] for key in ("spread", "min_pixels", "min_area_pixels", "limit") if key in rules}
    return {
        name: spots.find(values[name], usable, deep, grid.transform, grid.crs, min_difference, **options)
        for name, min_difference in rules["min_difference"].items()
    }


def _corners(grid) -> list[list[float]]:
    """Corners of the grid in lon/lat: top left, top right, bottom right, bottom left (MapLibre image order)."""
    to_lonlat = Transformer.from_crs(grid.crs, "EPSG:4326", always_xy=True)
    rows, cols = grid.shape
    t = grid.transform
    points = [t @ (0, 0), t @ (cols, 0), t @ (cols, rows), t @ (0, rows)]
    return [[round(float(c), 7) for c in to_lonlat.transform(x, y)] for x, y in points]
