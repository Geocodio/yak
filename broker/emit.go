package main

import (
	"context"
	"errors"
	"strings"
	"time"

	"github.com/redis/go-redis/v9"
)

const (
	appendTryLimit     = 5 * time.Second
	appendBytesPerStep = 100_000
	appendLastTryLimit = 2 * time.Second
	appendFirstWait    = 100 * time.Millisecond
	appendLongestWait  = 2 * time.Second
	appendLogEvery     = 30 * time.Second
)

var errForgotten = errors.New("the channel was removed")

var errGaveUp = errors.New("redis did not answer while the broker was stopping")

// isWorthRetrying reports whether a failed append can succeed later: a network
// problem, or a Redis that is still loading. Any other reply means Redis is up
// and refuses the line (full, read-only, no permission), so waiting would only
// block the removal of a closed channel.
func isWorthRetrying(err error) bool {
	var reply redis.Error
	if !errors.As(err, &reply) {
		return true
	}
	return strings.HasPrefix(reply.Error(), "LOADING")
}

// tryLimit is how long one append try of a line may take: a long line needs
// longer on a slow link, so each 100 KB adds a second.
func tryLimit(line string) time.Duration {
	return appendTryLimit + time.Duration(len(line)/appendBytesPerStep)*time.Second
}

// isStopping reports whether the context given to Run has ended.
func (b *Broker) isStopping() bool {
	select {
	case <-b.stopping:
		return true
	default:
		return false
	}
}

// appendUntilTaken adds one entry to a stream and retries until Redis takes it,
// so a short outage loses no line. It stops at once when forgotten is closed.
// Once the broker stops, a line gets one last try of at most appendLastTryLimit.
// The first last try that fails sets gaveUp, and every later append returns at
// once, so a hanging Redis cannot hold the shutdown however many lines are waiting.
func (b *Broker) appendUntilTaken(forgotten <-chan struct{}, stream string, values map[string]any) error {
	line, _ := values["line"].(string)
	wait := b.firstWait
	var lastLogged time.Time
	for {
		select {
		case <-forgotten:
			return errForgotten
		default:
		}
		if b.gaveUp.Load() {
			return errGaveUp
		}
		stopping := b.isStopping()
		limit := tryLimit(line)
		if stopping {
			limit = appendLastTryLimit
		}
		ctx, cancel := context.WithTimeout(context.Background(), limit)
		// WithTimeout also sets the client's own read and write limits, which otherwise end a long try early.
		err := b.redis.WithTimeout(limit).XAdd(ctx, &redis.XAddArgs{Stream: stream, Values: values, MaxLen: outStreamMaxLength, Approx: true}).Err()
		cancel()
		if err == nil {
			return nil
		}
		if !isWorthRetrying(err) {
			return err
		}
		if stopping {
			b.gaveUp.Store(true)
			return err
		}
		if time.Since(lastLogged) >= appendLogEvery {
			lastLogged = time.Now()
			b.logger.Warn("append out entry failed, retrying", "stream", stream, "error", err)
		}
		timer := time.NewTimer(wait)
		select {
		case <-timer.C:
		case <-b.stopping:
			timer.Stop()
		case <-forgotten:
			timer.Stop()
		}
		wait = min(wait*2, b.longestWait)
	}
}
