"""Turns a farm's areas and a date range into per-area index statistics and map overlays."""

from __future__ import annotations

from typing import Callable

import numpy as np
from pyproj import Transformer
from rasterio.features import geometry_mask
import shapely
from shapely.geometry import mapping, shape
from shapely.ops import unary_union

from . import indices, render, sentinel


def process(request: dict, search: Callable = sentinel.search, read: Callable = sentinel.read) -> dict:
    """request: bbox, from, to, max_scene_cloud, max_area_cloud, max_scenes, skip_scenes,
    areas [{id, geometry}], mask (geometry or null) and ramps {index: [[value, colour], ...]}."""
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

    def inside(geometry) -> np.ndarray:
        projected = shapely.transform(geometry, lambda xy: np.column_stack(transformer.transform(xy[:, 0], xy[:, 1])))
        hit = ~geometry_mask([mapping(projected)], out_shape=grid.shape, transform=grid.transform, all_touched=False)
        if not hit.any():  # an area smaller than a pixel still gets the pixel it touches
            hit = ~geometry_mask([mapping(projected)], out_shape=grid.shape, transform=grid.transform, all_touched=True)
        return hit

    max_cloud = request.get("max_area_cloud", 20)
    results = []
    for area in areas:
        where = inside(area["shape"])
        first = indices.area_stats(values["ndvi"], where, clear)
        usable = bool(first["pixels"] > 0) and first["cloud_pct"] is not None and first["cloud_pct"] <= max_cloud
        results.append({
            "id": area["id"],
            "cloud_pct": first["cloud_pct"],
            "usable": usable,
            "indices": {name: indices.area_stats(values[name], where, clear) for name in indices.INDICES} if usable else {},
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


def _corners(grid) -> list[list[float]]:
    """Corners of the grid in lon/lat: top left, top right, bottom right, bottom left (MapLibre image order)."""
    to_lonlat = Transformer.from_crs(grid.crs, "EPSG:4326", always_xy=True)
    rows, cols = grid.shape
    t = grid.transform
    points = [t @ (0, 0), t @ (cols, 0), t @ (cols, rows), t @ (0, rows)]
    return [[round(float(c), 7) for c in to_lonlat.transform(x, y)] for x, y in points]
