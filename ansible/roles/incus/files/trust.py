#!/usr/bin/env python3
"""Make the certificate in the file argv[1] the only one that Incus trusts under the name argv[2]."""
import hashlib
import json
import ssl
import subprocess
import sys


def incus(*args):
    return subprocess.run(["incus", *args], check=True, stdout=subprocess.PIPE, stdin=subprocess.DEVNULL, text=True).stdout


def main() -> int:
    path, name = sys.argv[1:]
    with open(path) as file:
        wanted = hashlib.sha256(ssl.PEM_cert_to_DER_cert(file.read().strip())).hexdigest()

    trusted = {entry["fingerprint"]: entry["name"] for entry in json.loads(incus("query", "/1.0/certificates?recursion=1"))}
    changed = False
    # Under another name Incus would refuse to add it again.
    if trusted.get(wanted) != name:
        if wanted in trusted:
            incus("config", "trust", "remove", wanted)
        incus("config", "trust", "add-certificate", path, "--name", name)
        changed = True

    # Added first, removed second: the main server never loses its access in between.
    for fingerprint, other in trusted.items():
        if other == name and fingerprint != wanted:
            incus("config", "trust", "remove", fingerprint)
            changed = True

    if changed:
        print("changed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
