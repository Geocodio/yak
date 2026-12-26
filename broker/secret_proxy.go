package main

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"log/slog"
	"net"
	"net/http"
	"net/http/httputil"
	"net/netip"
	"strings"
	"sync"
	"syscall"
	"time"
)

const (
	secretPlaceholderPrefix = "yaksec-"
	// secretCacheTTL bounds how long a removed or paused key still works.
	secretCacheTTL = 5 * time.Second
)

// HostSecret is a key a sandbox may use on one website, and its stand-in.
type HostSecret struct {
	Placeholder string `json:"placeholder"`
	Value       string `json:"value"`
}

func (HostSecret) String() string { return "[redacted]" }

func (HostSecret) GoString() string { return "[redacted]" }

func (HostSecret) LogValue() slog.Value { return slog.StringValue("[redacted]") }

// SecretSource lists the keys the sandbox at containerIP may use on host now.
type SecretSource interface {
	Secrets(ctx context.Context, host, containerIP string) ([]HostSecret, error)
}

// ErrHostNotApproved means no person approved a key for this website in the
// thread of the sandbox.
var ErrHostNotApproved = errors.New("host not approved")

func (s SocketCredentialSource) Secrets(ctx context.Context, host, containerIP string) ([]HostSecret, error) {
	reply, err := s.exchange(ctx, struct {
		SecretHost  string `json:"secret_host"`
		ContainerIP string `json:"container_ip"`
	}{host, containerIP})
	if err != nil {
		return nil, err
	}
	var response struct {
		Secrets []HostSecret `json:"secrets"`
		Error   string       `json:"error"`
	}
	if json.Unmarshal(reply, &response) != nil {
		return nil, errors.New("secret reply is not valid JSON")
	}
	if response.Error == "unknown" {
		return nil, ErrHostNotApproved
	}
	if response.Error != "" {
		return nil, errors.New("credential service returned an error")
	}
	for _, secret := range response.Secrets {
		if !strings.HasPrefix(secret.Placeholder, secretPlaceholderPrefix) || secret.Value == "" {
			return nil, errors.New("secret reply is incomplete")
		}
	}
	return response.Secrets, nil
}

type secretCacheEntry struct {
	secrets []HostSecret
	expires time.Time
}

// SecretProxy ends the encrypted connection of a sandbox to an approved website,
// swaps stand-ins for real keys, and sends the request on. The website is the name
// in the TLS handshake and nothing else.
type SecretProxy struct {
	source    SecretSource
	authority *secretAuthority
	logger    *slog.Logger
	reverse   *httputil.ReverseProxy

	mu      sync.Mutex
	cache   map[[2]string]secretCacheEntry
	lookups map[[2]string]*secretLookup
}

type secretContextKey struct{}

func NewSecretProxy(source SecretSource, authority *secretAuthority, logger *slog.Logger) *SecretProxy {
	dialer := &net.Dialer{Timeout: 10 * time.Second, Control: refusePrivateAddress}
	transport := &http.Transport{
		DialContext:         dialer.DialContext,
		ForceAttemptHTTP2:   true,
		TLSHandshakeTimeout: 10 * time.Second,
		IdleConnTimeout:     90 * time.Second,
		MaxIdleConns:        100,
	}
	return newSecretProxy(source, authority, logger, transport)
}

