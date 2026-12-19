"""The barrier, its lever and the yak that opens it, shared by the clips of the review card."""
import math
import cursor_yak as yak
from clips import review_props as c
from mascot_clips import keys, material, rotation, srgb, translate
from mathutils import Vector
CAMERA = dict(c.CAMERA, look_at=(51, -6, 45), height=236 * 9 / 16, direction=(0.1, -1.0, 0.5))
POST, ARM = Vector((96, -4, 0)), 62.0
LEVER = Vector((78, -14, 0))

def build_gate(rig):
    ink, cream, rust = material("post", yak.COLOURS["ink"], roughness=0.45), material("stripe_c", yak.COLOURS["cream"]), material("stripe_r", yak.COLOURS["rust"])
    post = yak.rounded_box("post", (13, 13, 37), (0, 0, 18.5), 3, segments=8)
    post.data.materials.append(ink)
    c.place([post], translate(*POST))
    rig.bar = []
    for index in range(6):
        piece = yak.rounded_box(f"bar{index}", (ARM / 6 + 0.05, 4.5, 8.5), ((index + 0.5) * ARM / 6, -9.5, 0), 0.5, segments=3)
        piece.data.materials.append(rust if index % 2 else cream)
        rig.bar.append(piece)
    hub = yak.cylinder("hub", 5.4, 7, (0, -9, 0), axis="Y")
    hub.data.materials.append(ink)
    rig.bar.append(hub)
    rig.lamp = c.lathe("lamp", c.arc(0.01, 0, 5, -10, 89, 14), material("lamp", srgb("#c4643a"), roughness=0.3))
    c.place([rig.lamp], translate(POST.x, POST.y, 37.5))
    box = yak.rounded_box("box", (12, 16, 9), (0, 0, 4.5), 2.5, segments=6)
    box.data.materials.append(ink)
    c.place([box], translate(*LEVER))
    rod = yak.cylinder("rod", 1.7, 34, (0, 0, 17))
    rod.data.materials.append(material("rod", srgb("#b9c2c9"), roughness=0.25))
    knob = c.lathe("knob", c.arc(0.01, 36, 4.6, -89, 89, 18), rust)
    rig.lever = [rod, knob]


STAND = 29.0

def pose_gate(rig, u):
    """The barrier and lever at time u; returns the knob."""

    t = u
    pull = keys(t, [(0.85, 0), (1.0, 0.16), (1.3, 0.2), (1.5, 1), (2.0, 1)])
    wobble = math.sin((t - 1.8) * 15) * math.exp(-(t - 1.8) * 4) * 7 if t > 1.8 else 0
    raised = keys(t, [(1.42, 0), (1.5, -3), (1.8, 94), (1.9, 90)]) + wobble
    rattle = 1.6 * math.sin(t * 60) * keys(t, [(0.95, 0), (1.05, 1), (1.3, 1), (1.42, 0)])
    c.place(rig.bar, translate(POST.x, POST.y, 18) @ rotation("Y", -(raised + rattle)))
    green = keys(t, [(1.6, 0), (1.75, 1)])
    bsdf = rig.lamp.data.materials[0].node_tree.nodes["Principled BSDF"]
    colour = c.mix(srgb("#c4643a"), srgb("#4caf50"), green)
    bsdf.inputs["Base Color"].default_value = (*colour, 1)
    bsdf.inputs["Emission Color"].default_value = (*colour, 1)
    bsdf.inputs["Emission Strength"].default_value = 0.5 * green
    lever = translate(LEVER.x, LEVER.y, 6) @ rotation("Y", -8 - 44 * pull)
    c.place(rig.lever, lever)
    return lever @ Vector((0, 0, 36))

def open_gate(rig, u, x=STAND, hop=0.0, rest=0.0, stamp_top=None):
    """rest blends from the pose that leans on the stamp, whose top is stamp_top."""
    t = u
    knob = pose_gate(rig, u)
    crouch = keys(t, [(0.25, 0), (0.5, 1), (0.6, 0)])
    hang = keys(t, [(0.6, 0), (0.85, 1), (1.3, 1), (1.5, 0)])
    land = keys(t, [(1.45, 0), (1.55, 1), (1.8, 0)])
    turn = keys(t, [(0, 10), (0.4, 52), (1.75, 52), (2.1, 4)])
    kick = math.sin(t * 22) * hang
    wave = keys(t, [(1.95, 0), (2.3, 1.1), (2.45, 1)])
    params = dict(x=x, turn=turn * (1 - rest) - 8 * rest, z=20 * hang + hop, squash=-0.12 * crouch - 0.13 * land + 0.08 * hang, hip_drop=2 * (crouch + land), bend=10 * land - 4 * hang,
                  lift=2.5 * rest + 8 * keys(t, [(1.4, 0), (1.55, 1), (1.85, 0.2)]) + 2 * wave, horn_droop=6 * kick, leg_l=(24 * kick, 0, 0), leg_r=(-24 * kick, 0, 0), side_bend=6 * wave - 9 * rest, roll=-2.5 * rest)
    grab = keys(t, [(0.45, 0), (0.75, 1), (1.7, 1), (1.95, 0)])
    if stamp_top is not None and rest > 0:
        c.grip(rig, params, stamp_top, None, rest, 0, free_right=(0, 8 + 24 * rest, 0, 1 + 0.1 * rest))
    else:
        c.grip(rig, params, knob + Vector((-2, -3, 1)), knob + Vector((2, 2, 1)), grab, grab, free_right=(18 * wave, 8 + 78 * wave, 0, 1 + 0.45 * wave))
