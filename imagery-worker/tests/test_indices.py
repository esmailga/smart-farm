import numpy as np

from worker import indices, render


def test_indices_from_reflectance():
    bands = {k: np.array([[v]], dtype="float32") for k, v in {
        "red": 0.05, "nir": 0.45, "blue": 0.03, "rededge1": 0.15, "nir08": 0.44, "swir16": 0.2,
    }.items()}
    values = indices.compute(bands)
    assert round(float(values["ndvi"][0, 0]), 3) == 0.8
    assert round(float(values["ndre"][0, 0]), 3) == 0.5
    assert round(float(values["ndwi"][0, 0]), 3) == 0.375
    # EVI = 2.5 * 0.4 / (0.45 + 0.3 - 0.225 + 1)
    assert round(float(values["evi"][0, 0]), 3) == round(1.0 / 1.525, 3)


def test_division_by_zero_is_no_data():
    zero = np.zeros((1, 1), dtype="float32")
    values = indices.compute({"red": zero, "nir": zero, "blue": zero, "rededge1": zero, "nir08": zero, "swir16": zero})
    assert np.isnan(values["ndvi"][0, 0])


def test_area_stats_skip_cloudy_pixels():
    values = np.array([[0.2, 0.4], [0.6, 0.9]])
    inside = np.array([[True, True], [True, False]])
    scl = np.array([[4, 9], [4, 4]])  # one pixel under high cloud
    stats = indices.area_stats(values, inside, indices.clear_mask(scl))
    assert stats["pixels"] == 2
    assert stats["cloud_pct"] == 33.3
    assert stats["mean"] == 0.4
    assert stats["min"] == 0.2 and stats["max"] == 0.6


def test_area_without_clear_pixels_reports_only_cloud():
    stats = indices.area_stats(np.ones((2, 2)), np.ones((2, 2), bool), np.zeros((2, 2), bool))
    assert stats == {"pixels": 0, "cloud_pct": 100.0}


def test_overlay_colours_and_transparency():
    ramp = [[0.0, "#ff0000"], [1.0, "#00ff00"]]
    rgba = render.colourize(np.array([[0.0, 0.5, 1.0, np.nan]]), np.array([[True, True, False, True]]), ramp)
    assert tuple(rgba[0, 0]) == (255, 0, 0, 255)
    assert tuple(rgba[0, 1][:3]) == (128, 128, 0)
    assert rgba[0, 2, 3] == 0  # outside the farm
    assert rgba[0, 3, 3] == 0  # no data
    assert render.png_base64(rgba).startswith("iVBOR")


def test_the_reflectance_offset_is_only_applied_when_the_data_carries_it():
    from worker.sentinel import offset_in_data

    with_offset = np.array([[1150, 1300], [1800, 0]], dtype="uint16")   # blue of baseline 04.00 data
    without = np.array([[250, 390], [820, 0]], dtype="uint16")          # reprocessed: no offset
    assert offset_in_data(with_offset) is True
    assert offset_in_data(without) is False
    assert offset_in_data(np.zeros((2, 2), dtype="uint16")) is True
