package main

import (
	"fmt"
	"net"
	"strings"
)

// SandboxNetwork is the sandbox bridge of one server.
type SandboxNetwork struct {
	Gateway net.IP
	Net     *net.IPNet
}

// parseNetworks reads YAK_INCUS_BRIDGE: the gateway with its prefix length per server, comma separated, the main server first.
func parseNetworks(raw string) ([]SandboxNetwork, error) {
	var networks []SandboxNetwork
	for _, entry := range strings.Split(raw, ",") {
		gateway, network, err := net.ParseCIDR(strings.TrimSpace(entry))
		if err != nil {
			return nil, err
		}
		if gateway.To4() == nil {
			return nil, fmt.Errorf("%s is not an IPv4 network", entry)
		}
		networks = append(networks, SandboxNetwork{Gateway: gateway, Net: network})
	}

	return networks, nil
}

// Holds tells whether a sandbox can have this address: inside the network, and not its gateway, network or broadcast address.
func (n SandboxNetwork) Holds(ip net.IP) bool {
	ip = ip.To4()
	if ip == nil || !n.Net.Contains(ip) || ip.Equal(n.Gateway) || ip.Equal(n.Net.IP) {
		return false
	}

	for index, octet := range ip {
		if octet|n.Net.Mask[index] != 0xff {
			return true
		}
	}

	return false
}
