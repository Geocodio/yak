package main

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"os"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/redis/go-redis/v9"
)

const (
	channelsKey   = "broker:channels"
	heartbeatKey  = "broker:alive"
	containersKey = "broker:containers"
	groupName     = "broker"
	// outStreamMaxLength caps a channel's out stream even when nobody acknowledges it.
	outStreamMaxLength = 200000
	// recentOutEntries is how many entries a restarted broker reads to find the newest numbers.
	recentOutEntries = 20
	recentReadLimit  = 30 * time.Second
	recentReadTries  = 3
)

type command struct {
	Type      string          `json:"type"`
	Container string          `json:"container"`
	UID       int             `json:"uid"`
	Cwd       string          `json:"cwd"`
	Start     json.RawMessage `json:"start"`
	// CredentialsPath is the host path of the mounted .credentials.json to check before starting.
	CredentialsPath string `json:"credentials_path"`
	UUID            string `json:"uuid"`
	Text            string `json:"text"`
	Priority        string `json:"priority"`
	Model           string `json:"model"`
	// Effort is a pointer so a JSON null (reset to the model default) reaches the runner as null.
	Effort  *string `json:"effort"`
	CallID  string  `json:"call_id"`
	IsError bool    `json:"is_error"`
	Content string  `json:"content"`
	// ID, Answers and Message carry answer_question and decline_question to the runner's question bridge.
	ID      string          `json:"id"`
	Answers json.RawMessage `json:"answers"`
	Message string          `json:"message"`
	// TaskID names the background agent that stop_agent stops.
	TaskID string `json:"taskId"`
}

type userMessage struct {
	Type     string `json:"type"`
	UUID     string `json:"uuid"`
	Text     string `json:"text"`
	Priority string `json:"priority,omitempty"`
}

type toolResult struct {
	Type    string `json:"type"`
	CallID  string `json:"call_id"`
	IsError bool   `json:"is_error"`
	Content string `json:"content"`
}

// channelState is the broker's view of one channel. emitMu orders sequence
// assignment together with the write so entries land in sequence order. mu
// guards the fields below for short memory work only and is never held during
// a Redis call.
type channelState struct {
	name      string
	emitMu    sync.Mutex
	mu        sync.Mutex
	container string
	// placeholder is the auth proxy placeholder of the current runner, revoked when it ends.
	placeholder string
	generation  int
	sequence    int
	process     Process
	// forgotten is closed when forget begins: the channel's lines are no longer wanted, so appends stop.
	forgotten chan struct{}
	// forgetting is set under Broker.mu while forget cleans the channel up; refresh skips it.
	forgetting bool
}

type Broker struct {
	redis    *redis.Client
	spawner  Spawner
	revoker  PlaceholderRevoker
	logger   *slog.Logger
	consumer string
	// suffix ends every Redis key, so brokers on one Redis share none. Empty without a server name.
	suffix string

	exposure ExposureChecker

	// stopping is closed when the context given to Run ends.
	stopping chan struct{}
	// gaveUp is set when a last try after stopping failed; appends then return at once.
	gaveUp atomic.Bool
	// stopWait is how long Run waits for its goroutines after killing the runners. A running Redis call
	// cannot be cancelled, so a long append try could otherwise hold the shutdown past the service's limit.
	// A heartbeat write in flight (5 s), killAll (20 s) and stopWait (4 s) stay under the 30 s systemd allows.
	stopWait time.Duration
	// wakeReadCount is the COUNT of the blocking read that only wakes a reader.
	wakeReadCount int64
	// forgetWait is how long forget waits for the runner to end, and forgetRetryWait the pause between
	// tries of its last check and delete while Redis does not answer.
	forgetWait, forgetRetryWait time.Duration
	// firstWait and longestWait bound the backoff between append tries.
	firstWait, longestWait time.Duration
	// hostEvery and hostExpiry set how often broker:host is written and how long it lives.
	// poolEvery and poolLimit set how often the storage pool is read and how long a read may take.
	hostEvery, hostExpiry, poolEvery, poolLimit time.Duration
	hostWarnMu                                  sync.Mutex
	hostWarnedAt                                time.Time

	mu       sync.Mutex
	channels map[string]*channelState
	// restartPending holds the channels whose numbers could not be read at startup; refresh announces them later.
	restartPending map[string]bool
	wg             sync.WaitGroup
	capMu          sync.Mutex
	cap            *restartCap
}