func newSecretProxy(source SecretSource, authority *secretAuthority, logger *slog.Logger, transport http.RoundTripper) *SecretProxy {
	proxy := &SecretProxy{source: source, authority: authority, logger: logger, cache: map[[2]string]secretCacheEntry{}, lookups: map[[2]string]*secretLookup{}}
	proxy.reverse = &httputil.ReverseProxy{
		Rewrite: func(r *httputil.ProxyRequest) {
			r.Out.URL.Scheme = "https"
			r.Out.URL.Host = r.In.TLS.ServerName
			r.Out.Host = r.In.TLS.ServerName
			// The transport asks for gzip itself and unpacks it, so the answer can be cleaned.
			r.Out.Header.Del("Accept-Encoding")
			secrets, _ := r.In.Context().Value(secretContextKey{}).([]HostSecret)
			if len(secrets) > 0 {
				// Parts of an answer could each hold a piece of a key that no longer looks like one.
				r.Out.Header.Del("Range")
				r.Out.Header.Del("If-Range")
			}
			// ReverseProxy writes a query with a fault in it anew, which decodes an encoded stand-in. What goes
			// out is the query that was checked.
			r.Out.URL.RawQuery = r.In.URL.RawQuery
			swapRequest(r.Out, secrets)
		},
		Transport:      transport,
		FlushInterval:  -1,
		ErrorLog:       slog.NewLogLogger(discardHandler{}, slog.LevelWarn),
		ModifyResponse: cleanResponse,
		ErrorHandler: func(w http.ResponseWriter, r *http.Request, err error) {
			// The error can hold the address with a key in it, so only the website is logged.
			logger.Warn("request to an approved website failed", "host", r.TLS.ServerName)
			deny(w, http.StatusBadGateway, "Yak could not reach "+r.TLS.ServerName)
		},
	}
	return proxy
}

// discardHandler drops what net/http wants to log, which can hold an address with a key.
type discardHandler struct{ slog.Handler }

func (discardHandler) Enabled(context.Context, slog.Level) bool { return false }

func (discardHandler) Handle(context.Context, slog.Record) error { return nil }

func (p *SecretProxy) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	host := strings.ToLower(r.TLS.ServerName)
	named := strings.ToLower(r.Host)
	if name, port, err := net.SplitHostPort(named); err == nil && port == "443" {
		named = name
	}
	if host == "" || named != host {
		deny(w, http.StatusMisdirectedRequest, "The request names another website than its connection")
		return
	}
	ip, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		deny(w, http.StatusForbidden, "unreadable peer address")
		return
	}
	secrets, err := p.secretsFor(r.Context(), host, ip)
	if errors.Is(err, ErrHostNotApproved) {
		p.logger.Warn("website refused", "host", host, "peer", ip)
		deny(w, http.StatusForbidden, "No key of this thread is approved for "+host)
		return
	}
	if err != nil {
		// The text of a lookup error never holds a part of the reply.
		p.logger.Warn("secret lookup failed", "host", host, "error", err)
		deny(w, http.StatusServiceUnavailable, "Yak could not look up the key. Try again.")
		return
	}
	if len(secrets) > 0 && r.Header.Get("Upgrade") != "" {
		deny(w, http.StatusNotImplemented, "Yak cannot hide a key on a connection that leaves HTTP, such as a WebSocket. Ask for a key you can see if you need one")
		return
	}
	if len(secrets) > 0 && couldPublishPlaceholder(r) {
		deny(w, http.StatusForbidden, "Yak puts a key in the address of a request once, as a path or in a parameter such as key or token, and only when nothing else in the request signs in: another place could publish the key. Send the key in a header")
		return
	}
	probe := r.Clone(r.Context())
	swapRequest(probe, secrets)
	if presentsPlaceholder(probe) {
		deny(w, http.StatusForbidden, "Yak does not use this key here now: it was removed, it belongs to another website, or the person who approved it keeps it to their own messages")
		return
	}
	p.reverse.ServeHTTP(w, r.WithContext(context.WithValue(r.Context(), secretContextKey{}, secrets)))
}

// secretLookup is a question on its way to the app. Requests that need the same
// answer wait for it, so a burst opens the credential socket once.
type secretLookup struct {
	done    chan struct{}
	secrets []HostSecret
	err     error
}

func (p *SecretProxy) secretsFor(ctx context.Context, host, ip string) ([]HostSecret, error) {
	key := [2]string{host, ip}
	now := time.Now()
	p.mu.Lock()
	if entry, found := p.cache[key]; found && now.Before(entry.expires) {
		p.mu.Unlock()
		return entry.secrets, nil
	}
	if lookup, running := p.lookups[key]; running {
		p.mu.Unlock()
		select {
		case <-lookup.done:
			return lookup.secrets, lookup.err
		case <-ctx.Done():
			return nil, ctx.Err()
		}
	}
	lookup := &secretLookup{done: make(chan struct{})}
	p.lookups[key] = lookup
	p.mu.Unlock()

	// Others wait for this answer, also when the request that asked goes away.
	lookup.secrets, lookup.err = p.source.Secrets(context.WithoutCancel(ctx), host, ip)

	p.mu.Lock()
	defer p.mu.Unlock()
	defer close(lookup.done)
	delete(p.lookups, key)
	if lookup.err != nil {
		return nil, lookup.err
	}
	for existing, value := range p.cache {
		if !now.Before(value.expires) {
			delete(p.cache, existing)
		}
	}
	p.cache[key] = secretCacheEntry{lookup.secrets, now.Add(secretCacheTTL)}
	return lookup.secrets, nil
}

