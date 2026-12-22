"""A paused automation: the yak dozes, takes one deep breath, and its Zs drift up."""
import math

from mathutils import Vector

import cursor_yak as yak
from clips import herd_props as herd
from mascot_clips import facing_camera, text_object

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def setup(rig):
    rig.zeds = [text_object(f"zed{i}", "Z", 11.0, yak.COLOURS["slate"], 0.3) for i in range(3)]
    for zed in rig.zeds:
        zed.visible_shadow = False


def animate(rig, frame):
    p = frame / (FRAMES - 1)
    breath = 0.5 - 0.5 * math.cos(2 * math.pi * p)
    rig.pose(squash=-0.02 + 0.035 * breath, bend=7 - 3 * breath, nod=4 - 2 * breath, arm_l=(4, 5 + 3 * breath), arm_r=(4, 5 + 3 * breath))
    axes = rig.camera.matrix_world.to_3x3()
    for index, zed in enumerate(rig.zeds):
        # Each Z takes the place of the next one by the end, so the last frame matches the first.
        along = (index + p) / 3
        size = math.sin(math.pi * min(1, along * 1.05 + 0.02)) ** 0.7
        spot = Vector((4, 0, 74)) + axes.col[0] * (4 + 17 * along + 2 * math.sin(2 * math.pi * along)) + axes.col[1] * (22 * along)
        zed.hide_render = size < 0.3
        zed.matrix_world = facing_camera(rig.camera, spot, max(0.01, 1.05 * size), 12 - 24 * along)
