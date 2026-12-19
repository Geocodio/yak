"""The yak drops in with a big stamp, leaps, slams it down and leans on it. The barrier at the right is closed."""
from clips import review_barrier as f, review_props as c
from mascot_clips import translate
FRAMES, CAMERA = 88, f.CAMERA
START = 0.62


def setup(rig):
    f.build_gate(rig)
    rig.stamp = c.build_stamp()
    c.print_spot(rig, c.INK_SPOT)


def animate(rig, frame):
    t = frame / 24
    f.pose_gate(rig, 0)
    c.slam(rig, t, START)
    drop = translate(z=105 * (1 - (t / 0.26) ** 2) if t < 0.26 else 0)
    for obj in [rig.torso, rig.fringe, rig.muzzle, *rig.horns.values(), *rig.arms.values(), *rig.legs.values(), *rig.stamp]:
        obj.matrix_world = drop @ obj.matrix_world