// Option customizes a Broker.
type Option func(*Broker)

// WithExposureChecker sets the credential exposure check run before every runner start.
func WithExposureChecker(checker ExposureChecker) Option {
	return func(b *Broker) { b.exposure = checker }
}

// WithServer gives the broker a server name; every key it uses ends in "@name".
func WithServer(name string) Option {
	return func(b *Broker) {
		if name != "" {
			b.suffix = "@" + name
		}
	}
}

// key returns the Redis key of base for this broker's server.
func (b *Broker) key(base string) string { return base + b.suffix }

// WithRestartCap sets the runner restart cap per channel.
func WithRestartCap(limit int, window time.Duration, now func() time.Time) Option {
	return func(b *Broker) {
		b.cap.limit, b.cap.window, b.cap.now = limit, window, now
	}
}

// New builds a broker. A nil revoker revokes nothing.
func New(client *redis.Client, spawner Spawner, revoker PlaceholderRevoker, logger *slog.Logger, options ...Option) *Broker {
	if revoker == nil {
		revoker = noopRevoker{}
	}
	hostname, _ := os.Hostname()
	b := &Broker{redis: client, spawner: spawner, revoker: revoker, logger: logger, consumer: hostname, channels: map[string]*channelState{}, restartPending: map[string]bool{}, cap: newRestartCap(), stopping: make(chan struct{}), firstWait: appendFirstWait, longestWait: appendLongestWait, hostEvery: 5 * time.Second, hostExpiry: 30 * time.Second, poolEvery: time.Minute, poolLimit: 5 * time.Second, stopWait: 4 * time.Second, wakeReadCount: 10, forgetWait: 30 * time.Second, forgetRetryWait: time.Second}
	for _, option := range options {
		option(b)
	}
	return b
}

// Run serves until the context ends, then kills every runner (their pipes
// die with the broker) and returns nil.
func (b *Broker) Run(ctx context.Context) error {
	context.AfterFunc(ctx, func() { close(b.stopping) })
	if err := b.startup(ctx); err != nil {
		return err
	}
	if b.suffix != "" {
		b.wg.Add(1)
		go func() {
			defer b.wg.Done()
			b.publishHostReadings(ctx, hostFiles{}, incusPool)
		}()
	}
	ticker := time.NewTicker(time.Second)
	defer ticker.Stop()
	for {
		b.redis.Set(ctx, b.key(heartbeatKey), time.Now().Unix(), 15*time.Second)
		b.refresh(ctx, "0")
		select {
		case <-ctx.Done():
			b.killAll()
			drained := make(chan struct{})
			go func() { b.wg.Wait(); close(drained) }()
			select {
			case <-drained:
			case <-time.After(b.stopWait):
				b.logger.Warn("goroutines still running after the stop wait, exiting anyway")
			}
			return nil
		case <-ticker.C:
		}
	}
}

// startup skips every command written before this broker started, kills the
// runners an earlier broker left behind and announces itself on each channel.
func (b *Broker) startup(ctx context.Context) error {
	names, err := b.redis.SMembers(ctx, b.key(channelsKey)).Result()
	if err != nil {
		return err
	}
	cleaned := map[string]bool{}
	for _, name := range names {
		state, ok := b.watch(ctx, name, "$")
		if state.container != "" && !cleaned[state.container] {
			cleaned[state.container] = true
			if err := b.spawner.KillAllRunners(ctx, state.container); err != nil {
				b.logger.Warn("startup kill failed", "container", state.container, "error", err)
			}
		}
		if ok {
			b.emitBroker(state, "broker.restarted", nil)
		} else {
			// refresh serves the channel as soon as its numbers can be read, and announces the restart then.
			b.mu.Lock()
			b.restartPending[name] = true
			b.mu.Unlock()
		}
	}
	return nil
}