func cleanResponse(response *http.Response) error {
	secrets, _ := response.Request.Context().Value(secretContextKey{}).([]HostSecret)
	if len(secrets) == 0 {
		return nil
	}
	if response.StatusCode == http.StatusSwitchingProtocols || response.StatusCode == http.StatusPartialContent {
		return errors.New("an answer of this kind cannot be checked")
	}
	if encoding := response.Header.Get("Content-Encoding"); encoding != "" && !strings.EqualFold(encoding, "identity") {
		return errors.New("the answer is packed in a way Yak cannot check")
	}
	list := replacementsFor(secrets)
	for _, values := range response.Header {
		for index, value := range values {
			values[index] = cleanText(value, list)
		}
	}
	if response.Request.Method != http.MethodHead && response.ContentLength != 0 {
		response.Header.Del("Content-Length")
		response.ContentLength = -1
		response.Body = &cleanBody{source: response.Body, list: list}
	}
	return nil
}

// refusePrivateAddress stops a public name that points at the host or a private
// network, which the firewall of the sandboxes would also stop.
func refusePrivateAddress(_, address string, _ syscall.RawConn) error {
	peer, err := netip.ParseAddrPort(address)
	if err != nil || !isPublicAddress(peer.Addr().Unmap()) {
		return errors.New("the address is not public")
	}
	own, err := net.InterfaceAddrs()
	if err != nil {
		return errors.New("cannot read the addresses of the host")
	}
	for _, entry := range own {
		if network, ok := entry.(*net.IPNet); ok && network.IP.Equal(peer.Addr().Unmap().AsSlice()) {
			return errors.New("the address is the host itself")
		}
	}
	return nil
}

// refusedNetworks are reserved ranges that the methods of netip.Addr do not cover.
var refusedNetworks = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"), netip.MustParsePrefix("100.64.0.0/10"), netip.MustParsePrefix("192.0.0.0/24"),
	netip.MustParsePrefix("198.18.0.0/15"), netip.MustParsePrefix("240.0.0.0/4"),
	netip.MustParsePrefix("64:ff9b::/96"), netip.MustParsePrefix("64:ff9b:1::/48"), netip.MustParsePrefix("2002::/16"),
}

func isPublicAddress(address netip.Addr) bool {
	if !address.IsGlobalUnicast() || address.IsPrivate() {
		return false
	}
	for _, network := range refusedNetworks {
		if network.Contains(address) {
			return false
		}
	}
	return true
}

// Serve accepts encrypted sandbox connections until ctx is cancelled, then drains
// them for up to 10 seconds. The handshake succeeds for every name, so a client
// reads why Yak refused instead of a certificate error.
func (p *SecretProxy) Serve(ctx context.Context, listener net.Listener) error {
	configuration := &tls.Config{
		MinVersion: tls.VersionTLS12,
		NextProtos: []string{"h2", "http/1.1"},
		GetCertificate: func(hello *tls.ClientHelloInfo) (*tls.Certificate, error) {
			if hello.ServerName == "" || len(hello.ServerName) > 253 {
				return nil, errors.New("the handshake names no website")
			}
			return p.authority.leafFor(strings.ToLower(hello.ServerName))
		},
	}
	server := &http.Server{Handler: p, ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 2 * time.Minute, ErrorLog: slog.NewLogLogger(discardHandler{}, slog.LevelWarn)}
	go func() {
		<-ctx.Done()
		drain, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		if server.Shutdown(drain) != nil {
			_ = server.Close()
		}
	}()
	if err := server.Serve(tls.NewListener(listener, configuration)); !errors.Is(err, http.ErrServerClosed) && !errors.Is(err, net.ErrClosed) {
		return err
	}
	return nil
}
