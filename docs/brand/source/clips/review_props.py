"""Shared props and poses of the review card's clips: the big rubber stamp, two-handed grips and the camera."""
import math
import bmesh, bpy
from bpy_extras.object_utils import world_to_camera_view
from mathutils import Matrix, Vector
import cursor_yak as yak
from clips.typing import hand_local
from mascot_clips import keys, material, rotation, srgb, translate

WIDTH_MM = 176.0
CAMERA = {"look_at": (6, -6, 43), "direction": (0.12, -1.0, 0.58), "height": WIDTH_MM * 9 / 16}
INK_SPOT = Vector((34, -31, 0))
REST_SPOT = Vector((-40, -9, 0))
GRIP_Z = 33.0
GREEN = srgb("#3f8a3a")


def lathe(name, profile, mat, segments=72):
    bm = bmesh.new()
    rings = [[bm.verts.new((r * math.cos(2 * math.pi * i / segments), r * math.sin(2 * math.pi * i / segments), z)) for i in range(segments)] for r, z in profile]
    for low, high in zip(rings, rings[1:]):
        for i in range(segments):
            bm.faces.new((low[i], low[(i + 1) % segments], high[(i + 1) % segments], high[i]))
    bm.faces.new(list(reversed(rings[0])))
    bm.faces.new(rings[-1])
    obj = yak.object_from_bmesh(name, bm)
    obj.data.set_sharp_from_angle(angle=math.radians(40))
    obj.data.polygons.foreach_set("use_smooth", [True] * len(obj.data.polygons))
    obj.data.materials.append(mat)
    return obj


def arc(cx, cz, r, start, end, n=10):
    return [(cx + r * math.cos(math.radians(start + (end - start) * i / n)), cz + r * math.sin(math.radians(start + (end - start) * i / n))) for i in range(n + 1)]


def build_stamp():
    rubber = lathe("rubber", [(20.4, 0), (21.0, 0.4), (21.0, 3.0)], material("rubber", GREEN, roughness=0.7))
    disc = lathe("disc", [(21.4, 3.0)] + arc(20.4, 4.2, 1.2, -40, 0, 4) + arc(19.2, 8.6, 2.4, 0, 90) + [(8, 11.2)], material("disc", yak.COLOURS["ink"], roughness=0.45))
    handle = lathe("handle", [(8.5, 11.0)] + arc(9.5, 17.5, 5.5, 235, 180, 6) + [(3.9, 26), (4.2, 33), (5.4, 37)] + arc(0.01, 43.0, 8.2, -42, 89, 18), material("handle", yak.COLOURS["rust"], roughness=0.4))
    return [rubber, disc, handle]


def place(parts, matrix):
    for part in parts:
        part.matrix_world = matrix


def reach(side, target):
    """The best arm pose over several starting guesses, because one start can stick at a limit."""
    tries = [solve(side, target, guess) for guess in ((60.0, 0.0, 1.3), (80.0, -35.0, 2.0), (45.0, -60.0, 2.2), (120.0, 20.0, 1.8))]
    return min(tries, key=lambda pose: (hand_local(side, pose[0], pose[1], pose[3]) - target).length)


def solve(side, target, guess):
    x, low, high = list(guess), (-60.0, -85.0, 0.9), (190.0, 120.0, 3.0)
    for _ in range(60):
        error = target - hand_local(side, *x)
        if error.length < 0.05:
            break
        columns = []
        for index, step in enumerate((0.5, 0.5, 0.01)):
            shifted = list(x)
            shifted[index] += step
            columns.append((hand_local(side, *shifted) - hand_local(side, *x)) / step)
        try:
            delta = Matrix(columns).transposed().inverted() @ error
        except ValueError:
            break
        for index in range(3):
            x[index] = min(max(x[index] + max(-25, min(25, delta[index])) * 0.7, low[index]), high[index])
    return (x[0], x[1], 0.0, x[2])


def mix(a, b, w):
    return tuple(p + (q - p) * w for p, q in zip(a, b))


def grip(rig, params, left=None, right=None, weight_left=1.0, weight_right=1.0, free_left=(0, 8, 0, 1), free_right=(0, 8, 0, 1)):
    """Poses the yak with each hand at a world point; a weight below 1 blends towards a free arm pose."""
    rig.pose(**params)
    inverse = rig.upper.inverted()
    arms = {}
    for key, side, target, weight, free in (("arm_l", -1, left, weight_left, free_left), ("arm_r", 1, right, weight_right, free_right)):
        arms[key] = mix(free, reach(side, inverse @ target), weight) if target is not None and weight > 0 else free
    rig.pose(**params, **arms)


