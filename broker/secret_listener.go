package main

import (
	"bufio"
	"net"
	"sync"
	"time"
)

const (
	tlsHandshakeByte = 0x16
	firstByteTimeout = 10 * time.Second
)

// splitListener serves two protocols on one port, because the port of the auth
// proxy is the only one a sandbox may reach on the host. A connection that opens
// with a TLS handshake goes to encrypted, any other one to plain.
func splitListener(source net.Listener) (plain, encrypted *branchListener) {
	stop := sync.OnceFunc(func() { _ = source.Close() })
	plain = &branchListener{address: source.Addr(), connections: make(chan net.Conn), done: make(chan struct{}), closeSource: stop}
	encrypted = &branchListener{address: source.Addr(), connections: make(chan net.Conn), done: make(chan struct{}), closeSource: func() {}}
	go func() {
		defer plain.end()
		defer encrypted.end()
		for {
			connection, err := source.Accept()
			if temporary, ok := err.(net.Error); ok && temporary.Temporary() {
				time.Sleep(50 * time.Millisecond)
				continue
			}
			if err != nil {
				return
			}
			go func() {
				reader := bufio.NewReader(connection)
				_ = connection.SetReadDeadline(time.Now().Add(firstByteTimeout))
				first, err := reader.Peek(1)
				if err != nil {
					_ = connection.Close()
					return
				}
				_ = connection.SetReadDeadline(time.Time{})
				target := plain
				if first[0] == tlsHandshakeByte {
					target = encrypted
				}
				target.offer(&peekedConnection{Conn: connection, reader: reader})
			}()
		}
	}()
	return plain, encrypted
}

// peekedConnection gives back the byte that was read to choose the branch.
type peekedConnection struct {
	net.Conn
	reader *bufio.Reader
}

func (c *peekedConnection) Read(into []byte) (int, error) { return c.reader.Read(into) }

type branchListener struct {
	address     net.Addr
	connections chan net.Conn
	done        chan struct{}
	closeSource func()
	once        sync.Once
}

func (l *branchListener) offer(connection net.Conn) {
	select {
	case l.connections <- connection:
	case <-l.done:
		_ = connection.Close()
	}
}

func (l *branchListener) Accept() (net.Conn, error) {
	select {
	case connection := <-l.connections:
		return connection, nil
	case <-l.done:
		return nil, net.ErrClosed
	}
}

func (l *branchListener) end() { l.once.Do(func() { close(l.done) }) }

func (l *branchListener) Close() error {
	l.end()
	l.closeSource()
	return nil
}

func (l *branchListener) Addr() net.Addr { return l.address }
