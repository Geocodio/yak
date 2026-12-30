package main

import (
	"context"
	"crypto/sha256"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/redis/go-redis/v9"
)

// runnerRedisUser is the user line that Ansible writes for a runner, taken from the template itself so
// that the two cannot drift apart.
func runnerRedisUser(t *testing.T, name, password string) string {
	t.Helper()
	template, err := os.ReadFile("../ansible/roles/redis/templates/redis.conf.j2")
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range strings.Split(string(template), "\n") {
		if !strings.HasPrefix(line, "user ") {
			continue
		}
		line = strings.ReplaceAll(line, "{{ name }}", name)
		line = strings.ReplaceAll(line, "{{ yak_runner_redis_passwords[name] | hash('sha256') }}", fmt.Sprintf("%x", sha256.Sum256([]byte(password))))
		if strings.Contains(line, "{{") {
			t.Fatalf("the user line has a value this test does not fill in: %s", line)
		}
		return line
	}
	t.Fatal("the template has no user line")
	return ""
}

// startRedisWithRunnerUser starts a real Redis with that user and returns its address and a client of the default user.
func startRedisWithRunnerUser(t *testing.T, user string) (string, *redis.Client) {
	t.Helper()
	program, err := exec.LookPath("redis-server")
	if err != nil {
		t.Skip("redis-server is not installed")
	}
	// Redis before 7.2 has no CLIENT SETINFO and refuses a rule that names it.
	if version, err := exec.Command(program, "--version").Output(); err != nil {
		t.Fatal(err)
	} else if strings.Contains(string(version), "v=7.0.") {
		user = strings.Replace(user, " +client|setinfo", "", 1)
	}
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	address := listener.Addr().(*net.TCPAddr)
	_ = listener.Close()

	output := &lockedBuffer{}
	server := exec.Command(program, "-", "--bind", "127.0.0.1", "--port", fmt.Sprint(address.Port), "--save", "", "--dir", t.TempDir())
	server.Stdin = strings.NewReader("requirepass main\n" + user + "\n")
	server.Stdout, server.Stderr = output, output
	if err := server.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_ = server.Process.Kill()
		_ = server.Wait()
	})
	admin := redis.NewClient(&redis.Options{Addr: address.String(), Password: "main"})
	t.Cleanup(func() { _ = admin.Close() })
	for deadline := time.Now().Add(5 * time.Second); admin.Ping(context.Background()).Err() != nil; time.Sleep(20 * time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatalf("Redis did not start: %s", strings.Join(output.Lines(), "\n"))
		}
	}
	return address.String(), admin
}

// A runner's broker may only do what the user rule of roles/redis allows. A new command in the broker
// shows up here as a refusal in the ACL log.
func TestARunnerBrokerNeedsNoMoreThanItsRedisUser(t *testing.T) {
	address, admin := startRedisWithRunnerUser(t, runnerRedisUser(t, "runner-1", "secret"))
	ctx := context.Background()
	const channels, containers = "broker:channels@runner-1", "broker:containers@runner-1"
	// A cleanup, so a wait that times out also says which command Redis refused.
	t.Cleanup(func() {
		refused, err := admin.ACLLog(ctx, 100).Result()
		if err != nil {
			t.Error(err)
		}
		for _, entry := range refused {
			t.Errorf("Redis refused the broker %s: %s", entry.Reason, entry.Object)
		}
	})

	// A channel and a command an earlier broker left, so the startup cleanup runs too.
	admin.SAdd(ctx, channels, "threads:1")
	admin.HSet(ctx, containers, "threads:1", "c0")
	admin.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in@runner-1", Values: map[string]any{"command": "old"}})

	client := newRedisClient(address, "runner-1", "secret")
	t.Cleanup(func() { _ = client.Close() })
	spawner := &fakeSpawner{}
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), WithServer("runner-1"))
	run, cancel := context.WithCancel(ctx)
	done := make(chan error, 1)
	go func() { done <- broker.Run(run) }()
	t.Cleanup(cancel)

	outHas := func(text string) func() bool {
		return func() bool {
			for _, entry := range admin.XRange(ctx, "threads:1:out@runner-1", "-", "+").Val() {
				if line, _ := entry.Values["line"].(string); strings.Contains(line, text) {
					return true
				}
			}
			return false
		}
	}
	send := func(command string) {
		admin.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in@runner-1", Values: map[string]any{"command": command}})
	}
	waitFor(t, outHas("broker.restarted"))
	waitFor(t, func() bool {
		return admin.Exists(ctx, "broker:alive@runner-1", "broker:host@runner-1").Val() == 2
	})

	send(fmt.Sprintf(serverStartCommand, "c1"))
	waitFor(t, func() bool { return startedCount(spawner) == 1 })
	spawner.process(0).Emit("a line of the runner")
	waitFor(t, outHas("a line of the runner"))
	waitFor(t, func() bool {
		return admin.HGet(ctx, containers, "threads:1").Val() == "c1" && admin.XLen(ctx, "threads:1:in@runner-1").Val() == 0
	})

	// The app deletes the stream of a channel it registers again, and the group goes with it.
	admin.Del(ctx, "threads:1:in@runner-1")
	send(`{"type":"kill"}`)
	waitFor(t, outHas("broker.kill_done"))

	admin.SRem(ctx, channels, "threads:1")
	waitFor(t, func() bool {
		return admin.Exists(ctx, "threads:1:in@runner-1", "threads:1:out@runner-1").Val() == 0 && !admin.HExists(ctx, containers, "threads:1").Val()
	})
	cancel()
	if err := <-done; err != nil {
		t.Fatal(err)
	}

}

// A key of another type under a channel's name would break the app's one read over all channels.
func TestARunnersRedisUserCannotWriteOtherTypesOrOtherKeys(t *testing.T) {
	address, _ := startRedisWithRunnerUser(t, runnerRedisUser(t, "runner-1", "secret"))
	ctx := context.Background()
	client := newRedisClient(address, "runner-1", "secret")
	t.Cleanup(func() { _ = client.Close() })
	entry := func(stream string) error {
		return client.XAdd(ctx, &redis.XAddArgs{Stream: stream, Values: map[string]any{"line": "x"}}).Err()
	}

	if err := entry("threads:5:out@runner-1"); err != nil {
		t.Fatal(err)
	}
	for name, err := range map[string]error{
		"SET on a stream key":       client.Set(ctx, "threads:5:out@runner-1", "x", 0).Err(),
		"SET on a new stream key":   client.Set(ctx, "runs:5:out@runner-1", "x", 0).Err(),
		"HSET on a stream key":      client.HSet(ctx, "threads:6:out@runner-1", "a", "b").Err(),
		"XADD on the host reading":  entry("broker:host@runner-1"),
		"XADD on the channel set":   entry("broker:channels@runner-1"),
		"another runner":            entry("threads:5:out@runner-10"),
		"a key of the main server":  entry("threads:5:out"),
		"the main server's reading": client.Set(ctx, "broker:host", "x", 0).Err(),
	} {
		if err == nil || !strings.HasPrefix(err.Error(), "NOPERM") {
			t.Errorf("%s: want a refusal, got %v", name, err)
		}
	}
}