// refresh starts a reader for every channel that is not watched yet. A new
// channel's group starts at 0 so a command written before the group existed
// is still read.
func (b *Broker) refresh(ctx context.Context, groupStart string) {
	names, err := b.redis.SMembers(ctx, b.key(channelsKey)).Result()
	if err != nil {
		if ctx.Err() == nil {
			b.logger.Warn("read channels failed", "error", err)
		}
		return
	}
	for _, name := range names {
		b.mu.Lock()
		_, known := b.channels[name]
		pending := b.restartPending[name]
		b.mu.Unlock()
		if known {
			continue
		}
		start := groupStart
		if pending {
			start = "$"
		}
		state, ok := b.watch(ctx, name, start)
		if ok && pending {
			b.mu.Lock()
			delete(b.restartPending, name)
			b.mu.Unlock()
			b.emitBroker(state, "broker.restarted", nil)
		}
	}
}

// watch starts the reader of a channel and reports whether it did. It does not when the channel's
// numbers cannot be read yet: announcing the channel from 0 would make the app drop everything it writes.
func (b *Broker) watch(ctx context.Context, name string, groupStart string) (*channelState, bool) {
	in := b.key(name + ":in")
	state := &channelState{name: name, forgotten: make(chan struct{})}
	state.container, _ = b.redis.HGet(ctx, b.key(containersKey), name).Result()
	var ok bool
	if state.generation, state.sequence, ok = b.lastNumbers(ctx, name); !ok {
		return state, false
	}
	// The group is created after the slow read above, so what it skips is skipped right before serving starts.
	err := b.redis.XGroupCreateMkStream(ctx, in, groupName, groupStart).Err()
	if err != nil && !strings.Contains(err.Error(), "BUSYGROUP") {
		b.logger.Warn("create group failed", "channel", name, "error", err)
	}
	if groupStart == "$" {
		b.skipBacklog(ctx, in)
	}
	b.mu.Lock()
	b.channels[name] = state
	b.mu.Unlock()

	b.wg.Add(1)
	go func() {
		defer b.wg.Done()
		b.readCommands(ctx, state)
	}()
	return state, true
}

// lastNumbers returns the highest generation and sequence among the newest out entries, where a
// restarted broker continues. A late copy of a timed-out line can sit after newer ones. Entries are read
// one at a time, newest first, because a line may have 8 MiB. The numbers are in order once an entry's
// sequence is one lower than the highest seen, which takes two reads normally. A late copy or a dropped
// line leaves a gap, and only then does it read on, up to 20 entries. It reports false when nothing could
// be read: going on from 0 would make the app drop every line.
func (b *Broker) lastNumbers(ctx context.Context, name string) (generation, sequence int, ok bool) {
	end := "+"
	for seen := 0; seen < recentOutEntries; seen++ {
		entries, err := b.newestOutEntryBefore(ctx, name, end)
		if err != nil {
			if ctx.Err() != nil {
				return generation, sequence, false
			}
			b.logger.Error("read last out entries failed", "channel", name, "error", err)
			return generation, sequence, seen > 0 || !isWorthRetrying(err)
		}
		if len(entries) == 0 {
			break
		}
		end = "(" + entries[0].ID
		entryGeneration, entrySequence := toInt(entries[0].Values["generation"]), toInt(entries[0].Values["sequence"])
		inOrder := seen > 0 && entrySequence+1 == sequence
		if entryGeneration > generation || entryGeneration == generation && entrySequence > sequence {
			generation, sequence = entryGeneration, entrySequence
		}
		if inOrder {
			break
		}
	}
	return generation, sequence, true
}

// newestOutEntryBefore reads the newest out entry below the exclusive end id. A network error is
// repeated after a second, up to three tries; an entry may be large, so one try may take 30 seconds.
func (b *Broker) newestOutEntryBefore(ctx context.Context, name, end string) ([]redis.XMessage, error) {
	for attempt := 1; ; attempt++ {
		readCtx, cancel := context.WithTimeout(ctx, recentReadLimit)
		entries, err := b.redis.WithTimeout(recentReadLimit).XRevRangeN(readCtx, b.key(name+":out"), end, "-", 1).Result()
		cancel()
		if err == nil || !isWorthRetrying(err) || attempt == recentReadTries || ctx.Err() != nil {
			return entries, err
		}
		b.logger.Warn("read last out entries failed, retrying", "channel", name, "error", err)
		select {
		case <-time.After(time.Second):
		case <-ctx.Done():
		}
	}
}

