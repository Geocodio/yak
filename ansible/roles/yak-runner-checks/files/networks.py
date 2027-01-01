#!/usr/bin/env python3
"""Check the runner names, addresses and networks of the inventory. Prints one sentence per problem."""
import ipaddress
import json
import re
import sys

# What private_ranges.py of the incus role drops. Only these keep the sandboxes of one server away from another server.
PRIVATE = [ipaddress.IPv4Network(cidr) for cidr in ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "169.254.0.0/16", "100.64.0.0/10")]


def network(text):
    # A prefix length only: ipaddress also takes a netmask, which wg refuses.
    try:
        return ipaddress.IPv4Network(text) if isinstance(text, str) and re.fullmatch(r"[0-9.]+/[0-9]{1,2}", text) else None
    except ValueError:
        return None


def address(text):
    try:
        return ipaddress.IPv4Address(text) if isinstance(text, str) else None
    except ValueError:
        return None


def problems(data):
    found = []
    main = data["main"]
    if len(main) != 1:
        found.append(f"The inventory needs exactly one server outside the group yak_runners, not {len(main)}: {', '.join(main) or 'none'}.")

    # Networks in use: (owner, network).
    used = []
    for label, text in data["reserved"].items():
        if network(text) is None:
            found.append(f"The {label} {text!r} is not a network.")
        else:
            used.append((f"the {label}", network(text)))
    link = network(data["reserved"]["link network"])

    addresses = {data["main_address"]: main[0] if main else "the main server"}
    for name, own_address, subnet in zip(data["runners"], data["addresses"], data["subnets"]):
        if not re.fullmatch(r"[a-z][a-z0-9-]{0,30}", name) or name == "local":
            found.append(f"The server name {name!r} must match ^[a-z][a-z0-9-]{{0,30}}$ and must not be local.")
        # A Redis user per runner has its name, and Redis has its own user "default".
        if name == "default":
            found.append("A runner server must not be named default.")

        if not own_address:
            found.append(f"The runner {name} has no yak_link_address.")
        elif address(own_address) is None or (link and address(own_address) not in link):
            found.append(f"The yak_link_address {own_address!r} of {name} is not an address in the link network {link}.")
        elif own_address in addresses:
            found.append(f"The servers {addresses[own_address]} and {name} have the same link address {own_address}.")
        else:
            addresses[own_address] = name

        if not subnet:
            found.append(f"The runner {name} has no yak_runner_subnet.")
        elif network(subnet) is None:
            found.append(f"The yak_runner_subnet {subnet!r} of {name} is not a network.")
        else:
            mine = network(subnet)
            if not any(mine.subnet_of(private) for private in PRIVATE):
                found.append(f"The network {mine} of {name} is not private, so sandboxes of other servers could reach it.")
            found += [f"The network {mine} of {name} overlaps {other} ({theirs})." for other, theirs in used if mine.overlaps(theirs)]
            used.append((name, mine))

    # These go into shell commands of the incus role.
    for key, option, pattern, kind in (
        ("zfs_devices", "yak_runner_zfs_device", r"/dev/(?!.*\.\.)[A-Za-z0-9_.:+/-]+", "a device path under /dev"),
        ("zfs_pool_sizes", "yak_runner_zfs_pool_size", r"[0-9]+[KMGT]?", "a size such as 250G"),
        ("zfs_arc_maxes", "yak_runner_zfs_arc_max", r"[0-9]+", "a number of bytes"),
    ):
        for name, value in zip(data["runners"], data.get(key, [])):
            if value != "" and not re.fullmatch(pattern, str(value)):
                found.append(f"The {option} {value!r} of {name} is not {kind}.")

    for name, public in zip(data["servers"], data["public_addresses"]):
        if address(public) is None:
            found.append(f"The public address {public!r} of {name} is not an IPv4 address. Set yak_link_public_address for it.")

    return found


def main() -> int:
    found = problems(json.load(sys.stdin))
    print("\n".join(found), end="")
    return 1 if found else 0


if __name__ == "__main__":
    sys.exit(main())
