"""Ceiling reflection at F1 for the hall rig page, same model as its wall table.

Model of docs/hall-rig.html: fully reflecting surfaces, omni source, no box directivity, c = 340 m/s,
image sources. F1 lies on the floor 200 cm ahead of the source on the box axis. The source height is
fitted so that a flat ceiling at 300 cm reproduces the page's "9.7 dB down at F1, notch at 41 Hz".

The hall's ceiling is pitched: ca. 450 cm along the middle (front to back) and ca. 300 cm at both side
walls, which stand 550 cm from the box axis. S stands under the ridge, so each slope mirrors the source
sideways and up, and the two reflections reach F1 together.
"""

import math

SPEED_OF_SOUND = 340.0
MIC_DISTANCE = 200.0
MIC_HEIGHT = 1.5
WALL_OFFSET = 550.0
PAGE_LEVEL_DB = 9.7
PAGE_NOTCH_HZ = 41.0


def direct_path(source_height: float) -> float:
    return math.hypot(MIC_DISTANCE, source_height - MIC_HEIGHT)


def flat_ceiling_path(source_height: float, ceiling: float) -> float:
    image_height = 2.0 * ceiling - source_height
    return math.hypot(MIC_DISTANCE, image_height - MIC_HEIGHT)


def gable_path(source_height: float, ridge: float, wall_height: float) -> tuple[float, float, float]:
    """Path via one slope, and the specular point's offset from the middle and its height."""
    slope = math.atan((ridge - wall_height) / WALL_OFFSET)
    normal_lateral = math.sin(slope)
    normal_vertical = math.cos(slope)
    distance_to_plane = (ridge - source_height) * normal_vertical
    image_lateral = 2.0 * distance_to_plane * normal_lateral
    image_height = source_height + 2.0 * distance_to_plane * normal_vertical
    path = math.sqrt(MIC_DISTANCE ** 2 + image_lateral ** 2 + (image_height - MIC_HEIGHT) ** 2)

    # Where the line from the mic to the image source meets the slope z = ridge - y * tan(slope)
    fraction = (ridge - MIC_HEIGHT) / ((image_height - MIC_HEIGHT) + image_lateral * math.tan(slope))
    point_lateral = image_lateral * fraction
    point_height = MIC_HEIGHT + (image_height - MIC_HEIGHT) * fraction

    return path, point_lateral, point_height


def level_and_notch(direct: float, reflected: float, reflections: int) -> tuple[float, float]:
    level_down = 20.0 * math.log10(reflected / (reflections * direct))
    first_notch = SPEED_OF_SOUND / (2.0 * (reflected - direct) / 100.0)
    return level_down, first_notch


def fitted_source_height() -> float:
    best_height = 0.0
    best_error = float("inf")
    for tenth_cm in range(0, 1000):
        height = tenth_cm / 10.0
        level, notch = level_and_notch(direct_path(height), flat_ceiling_path(height, 300.0), 1)
        error = abs(level - PAGE_LEVEL_DB) / 0.05 + abs(notch - PAGE_NOTCH_HZ) / 0.5
        if error < best_error:
            best_error = error
            best_height = height

    return best_height


def main() -> None:
    source_height = fitted_source_height()
    direct = direct_path(source_height)
    print(f"fitted source height {source_height:.1f} cm, direct path {direct:.1f} cm")

    check_level, check_notch = level_and_notch(direct, flat_ceiling_path(source_height, 300.0), 1)
    print(f"check flat 300: {check_level:.1f} dB down, notch {check_notch:.1f} Hz (page: 9.7, 41)")

    flat_level, flat_notch = level_and_notch(direct, flat_ceiling_path(source_height, 450.0), 1)
    print(f"flat 450: {flat_level:.1f} dB down, notch {flat_notch:.1f} Hz")

    path, point_lateral, point_height = gable_path(source_height, 450.0, 300.0)
    one_level, notch = level_and_notch(direct, path, 1)
    both_level, _ = level_and_notch(direct, path, 2)
    slope_degrees = math.degrees(math.atan(150.0 / WALL_OFFSET))
    print(
        f"gable 450/300 (slopes {slope_degrees:.1f} deg): each slope {one_level:.1f} dB down, "
        f"both together {both_level:.1f} dB down, notch {notch:.1f} Hz, "
        f"specular point {point_lateral:.0f} cm beside the middle at {point_height:.0f} cm"
    )

    for name, height in [("Tecnare mid horn", 78.6), ("Tecnare upper HF", 50.6)]:
        direct_top = direct_path(height)
        path_top, _, _ = gable_path(height, 450.0, 300.0)
        level_top, notch_top = level_and_notch(direct_top, path_top, 2)
        print(f"{name} at {height} cm, gable, F1: both together {level_top:.1f} dB down, notch {notch_top:.1f} Hz")


if __name__ == "__main__":
    main()


def table() -> None:
    """Both slopes of the pitched ceiling, per source height and mic distance."""
    global MIC_DISTANCE
    for label, height in [("sub (fitted)", fitted_source_height()), ("mid horn", 78.6), ("upper HF", 50.6)]:
        for distance in (200.0, 400.0):
            MIC_DISTANCE = distance
            direct = direct_path(height)
            path, point_lateral, point_height = gable_path(height, 450.0, 300.0)
            level, notch = level_and_notch(direct, path, 2)
            fraction_ahead = None
            print(
                f"{label:13s} h={height:5.1f} mic at {distance:3.0f}: both slopes {level:4.1f} dB down, "
                f"notch {notch:4.1f} Hz, point {point_lateral:3.0f} beside the middle at {point_height:3.0f}"
            )
    MIC_DISTANCE = 200.0


table()
