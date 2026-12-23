import numpy as np
from shapely.geometry import shape

from tests.test_process import ORIGIN_X, ORIGIN_Y, TRANSFORM, fake_grid, items, lonlat_square
from worker import process as process_module
from worker import spots
from worker.sentinel import Grid

RULES = {"min_difference": {"ndvi": 0.1, "ndre": 0.05, "ndwi": 0.08}}
SHAPE = (40, 40)
EVERYWHERE = np.ones(SHAPE, dtype=bool)


def find(values, usable=EVERYWHERE, deep=EVERYWHERE, **options):
    return spots.find(values, usable, deep, TRANSFORM, "EPSG:32638", 0.1, **options)


def field(level=0.7):
    # Ordinary variation of ±0.02 around the level.
    return level + 0.02 * np.where(np.indices(SHAPE).sum(axis=0) % 2, 1, -1).astype("float64")


def test_a_weak_patch_is_outlined_with_its_size_and_values():
    values = field()
    values[10:13, 20:24] = 0.45  # 3 × 4 pixels
    (spot,) = find(values)
    assert spot["area_m2"] == 1200
    assert spot["value"] == 0.45
    assert abs(spot["usual"] - 0.7) <= 0.02
    outline = shape(spot["geometry"])
    assert outline.is_valid and outline.geom_type == "Polygon"
    inside = shape(lonlat_square(ORIGIN_X + 200, ORIGIN_Y - 100, 30))  # the patch's west part
    assert outline.buffer(1e-6).contains(inside)


def test_small_patches_small_differences_and_even_fields_give_nothing():
    values = field()
    assert find(values) == []
    values[10, 20:23] = 0.3  # only 3 pixels
    values[30:34, 5:9] = 0.63  # only 0.07 lower
    assert find(values) == []


def test_a_patchy_field_needs_a_larger_difference():
    values = field()
    values += np.where(np.indices(SHAPE)[0] % 4 < 2, 0.1, -0.1)  # swings of ±0.1 are normal here
    values[10:14, 20:24] = 0.52
    assert find(values) == []


def test_clouds_and_missing_values_are_not_weak():
    values = field()
    values[5:10, 5:10] = np.nan
    values[20:25, 20:25] = 0.1
    usable = EVERYWHERE.copy()
    usable[20:25, 20:25] = False
    assert find(values, usable) == []


def test_largest_come_first_up_to_the_limit():
    values = field()
    values[2:4, 2:4] = 0.4
    values[10:14, 10:14] = 0.4
    values[30:33, 30:33] = 0.4
    assert [s["area_m2"] for s in find(values)] == [1600, 900, 400]
    assert [s["area_m2"] for s in find(values, limit=2)] == [1600, 900]


def test_thin_strips_along_the_edge_are_left_out():
    values = field()
    values[0, 5:20] = 0.3  # a road along the north edge
    values[0:4, 30:34] = 0.3  # a patch that reaches the edge
    deep = np.zeros(SHAPE, dtype=bool)
    deep[1:-1, 1:-1] = True
    assert [s["area_m2"] for s in find(values, deep=deep)] == [1600]


def patchy_grid():
    grid = fake_grid()
    red = np.full(SHAPE, 0.05, dtype="float32")
    red[:, 20:] = 0.12  # the east half grows a paler crop
    red[6:10, 6:10] = 0.2  # a weak patch in the west half
    return Grid(crs=grid.crs, transform=grid.transform, shape=grid.shape, bands={**grid.bands, "red": red}, scl=grid.scl)


def run(areas, grid, **extra):
    request = {"bbox": [44.2, 15.35, 44.21, 15.36], "from": "2026-11-01", "to": "2026-11-30", "areas": areas, "mask": None, **extra}
    result = process_module.process(request, search=lambda *a: items("20261107"), read=lambda item, bbox: grid)
    return {a["id"]: a for a in result["scenes"][0]["areas"]}


def test_a_scene_lists_weak_spots_per_area_and_index():
    west = {"id": "west", "geometry": lonlat_square(ORIGIN_X + 10, ORIGIN_Y - 10, 180)}
    areas = run([west], patchy_grid(), weak_spots=RULES)
    assert set(areas["west"]["weak_spots"]) == {"ndvi", "ndre", "ndwi"}
    (spot,) = areas["west"]["weak_spots"]["ndvi"]
    assert spot["area_m2"] == 1600 and spot["usual"] == 0.8
    assert areas["west"]["weak_spots"]["ndwi"] == []
    assert "weak_spots" not in run([west], patchy_grid())["west"]  # not asked for


def test_an_area_is_judged_without_the_areas_drawn_inside_it():
    whole = {"id": "field", "geometry": lonlat_square(ORIGIN_X + 10, ORIGIN_Y - 10, 380)}
    block = {"id": "block", "geometry": lonlat_square(ORIGIN_X + 10, ORIGIN_Y - 10, 180)}
    areas = run([whole, block], patchy_grid(), weak_spots=RULES)
    assert areas["field"]["weak_spots"]["ndvi"] == []  # the patch belongs to the block
    assert len(areas["block"]["weak_spots"]["ndvi"]) == 1


def test_bare_and_cloudy_areas_have_no_weak_spots():
    grid = patchy_grid()
    west = {"id": "west", "geometry": lonlat_square(ORIGIN_X + 10, ORIGIN_Y - 10, 180)}
    assert run([west], grid, weak_spots={**RULES, "min_ndvi": 0.9})["west"]["weak_spots"] == {}
    grid.scl[:, :20] = 9
    assert run([west], grid, weak_spots=RULES)["west"]["weak_spots"] == {}
