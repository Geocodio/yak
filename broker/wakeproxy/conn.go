package main

import (
	"context"
	"errors"
	"io"
	"net"
	"time"
)

// Handler serves one connection to a sandbox's wake address.
// Plain text lines written before the splice are legal ahead of the SSH version string (RFC 4253 section 4.2).
type Handler struct {
	Client        YakClient
	Resolver      ContainerResolver
	Networks      []SandboxNetwork // the network of the main server first, then those of the runner servers
	Dial          func(address string) (net.Conn, error)
	WaitTimeout   time.Duration // how long a sandbox may stay in "waiting"
	PollEvery     time.Duration // wake re-ask interval
	PortTimeout   time.Duration // how long to wait for port 22 once ready
	ActivityEvery time.Duration // touch interval while spliced
	MaxSession    time.Duration // hard cap on one connection's lifetime; zero means unlimited
}

func (h *Handler) Handle(ctx context.Context, address string, client net.Conn) {
	defer client.Close()

	if h.MaxSession > 0 {
		var cancel context.CancelFunc
		ctx, cancel = context.WithTimeout(ctx, h.MaxSession)
		defer cancel()
	}

	h.waitUntilReady(ctx, address, client)
}

func say(conn net.Conn, message string) {
	_, _ = io.WriteString(conn, "yak: "+message+"\r\n")
}

// waitUntilReady runs the wake loop and, on ready, the splice.
func (h *Handler) waitUntilReady(ctx context.Context, address string, client net.Conn) {
	deadline := time.Now().Add(h.WaitTimeout)
	announced := false

	for {
		reply, err := h.Client.Wake(ctx, address)
		if err != nil {
			say(client, "could not reach Yak, try again shortly")

			return
		}

		switch reply.State {
		case "ready":
			h.spliceTo(ctx, address, reply, client)

			return
		case "waiting":
			if !announced {
				say(client, "waiting for a free sandbox")
				announced = true
			}
			if time.Now().After(deadline) {
				say(client, "timed out waiting for a free sandbox, try again shortly")

				return
			}
			select {
			case <-ctx.Done():
				return
			case <-time.After(h.PollEvery):
			}
		case "destroyed":
			say(client, "this sandbox was destroyed, restore it from the thread page")

			return
		case "closed":
			say(client, "this thread is closed")

			return
		case "server_unreachable":
			say(client, "the server of this sandbox does not answer, try again shortly")

			return
		case "push_right_held":
			say(client, "Yak could not lock the push right of this private thread, so no shell opened. Try again in a minute.")

			return
		default:
			say(client, "no sandbox here")

			return
		}
	}
}

func (h *Handler) spliceTo(ctx context.Context, address string, reply WakeReply, client net.Conn) {
	if reply.Container == nil || !containerNamePattern.MatchString(*reply.Container) {
		say(client, "sandbox name was refused")

		return
	}

	ip, err := h.sandboxAddress(ctx, reply)
	if err != nil {
		say(client, "could not find the sandbox address")

		return
	}

	target := net.JoinHostPort(ip, "22")
	upstream := h.dialWithRetry(ctx, target)
	if upstream == nil {
		say(client, "the sandbox did not open its ssh port in time")

		return
	}
	defer upstream.Close()

	spliceCtx, cancel := context.WithCancel(ctx)
	defer cancel()

	go h.reportActivity(spliceCtx, cancel, address)

	go func() {
		<-spliceCtx.Done()
		_ = client.Close()
		_ = upstream.Close()
	}()

	finished := make(chan struct{}, 2)
	go func() { _, _ = io.Copy(upstream, client); finished <- struct{}{} }()
	go func() { _, _ = io.Copy(client, upstream); finished <- struct{}{} }()

	<-finished
	_ = client.Close()
	_ = upstream.Close()
	<-finished
}

// sandboxAddress asks Incus about a sandbox of the main server, also when Yak named an address there: Incus knows the
// current one. A sandbox of a runner server is known by its address only, which must lie in the network of a runner.
func (h *Handler) sandboxAddress(ctx context.Context, reply WakeReply) (string, error) {
	if reply.Address == nil {
		return h.Resolver.Resolve(ctx, *reply.Container)
	}

	ip := net.ParseIP(*reply.Address)
	for index, network := range h.Networks {
		if !network.Holds(ip) {
			continue
		}
		if index == 0 {
			return h.Resolver.Resolve(ctx, *reply.Container)
		}

		return ip.String(), nil
	}

	return "", errors.New("the address lies in no sandbox network")
}

func (h *Handler) dialWithRetry(ctx context.Context, target string) net.Conn {
	deadline := time.Now().Add(h.PortTimeout)

	for {
		if conn, err := h.Dial(target); err == nil {
			return conn
		}
		if time.Now().After(deadline) {
			return nil
		}
		select {
		case <-ctx.Done():
			return nil
		case <-time.After(h.PollEvery):
		}
	}
}

// reportActivity pings Yak until ctx ends and cancels the splice once Yak withdraws access.
// Transport errors are ignored so a network blip never drops a session.
func (h *Handler) reportActivity(ctx context.Context, cancel context.CancelFunc, address string) {
	ticker := time.NewTicker(h.ActivityEvery)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			if err := h.Client.Activity(ctx, address); errors.Is(err, ErrAccessGone) {
				cancel()

				return
			}
		}
	}
}