// skipBacklog moves the group past every command already in the stream and
// deletes those commands. The group moves to the last existing id, not to
// "$", so a command written during startup is neither skipped nor left behind.
func (b *Broker) skipBacklog(ctx context.Context, in string) {
	last, err := b.redis.XRevRangeN(ctx, in, "+", "-", 1).Result()
	if err != nil || len(last) == 0 {
		if err != nil {
			b.logger.Warn("read backlog failed", "stream", in, "error", err)
		}
		return
	}
	if err := b.redis.XGroupSetID(ctx, in, groupName, last[0].ID).Err(); err != nil {
		b.logger.Warn("move group past backlog failed", "stream", in, "error", err)
	}
	entries, err := b.redis.XRange(ctx, in, "-", last[0].ID).Result()
	if err != nil {
		b.logger.Warn("list backlog failed", "stream", in, "error", err)
		return
	}
	for _, entry := range entries {
		if err := b.redis.XDel(ctx, in, entry.ID).Err(); err != nil {
			b.logger.Warn("delete skipped entry failed", "stream", in, "id", entry.ID, "error", err)
		}
	}
}

const (
	groupReadLimit   = 3 * time.Second
	finishLimit      = 2 * time.Second
	pendingReadLimit = 100
)

// readGroup reads this consumer's entries of an inbound stream: position "0"
// lists the pending ones at once, ">" waits up to block for new ones. The
// deadline interrupts a call that a dropped link left hanging.
func (b *Broker) readGroup(ctx context.Context, in, position string, block time.Duration) ([]redis.XMessage, error) {
	ctx, cancel := context.WithTimeout(ctx, groupReadLimit)
	defer cancel()
	count := b.wakeReadCount
	if position == "0" {
		count, block = pendingReadLimit, -1
	}
	streams, err := b.redis.XReadGroup(ctx, &redis.XReadGroupArgs{
		Group: groupName, Consumer: b.consumer, Streams: []string{in, position}, Count: count, Block: block,
	}).Result()
	if err != nil || len(streams) == 0 {
		return nil, err
	}
	return streams[0].Messages, nil
}

// finish acknowledges and deletes a processed inbound entry. Entries never
// outlive their processing, whether or not they parsed. It also works right
// after the stop signal, and returns the error of a failed acknowledgement.
func (b *Broker) finish(ctx context.Context, state *channelState, id string) error {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), finishLimit)
	defer cancel()
	in := b.key(state.name + ":in")
	ackErr := b.redis.XAck(ctx, in, groupName, id).Err()
	if ackErr != nil {
		b.logger.Warn("ack failed", "channel", state.name, "id", id, "error", ackErr)
	}
	if err := b.redis.XDel(ctx, in, id).Err(); err != nil {
		b.logger.Warn("delete failed", "channel", state.name, "id", id, "error", err)
	}
	return ackErr
}

// readCommands handles only what the read of the pending list returns, in order.
// A reply lost on the link leaves entries pending, and go-redis repeats a failed
// read by itself, so a repeated blocking read returns the next entry while the
// lost one waits. That read therefore only wakes the loop; the next round's pending
// read returns everything in order. handled holds the ids handled but not yet acknowledged,
// so a command never reaches the runner twice.
func (b *Broker) readCommands(ctx context.Context, state *channelState) {
	in := b.key(state.name + ":in")
	handled := map[string]bool{}
	for ctx.Err() == nil {
		if member, err := b.redis.SIsMember(ctx, b.key(channelsKey), state.name).Result(); err == nil && !member {
			b.forget(ctx, state)
			return
		}
		pending, err := b.readGroup(ctx, in, "0", 0)
		if err == nil {
			b.process(ctx, state, pending, handled)
			if len(pending) < pendingReadLimit {
				present := map[string]bool{}
				for _, message := range pending {
					present[message.ID] = true
				}
				for id := range handled {
					if !present[id] {
						delete(handled, id)
					}
				}
			}
			_, err = b.readGroup(ctx, in, ">", time.Second)
		}
		if err != nil && strings.HasPrefix(err.Error(), "NOGROUP") {
			// PHP deleted the stream and registered the channel again: the group is gone with it.
			err = b.redis.XGroupCreateMkStream(ctx, in, groupName, "0").Err()
			if err == nil || strings.Contains(err.Error(), "BUSYGROUP") {
				continue
			}
		}
		if err != nil && err != redis.Nil && ctx.Err() == nil {
			b.logger.Warn("read commands failed", "channel", state.name, "error", err)
			select {
			case <-time.After(time.Second):
			case <-ctx.Done():
			}
		}
	}
}

