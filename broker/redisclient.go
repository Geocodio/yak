package main

import "github.com/redis/go-redis/v9"

// redisPoolSize is an upper limit: connections open only when they are needed.
const redisPoolSize = 1000

// newRedisClient honors a context deadline on a call already in flight, which
// the append retries rely on to bound a hanging Redis. Every channel holds a
// connection for its blocking read, and go-redis allows only 10 per CPU thread
// by default, so commands would wait for one when many threads are open.
func newRedisClient(address, user, password string) *redis.Client {
	return redis.NewClient(&redis.Options{Addr: address, Username: user, Password: password, ContextTimeoutEnabled: true, PoolSize: redisPoolSize})
}
