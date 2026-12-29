package main

import (
	"context"
	"net"
	"strings"
	"testing"
	"time"
)

func TestParseNetworks(t *testing.T) {
	one, err := parseNetworks("10.100.0.1/24")
	if err != nil || len(one) != 1 || one[0].Gateway.String() != "10.100.0.1" || one[0].Net.String() != "10.100.0.0/24" {
		t.Fatalf("one network: %v %v", one, err)
	}

	two, err := parseNetworks("10.100.0.1/24, 10.101.0.1/24")
	if err != nil || len(two) != 2 || two[1].Gateway.String() != "10.101.0.1" {
		t.Fatalf("two networks: %v %v", two, err)
	}

	for _, raw := range []string{"", "10.100.0.1", "10.100.0.1/24,", "10.100.0.1/24,runner-1", "fd00::1/64"} {
		if _, err := parseNetworks(raw); err == nil {
			t.Fatalf("%q was accepted", raw)
		}
	}
}

// The address of the reply decides who is dialed. Incus answers 10.100.0.77 for every container.
func TestReplyAddressIsDialedOnlyInsideARunnerNetwork(t *testing.T) {
	cases := []struct {
		name    string
		address *string
		dialed  string
	}{
		{"no field, as from an older Yak", nil, "10.100.0.77:22"},
		{"main server", str("10.100.0.5"), "10.100.0.77:22"},
		{"first runner", str("10.101.0.5"), "10.101.0.5:22"},
		{"second runner", str("10.102.0.5"), "10.102.0.5:22"},
		{"runner gateway", str("10.101.0.1"), ""},
		{"runner network address", str("10.101.0.0"), ""},
		{"runner broadcast address", str("10.101.0.255"), ""},
		{"main gateway", str("10.100.0.1"), ""},
		{"unlisted network", str("10.103.0.5"), ""},
		{"loopback", str("127.0.0.1"), ""},
		{"IPv6", str("fd00::5"), ""},
		{"IPv4-mapped runner address", str("::ffff:10.101.0.5"), "10.101.0.5:22"},
		{"IPv4-mapped runner gateway", str("::ffff:10.101.0.1"), ""},
		{"IPv4-mapped unlisted address", str("::ffff:127.0.0.1"), ""},
		{"a name", str("sandbox.example"), ""},
		{"empty", str(""), ""},
	}

	networks, err := parseNetworks("10.100.0.1/24,10.101.0.1/24,10.102.0.1/24")
	if err != nil {
		t.Fatal(err)
	}

	for _, test := range cases {
		t.Run(test.name, func(t *testing.T) {
			yak := &fakeYak{wake: func(string) WakeReply {
				return WakeReply{State: "ready", Container: str("yak-thread-1"), Address: test.address}
			}}
			clientSide, handlerSide := net.Pipe()
			handler, resolver := newHandler(yak, nil)
			resolver.ip = "10.100.0.77"
			handler.Networks = networks
			handler.PortTimeout = 0
			dialed := make(chan string, 1)
			handler.Dial = func(address string) (net.Conn, error) {
				dialed <- address

				return nil, context.DeadlineExceeded
			}
			go handler.Handle(context.Background(), "127.16.0.1", handlerSide)
			output := readAll(t, clientSide)

			got := ""
			select {
			case got = <-dialed:
			case <-time.After(10 * time.Millisecond):
			}
			if got != test.dialed {
				t.Fatalf("dialed %q, want %q (output %q)", got, test.dialed, output)
			}
			if test.dialed == "" && !strings.Contains(output, "could not find the sandbox address") {
				t.Fatalf("output %q", output)
			}
		})
	}
}