// process handles each entry once and finishes it. An entry whose content was
// deleted has no fields and is only acknowledged. After the stop signal it leaves
// the rest of the batch, which skipBacklog deletes at the next start.
func (b *Broker) process(ctx context.Context, state *channelState, messages []redis.XMessage, handled map[string]bool) {
	for _, message := range messages {
		if ctx.Err() != nil {
			return
		}
		if len(message.Values) > 0 && !handled[message.ID] {
			b.handle(ctx, state, message)
		}
		if b.finish(ctx, state, message.ID) != nil {
			handled[message.ID] = true
		} else {
			delete(handled, message.ID)
		}
	}
}

// forget drops a channel that PHP removed from the live set. Once its runner has
// exited, the channel's streams are deleted: a finished channel keeps no transcript in Redis.
// The state stays in b.channels, marked forgetting, until cleanup ends, so refresh cannot start
// a second state for the name and the deletes below never hit a newer state's streams. A channel
// PHP registers again meanwhile is picked up by the next refresh after cleanup.
func (b *Broker) forget(ctx context.Context, state *channelState) {
	b.mu.Lock()
	state.forgetting = true
	b.mu.Unlock()
	close(state.forgotten)
	defer func() {
		b.mu.Lock()
		delete(b.channels, state.name)
		b.mu.Unlock()
	}()

	b.kill(ctx, state)
	b.capMu.Lock()
	delete(b.cap.starts, state.name)
	b.capMu.Unlock()

	isRunning := func() bool {
		state.mu.Lock()
		defer state.mu.Unlock()
		return state.process != nil
	}
	for deadline := time.Now().Add(b.forgetWait); time.Now().Before(deadline) && ctx.Err() == nil && isRunning(); time.Sleep(50 * time.Millisecond) {
	}
	if isRunning() {
		b.logger.Warn("runner still running after forget wait, keeping channel streams", "channel", state.name)
		b.kill(context.Background(), state)
		return
	}
	for !b.deleteIfStillRemoved(state) {
		select {
		case <-time.After(b.forgetRetryWait):
		case <-ctx.Done():
			return
		}
	}
}

// deleteIfStillRemoved repeats the membership check and deletes the channel's keys unless PHP registered
// the channel again. It reports false when Redis did not answer and the try is worth repeating.
func (b *Broker) deleteIfStillRemoved(state *channelState) bool {
	ctx, cancel := context.WithTimeout(context.Background(), appendTryLimit)
	defer cancel()
	member, err := b.redis.SIsMember(ctx, b.key(channelsKey), state.name).Result()
	if err == nil && !member {
		err = b.redis.Del(ctx, b.key(state.name+":in"), b.key(state.name+":out"), b.key(state.name+":dead")).Err()
	}
	if err == nil && !member {
		err = b.redis.HDel(ctx, b.key(containersKey), state.name).Err()
	}
	if err != nil {
		b.logger.Warn("delete channel streams failed", "channel", state.name, "error", err)
	}
	return err == nil || !isWorthRetrying(err)
}

func (b *Broker) handle(ctx context.Context, state *channelState, message redis.XMessage) {
	raw, _ := message.Values["command"].(string)
	var cmd command
	if err := json.Unmarshal([]byte(raw), &cmd); err != nil {
		b.logger.Warn("bad command", "channel", state.name, "error", err)
		return
	}
	if cmd.Type == "start_runner" {
		b.startRunner(ctx, state, cmd)
	} else {
		b.dispatch(ctx, state, cmd)
	}
}

