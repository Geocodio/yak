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
	appendLastTryLimit = 2 * time.Second
	appendFirstWait    = 100 * time.Millisecond
	appendLongestWait  = 2 * time.Second
	appendLogEvery     = 30 * time.Second
)

// isWorthRetrying reports whether a failed append can succeed later: a network
// problem, or a Redis that is loading, out of memory or read-only. Any other
// reply from Redis stays the same on every try.
func isWorthRetrying(err error) bool {
	var reply redis.Error
	if !errors.As(err, &reply) {
		return true
	}
	message := reply.Error()
	return strings.HasPrefix(message, "LOADING") || strings.HasPrefix(message, "OOM") || strings.HasPrefix(message, "READONLY")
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
// so a short outage loses no line. Once the broker stops, a line gets one last
// try of at most appendLastTryLimit, so a dead Redis cannot hold the shutdown.
func (b *Broker) appendUntilTaken(stream string, values map[string]any) error {
	wait := appendFirstWait
	var lastLogged time.Time
	for {
		stopping := b.isStopping()
		limit := appendTryLimit
		if stopping {
			limit = appendLastTryLimit
		}
		ctx, cancel := context.WithTimeout(context.Background(), limit)
		err := b.redis.XAdd(ctx, &redis.XAddArgs{Stream: stream, Values: values, MaxLen: outStreamMaxLength, Approx: true}).Err()
		cancel()
		if err == nil {
			return nil
		}
		if stopping || !isWorthRetrying(err) {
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
		}
		wait = min(wait*2, appendLongestWait)
	}
}
