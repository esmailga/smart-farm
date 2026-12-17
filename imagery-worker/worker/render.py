"""Coloured, transparent PNG overlays of an index."""

from __future__ import annotations

import base64
import io

import numpy as np
from PIL import Image


def _hex(colour: str) -> tuple[int, int, int]:
    colour = colour.lstrip("#")
    return int(colour[0:2], 16), int(colour[2:4], 16), int(colour[4:6], 16)


def colourize(values: np.ndarray, visible: np.ndarray, ramp: list[list]) -> np.ndarray:
    """RGBA image: each value is coloured by linear interpolation between the ramp's
    [value, "#rrggbb"] stops; pixels that are not visible (outside the farm, cloud,
    no data) are fully transparent."""
    stops = sorted(ramp, key=lambda s: s[0])
    xs = np.array([s[0] for s in stops], dtype="float64")
    rgb = np.array([_hex(s[1]) for s in stops], dtype="float64")
    v = np.nan_to_num(values, nan=xs[0])
    out = np.zeros(values.shape + (4,), dtype="uint8")
    for channel in range(3):
        out[..., channel] = np.interp(v, xs, rgb[:, channel]).round().astype("uint8")
    out[..., 3] = np.where(visible & np.isfinite(values), 255, 0).astype("uint8")
    return out


def png_base64(rgba: np.ndarray) -> str:
    buffer = io.BytesIO()
    Image.fromarray(rgba).save(buffer, format="PNG")
    return base64.b64encode(buffer.getvalue()).decode("ascii")