// refuseStart counts the refused start as a generation and reports why.
func (b *Broker) refuseStart(state *channelState, reason string) {
	state.mu.Lock()
	state.generation++
	generation := state.generation
	state.mu.Unlock()
	b.logger.Warn("start refused", "channel", state.name, "reason", reason)
	b.emitBroker(state, "broker.start_refused", map[string]any{"reason": reason, "generation": generation})
}

func (b *Broker) startRunner(ctx context.Context, state *channelState, cmd command) {
	path := cmd.CredentialsPath
	if path == "" {
		path = os.Getenv("YAK_BROKER_CREDENTIALS_FILE")
	}
	if path != "" && b.exposure != nil && b.exposure.Check(path) != nil {
		b.refuseStart(state, "credential_exposure")
		return
	}
	b.capMu.Lock()
	allowed := b.cap.allow(state.name)
	b.capMu.Unlock()
	if !allowed {
		b.refuseStart(state, "restart_cap")
		return
	}
	b.kill(ctx, state)
	if cmd.Container != "" && cmd.Container != state.container {
		state.container = cmd.Container
		writeCtx, cancel := context.WithTimeout(context.WithoutCancel(ctx), finishLimit)
		defer cancel()
		b.redis.HSet(writeCtx, b.key(containersKey), state.name, cmd.Container)
	}
	if err := b.spawner.KillRunner(ctx, state.container, state.name); err != nil {
		b.logger.Warn("kill before start failed", "channel", state.name, "error", err)
	}
	start := append([]byte(nil), cmd.Start...)
	state.mu.Lock()
	state.generation++
	generation := state.generation
	state.mu.Unlock()
	process, err := b.spawner.Start(ctx, state.container, cmd.UID, cmd.Cwd, state.name)
	if err != nil {
		b.logger.Error("start runner failed", "channel", state.name, "error", err)
		b.emitBroker(state, "broker.runner_exited", map[string]any{"generation": generation, "exit_code": -1})
		return
	}
	state.mu.Lock()
	state.process = process
	state.placeholder = placeholderOf(cmd.Start)
	state.mu.Unlock()

	_, err = process.Stdin().Write(append(start, '\n'))
	if err != nil {
		b.logger.Warn("write start line failed", "channel", state.name, "error", err)
	}
	b.emitBroker(state, "broker.runner_started", map[string]any{"generation": generation})
	b.wg.Add(1)
	go func() {
		defer b.wg.Done()
		b.pump(state, process, generation)
	}()
}

// placeholderOf reads the auth proxy placeholder out of a start line.
func placeholderOf(start json.RawMessage) string {
	var line struct {
		Placeholder string `json:"placeholder"`
	}
	_ = json.Unmarshal(start, &line)
	return line.Placeholder
}

// revoke forgets the proxy's cached credential of the runner that just ended or was killed.
func (b *Broker) revoke(state *channelState) {
	state.mu.Lock()
	placeholder := state.placeholder
	state.placeholder = ""
	state.mu.Unlock()
	b.revoker.Revoke(placeholder)
}

// pump copies runner stdout to the out stream, then reports the exit.
func (b *Broker) pump(state *channelState, process Process, generation int) {
	readLines(process.Stdout(),
		func(line []byte) { b.emitLine(state, generation, string(line), false) },
		func(bytes int) {
			b.emitLine(state, generation, `{"type":"broker.line_dropped","bytes":`+strconv.Itoa(bytes)+`}`, true)
		})
	code, _ := process.Wait()
	b.emitBroker(state, "broker.runner_exited", map[string]any{"generation": generation, "exit_code": code})
	state.mu.Lock()
	ended := state.process == process
	if ended {
		state.process = nil
	}
	state.mu.Unlock()
	if ended {
		b.revoke(state)
	}
}