def path(t, points):
    """A point that moves through (time, (x, y, z)) keys."""
    return Vector([keys(t, [(when, where[axis]) for when, where in points]) for axis in range(3)])


def print_spot(rig, spot):
    """Prints where a floor spot is on the picture, as fractions of its width: the place of the ink in app.css."""
    scene = bpy.context.scene
    view = world_to_camera_view(scene, rig.camera, spot)
    print("ink", round(view.x, 4), round((1 - view.y) * scene.render.resolution_y / scene.render.resolution_x, 4))


def slam(rig, t, start=0.0, drop_in=True):
    """Leap and stamp, then set the stamp down at the side and lean on it. Contact is at start + 1.0."""
    u = t - start
    turn = keys(u, [(0.0, 48 if drop_in else 0), (0.15, 48 if drop_in else 25), (0.55, 48), (1.75, 48), (2.2, -14), (2.5, -8)])
    leap = keys(u, [(0.55, 0), (0.8, 30), (0.86, 29), (1.0, 0)])
    crouch = keys(u, [(0.1, 0), (0.45, 1), (0.6, 0)])
    impact = keys(u, [(0.97, 0), (1.04, 1), (1.25, 0.25), (1.5, 0.12), (1.7, 0)])
    grind = math.sin((u - 1.25) * 2 * math.pi * 3.4) * keys(u, [(1.22, 0), (1.32, 1), (1.55, 1), (1.65, 0)])
    lean = keys(u, [(2.2, 0), (2.5, 1.12), (2.7, 1)])
    params = dict(
        z=leap + keys(u, [(1.75, 0), (1.98, 7), (2.2, 0)]), turn=turn,
        bend=14 * impact - 12 * keys(u, [(0.5, 0), (0.78, 1), (0.95, 0)]) + 6 * crouch,
        squash=-0.13 * crouch - 0.17 * impact + 0.09 * keys(u, [(0.55, 0), (0.7, 1), (0.95, 0)]) - 0.06 * keys(u, [(2.18, 0), (2.28, 1), (2.45, 0)]),
        hip_drop=2 * crouch + 2 * impact, twist=5 * grind, side_bend=-9 * lean, roll=-2.5 * lean,
        lift=10 * keys(u, [(0.85, 0), (1.0, 0.5), (1.09, 1), (1.3, 0)]) + 7 * keys(u, [(0.6, 0), (0.85, 1), (1.0, 0)]) + 2.5 * lean,
        horn_droop=9 * math.sin(max(0, u - 1.0) * 17) * math.exp(-max(0, u - 1.0) * 4),
        leg_l=(0, 0, 0), leg_r=(0, 0, 0))
    if u > 2.2:
        params["leg_r"] = (0, 0, 0, 0)
    up = Vector((30, -23, 9)) if drop_in else REST_SPOT
    points = [(0.0, tuple(up)), (0.2, tuple(up) if drop_in else (0, -38, 15)), (0.5, (31, -22, 4)), (0.82, (28, -19, 56)), (1.0, tuple(INK_SPOT)), (1.7, tuple(INK_SPOT)), (1.86, (30, -32, 16)), (2.02, (-6, -38, 17)), (2.22, tuple(REST_SPOT)), (3.0, tuple(REST_SPOT))]
    tilt = keys(u, [(0.5, 0), (0.8, -58), (0.88, -46), (1.0, 0)]) + keys(u, [(1.68, 0), (1.85, -16), (2.2, 0)])
    squish = 0.10 * keys(u, [(0.98, 0), (1.03, 1), (1.16, 0)])
    heading = rotation("Z", turn)
    where = path(u, points)
    stamp = translate(*where) @ heading @ rotation("X", tilt) @ rotation("Z", 10 * grind) @ Matrix.Diagonal((1 + squish, 1 + squish, 1 - squish, 1))
    place(rig.stamp, stamp)
    side = keys(u, [(2.05, 0), (2.25, 1)])
    across = heading.to_3x3() @ Vector((1, 0, 0))
    centre = stamp @ Vector((0, 0, GRIP_Z))
    top = stamp @ Vector((1.5, -1, 53.5))
    left = (centre - across * 5.5) * (1 - side) + top * side
    cheer = keys(u, [(2.25, 0), (2.5, 1.1), (2.65, 1)])
    both = keys(u, [(0.0, 1 if drop_in else 0.0), (0.2, 1), (1.8, 1), (2.0, 0)])
    reach_left = keys(u, [(0.0, 1 if drop_in else 0.2), (0.12, 1)])
    grip(rig, params, left, centre + across * 5.5, reach_left, both, free_right=(0, 10 + 22 * cheer, 0, 1.0 + 0.1 * cheer))
