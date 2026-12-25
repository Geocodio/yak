#!/usr/bin/env python3
"""Check the runner names, addresses and networks of the inventory. Prints one sentence per problem."""
import ipaddress
import json
import re
import sys


def network(text):
    try:
        return ipaddress.IPv4Network(text) if isinstance(text, str) and "/" in text else None
    except ValueError:
        return None


def address(text):
    try:
        return ipaddress.IPv4Address(text)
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
            found += [f"The network {mine} of {name} overlaps {other} ({theirs})." for other, theirs in used if mine.overlaps(theirs)]
            used.append((name, mine))

    # The link connects to these: the set address, else the one Ansible connects to, else the name.
    for name, public, host in zip(data["servers"], data["public_addresses"], data["hosts"]):
        used_address = str(public or host or name)
        if address(used_address) is None:
            found.append(f"The public address {used_address!r} of {name} is not an IPv4 address. Set yak_link_public_address for it.")

    return found


def main() -> int:
    found = problems(json.load(sys.stdin))
    print("\n".join(found), end="")
    return 1 if found else 0


if __name__ == "__main__":
    sys.exit(main())
