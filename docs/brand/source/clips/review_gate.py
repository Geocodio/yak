"""From the last frame of the stamp, the yak hops to the lever and opens the barrier."""
import math
from clips import review_barrier as f, review_props as c
from mascot_clips import keys, translate
from mathutils import Vector
FRAMES, CAMERA = 92, f.CAMERA
def setup(rig):
    f.build_gate(rig)
    rig.stamp = c.build_stamp()
def animate(rig, frame):
    t = frame / 24
    c.place(rig.stamp, translate(*c.REST_SPOT))
    go = keys(t, [(0.3, 0), (0.66, 1)])
    f.open_gate(rig, t - 0.6, x=f.STAND * go, hop=9 * math.sin(math.pi * go), rest=1 - keys(t, [(0.1, 0), (0.36, 1)]), stamp_top=c.REST_SPOT + Vector((1.5, -1, 53.5)))
