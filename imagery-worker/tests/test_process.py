import numpy as np
import rasterio
from fastapi.testclient import TestClient

from worker import app as app_module
from worker import process as process_module
from worker.sentinel import Grid

# A 400 m × 400 m grid in UTM 38N (EPSG:32638) near Sana'a, 10 m pixels.
ORIGIN_X, ORIGIN_Y = 414000.0, 1698000.0
TRANSFORM = rasterio.Affine(10, 0, ORIGIN_X, 0, -10, ORIGIN_Y)


def lonlat_square(x0, y0, size):
    from pyproj import Transformer

    to_lonlat = Transformer.from_crs("EPSG:32638", "EPSG:4326", always_xy=True)
    corners = [(x0, y0), (x0 + size, y0), (x0 + size, y0 - size), (x0, y0 - size), (x0, y0)]
    return {"type": "Polygon", "coordinates": [[list(to_lonlat.transform(x, y)) for x, y in corners]]}


def fake_grid(cloud_left=False):
    shape = (40, 40)
    nir = np.full(shape, 0.45, dtype="float32")
    red = np.full(shape, 0.05, dtype="float32")
    red[:, 20:] = 0.25  # the east half is weaker
    bands = {"red": red, "nir": nir, "blue": np.full(shape, 0.03, "float32"), "rededge1": np.full(shape, 0.15, "float32"),
             "nir08": np.full(shape, 0.44, "float32"), "swir16": np.full(shape, 0.2, "float32")}
    scl = np.full(shape, 4, dtype="uint8")
    if cloud_left:
        scl[:, :20] = 9
    return Grid(crs="EPSG:32638", transform=TRANSFORM, shape=shape, bands=bands, scl=scl)


def request(**extra):
    west = lonlat_square(ORIGIN_X + 20, ORIGIN_Y - 20, 150)   # inside the west half
    east = lonlat_square(ORIGIN_X + 220, ORIGIN_Y - 20, 150)  # inside the east half
    return {
        "bbox": [44.2, 15.35, 44.21, 15.36], "from": "2026-11-01", "to": "2026-11-30",
        "areas": [{"id": "west", "geometry": west}, {"id": "east", "geometry": east}],
        "mask": None, "ramps": {"ndvi": [[0, "#a50026"], [0.8, "#006837"]]}, **extra,
    }


def items(*days):
    return [{"id": f"S2A_38PLB_{d}", "properties": {"datetime": f"{d[:4]}-{d[4:6]}-{d[6:]}T07:45:00Z", "platform": "sentinel-2a", "eo:cloud_cover": 3.0}} for d in days]


def test_each_area_gets_its_own_statistics_and_the_farm_an_overlay():
    result = process_module.process(request(), search=lambda *a: items("20261107"), read=lambda item, bbox: fake_grid())
    scene = result["scenes"][0]
    west, east = scene["areas"]
    assert west["usable"] and east["usable"]
    assert west["indices"]["ndvi"]["mean"] == 0.8
    assert east["indices"]["ndvi"]["mean"] == round((0.45 - 0.25) / 0.7, 4)
    assert west["indices"]["ndvi"]["pixels"] == 225  # 150 m × 150 m
    overlay = scene["overlays"]["ndvi"]
    assert overlay["png"].startswith("iVBOR")
    assert len(overlay["coordinates"]) == 4
    lon0, lat0 = overlay["coordinates"][0]
    assert 44.0 < lon0 < 44.5 and 15.2 < lat0 < 15.5
    assert result["more"] is False


def test_cloudy_areas_are_not_used():
    result = process_module.process(request(), search=lambda *a: items("20261107"), read=lambda item, bbox: fake_grid(cloud_left=True))
    west, east = result["scenes"][0]["areas"]
    assert not west["usable"] and west["cloud_pct"] == 100.0 and west["indices"] == {}
    assert east["usable"]


def test_known_scenes_are_skipped_and_the_rest_come_in_batches():
    reads = []
    result = process_module.process(
        request(skip_scenes=["S2A_38PLB_20261107"], max_scenes=1),
        search=lambda *a: items("20261107", "20261117", "20261127"),
        read=lambda item, bbox: reads.append(item["id"]) or fake_grid(),
    )
    assert reads == ["S2A_38PLB_20261117"]
    assert result["more"] is True


def test_the_http_api(monkeypatch):
    monkeypatch.setattr(process_module.sentinel, "search", lambda *a: items("20261107"))
    monkeypatch.setattr(process_module.sentinel, "read", lambda item, bbox: fake_grid())
    monkeypatch.setattr(app_module, "process", lambda payload: process_module.process(payload, process_module.sentinel.search, process_module.sentinel.read))
    client = TestClient(app_module.app)
    assert client.get("/health").json() == {"ok": True}
    response = client.post("/process", json=request())
    assert response.status_code == 200
    assert response.json()["scenes"][0]["areas"][0]["id"] == "west"
    assert client.post("/process", json={**request(), "areas": []}).status_code == 422
