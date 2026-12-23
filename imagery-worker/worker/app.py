"""HTTP entry point. The Laravel app calls POST /process for one farm at a time."""

from __future__ import annotations

from typing import Any, Literal

from fastapi import FastAPI
from pydantic import BaseModel, Field

from .process import process

app = FastAPI(title="Smart Farm imagery worker")


class Area(BaseModel):
    id: str
    geometry: dict[str, Any]


class WeakSpotRules(BaseModel):
    """How far below the rest of its area a patch must be (see worker/spots.py)."""

    min_difference: dict[Literal["ndvi", "ndre", "ndwi", "evi"], float]
    min_ndvi: float = 0.2
    spread: float = 1.5
    min_pixels: int = Field(default=4, ge=1)
    min_area_pixels: int = Field(default=20, ge=1)
    limit: int = Field(default=30, ge=1)


class ProcessRequest(BaseModel):
    bbox: list[float] = Field(min_length=4, max_length=4)
    from_: str = Field(alias="from")
    to: str
    areas: list[Area] = Field(min_length=1)
    mask: dict[str, Any] | None = None
    skip_scenes: list[str] = []
    max_scene_cloud: float = 60
    max_area_cloud: float = 20
    max_scenes: int = Field(default=20, ge=1, le=100)
    ramps: dict[str, list[list[Any]]] = {}
    weak_spots: WeakSpotRules | None = None


@app.get("/health")
def health() -> dict:
    return {"ok": True}


@app.post("/process")
def run(request: ProcessRequest) -> dict:
    payload = request.model_dump(by_alias=True)
    payload["areas"] = [a.model_dump() for a in request.areas]
    return process(payload)