func (b *Broker) dispatch(ctx context.Context, state *channelState, cmd command) {
	switch cmd.Type {
	case "turn", "steer":
		if !b.write(state, userMessage{Type: "user", UUID: cmd.UUID, Text: cmd.Text, Priority: cmd.Priority}) {
			b.emitBroker(state, "broker.no_runner", map[string]any{"uuid": cmd.UUID})
		}
	case "tool_result":
		if !b.write(state, toolResult{Type: "tool_result", CallID: cmd.CallID, IsError: cmd.IsError, Content: cmd.Content}) {
			b.emitBroker(state, "broker.no_runner", map[string]any{"call_id": cmd.CallID})
		}
	case "interrupt":
		b.write(state, map[string]string{"type": "interrupt"})
	case "stop_agent":
		b.write(state, map[string]string{"type": "stop_agent", "taskId": cmd.TaskID})
	case "end":
		b.write(state, map[string]string{"type": "end"})
	case "set_model":
		b.write(state, map[string]string{"type": "set_model", "model": cmd.Model})
	case "set_effort":
		b.write(state, map[string]any{"type": "set_effort", "effort": cmd.Effort})
	case "answer_question":
		b.write(state, map[string]any{"type": "answer_question", "id": cmd.ID, "answers": cmd.Answers})
	case "decline_question":
		b.write(state, map[string]any{"type": "decline_question", "id": cmd.ID, "message": cmd.Message})
	case "kill":
		b.kill(ctx, state)
		state.mu.Lock()
		generation := state.generation
		state.mu.Unlock()
		b.emitBroker(state, "broker.kill_done", map[string]any{"generation": generation})
	default:
		b.logger.Warn("unknown command", "channel", state.name, "type", cmd.Type)
	}
}

// write sends one JSON line to the runner and reports whether a runner took it.
func (b *Broker) write(state *channelState, message any) bool {
	encoded, _ := json.Marshal(message)
	state.mu.Lock()
	process := state.process
	state.mu.Unlock()
	if process == nil {
		return false
	}
	if _, err := process.Stdin().Write(append(encoded, '\n')); err != nil {
		b.logger.Warn("write to runner failed", "channel", state.name, "error", err)
		return false
	}
	return true
}

// kill kills the runner's process group inside the container.
func (b *Broker) kill(ctx context.Context, state *channelState) {
	state.mu.Lock()
	process := state.process
	state.mu.Unlock()
	if process == nil || state.container == "" {
		return
	}
	b.revoke(state)
	if err := b.spawner.KillRunner(ctx, state.container, state.name); err != nil {
		b.logger.Warn("kill failed", "channel", state.name, "error", err)
	}
	_ = process.Stdin().Close()
}

func (b *Broker) killAll() {
	b.mu.Lock()
	states := make([]*channelState, 0, len(b.channels))
	for _, state := range b.channels {
		states = append(states, state)
	}
	b.mu.Unlock()
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	for _, state := range states {
		b.kill(ctx, state)
	}
}

// emitBroker appends a broker-originated line `{"type":lineType,...fields}`.
// A "generation" field also stamps the entry; otherwise the current generation does.
func (b *Broker) emitBroker(state *channelState, lineType string, fields map[string]any) {
	state.mu.Lock()
	generation := state.generation
	state.mu.Unlock()
	if value, ok := fields["generation"].(int); ok {
		generation = value
	}
	typeJSON, _ := json.Marshal(lineType)
	line := `{"type":` + string(typeJSON) + `}`
	if len(fields) > 0 {
		body, _ := json.Marshal(fields)
		line = `{"type":` + string(typeJSON) + `,` + string(body[1:])
	}
	b.emitLine(state, generation, line, true)
}

// emitLine appends one line to the out stream. The origin field is set only on
// the broker's own lines; a runner cannot write stream fields, only the line body,
// so the thread driver trusts the field and never the body's claims.
func (b *Broker) emitLine(state *channelState, generation int, line string, fromBroker bool) {
	state.emitMu.Lock()
	defer state.emitMu.Unlock()
	state.mu.Lock()
	state.sequence++
	sequence := state.sequence
	state.mu.Unlock()
	values := map[string]any{"generation": generation, "sequence": sequence, "line": line}
	if fromBroker {
		values["origin"] = "broker"
	}
	if err := b.appendUntilTaken(state.forgotten, b.key(state.name+":out"), values); err != nil && !errors.Is(err, errForgotten) {
		b.logger.Error("append out entry failed", "channel", state.name, "error", err)
	}
}

func toInt(value any) int {
	text, _ := value.(string)
	number, _ := strconv.Atoi(text)
	return number
}
