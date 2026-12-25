package main

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync/atomic"
	"syscall"
	"testing"
	"testing/iotest"
	"time"
)

const (
	testStandIn = "yaksec-abcDEF_123-x"
	testKey     = "real/key+with \"odd\" & chars"
)

type fakeSecrets struct {
	hosts map[string][]HostSecret
	err   error
	asked []string
}

func (f *fakeSecrets) Secrets(_ context.Context, host, ip string) ([]HostSecret, error) {
	f.asked = append(f.asked, host+" "+ip)
	if f.err != nil {
		return nil, f.err
	}
	secrets, found := f.hosts[host]
	if !found {
		return nil, ErrHostNotApproved
	}
	return secrets, nil
}

// secretWorld starts both proxies on one port in front of a website, and returns a
// client that reaches every name through them, as a sandbox does.
func secretWorld(t *testing.T, source SecretSource, website http.HandlerFunc) (*http.Client, string) {
	t.Helper()
	upstream := httptest.NewUnstartedServer(website)
	upstream.EnableHTTP2 = true
	upstream.StartTLS()
	t.Cleanup(upstream.Close)
	toWebsite := &http.Transport{
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, upstream.Listener.Addr().String())
		},
		TLSClientConfig:   &tls.Config{InsecureSkipVerify: true}, //nolint:gosec // the test website has its own certificate
		ForceAttemptHTTP2: true,
	}

	authority, err := loadSecretAuthority(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	logger := slog.New(slog.NewTextHandler(io.Discard, nil))
	plain, encrypted := splitListener(listener)
	auth := NewAuthProxy(SocketCredentialSource{}, &url.URL{Scheme: "http", Host: "127.0.0.1:1"}, logger)
	auth.authority = authority
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	go func() { _ = auth.Serve(ctx, plain) }()
	go func() { _ = newSecretProxy(source, authority, logger, toWebsite).Serve(ctx, encrypted) }()

	address := listener.Addr().String()
	response, err := http.Get("http://" + address + secretAuthorityPath)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	certificate, _ := io.ReadAll(response.Body)
	if strings.Contains(string(certificate), "PRIVATE") {
		t.Fatal("the public certificate carries the key")
	}
	trusted := x509.NewCertPool()
	if !trusted.AppendCertsFromPEM(certificate) {
		t.Fatalf("no certificate from the plain side of the port: %q", certificate)
	}
	return &http.Client{Transport: &http.Transport{
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, address)
		},
		TLSClientConfig:   &tls.Config{RootCAs: trusted},
		ForceAttemptHTTP2: true,
	}, Timeout: 10 * time.Second}, address
}

func approvedSecrets() *fakeSecrets {
	return &fakeSecrets{hosts: map[string][]HostSecret{"api.example.com": {{Placeholder: testStandIn, Value: "real-key-123456"}}, "paused.example.com": {}}}
}

func sendSecretRequest(t *testing.T, client *http.Client, request *http.Request) (int, string, http.Header) {
	t.Helper()
	response, err := client.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	body, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatal(err)
	}
	return response.StatusCode, string(body), response.Header
}

func TestSecretProxySwapsTheKeyWhereAWebsiteReadsIt(t *testing.T) {
	var seen string
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, r *http.Request) {
		_, password, _ := r.BasicAuth()
		body, _ := io.ReadAll(r.Body)
		seen = strings.Join([]string{r.Host, r.URL.Path, r.URL.Query().Get("key"), r.Header.Get("X-Api-Key"), password, string(body), r.Header.Get("X-Forwarded-For")}, "|")
	})
	for name, test := range map[string]struct {
		address string
		prepare func(*http.Request)
		want    string
	}{
		"headers": {"/send", func(r *http.Request) {
			r.Header.Set("X-Api-Key", testStandIn)
			r.SetBasicAuth("user", testStandIn)
		}, "api.example.com|/send||real-key-123456|real-key-123456|text=" + testStandIn + "|"},
		"path":                       {"/bot" + testStandIn + "/send", func(*http.Request) {}, "api.example.com|/botreal-key-123456/send||||text=" + testStandIn + "|"},
		"query":                      {"/send?key=" + testStandIn, func(*http.Request) {}, "api.example.com|/send|real-key-123456|||text=" + testStandIn + "|"},
		"query of a call of a model": {"/models/model-2.0-preview-09:streamAnswerInParts?alt=sse&key=" + testStandIn, func(*http.Request) {}, "api.example.com|/models/model-2.0-preview-09:streamAnswerInParts|real-key-123456|||text=" + testStandIn + "|"},
	} {
		t.Run(name, func(t *testing.T) {
			request, _ := http.NewRequest(http.MethodPost, "https://api.example.com"+test.address, strings.NewReader("text="+testStandIn))
			test.prepare(request)
			if status, body, _ := sendSecretRequest(t, client, request); status != http.StatusOK || seen != test.want {
				t.Fatalf("status %d: %s\n got %s\nwant %s", status, body, seen, test.want)
			}
		})
	}
}

func TestSecretProxyReadsAFileByItsIDWithAKeyInTheQuery(t *testing.T) {
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, r *http.Request) { _, _ = io.WriteString(w, r.URL.Query().Get("pageToken")) })
	request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/files/1AbCdEfGhIjKlMnOpQrStUvWxYz012345?pageToken=2&author=sam&key="+testStandIn, nil)
	if status, body, _ := sendSecretRequest(t, client, request); status != http.StatusOK || body != "2" {
		t.Fatalf("got %d %s", status, body)
	}
}

func TestSecretProxySendsOrdinaryCallsWithAKeyInTheQuery(t *testing.T) {
	seen := ""
	client, _ := secretWorld(t, approvedSecrets(), func(_ http.ResponseWriter, r *http.Request) { seen = r.URL.RawQuery })
	for _, query := range []string{
		"access_token=KEY", "api_key=KEY", "api-key=KEY", "apiKey=KEY", "auth.token=KEY", "appid=KEY",
		"app_id=1a2b&app_key=KEY", "session_token=0b-1c&access_token=KEY", "sessiontoken=1&key=KEY",
		"series_id=GDP&api_key=KEY", "business_id=7&key=KEY", "with_keywords=12&keyword=a&api_key=KEY", "author_id=3&authuser=0&key=KEY",
		"pageToken=a&nextPageToken=b&sort_key=c&key=KEY", "max_tokens=5&key=KEY", "session_date=2026-01-01&key=KEY",
		"tokenId=1&startTokenId=2&token_ids=3&key=KEY", "keyWord=a&key_words=b&key=KEY",
	} {
		request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/v1/search?"+strings.Replace(query, "KEY", testStandIn, 1), nil)
		status, body, _ := sendSecretRequest(t, client, request)
		if want := strings.Replace(query, "KEY", "real-key-123456", 1); status != http.StatusOK || seen != want {
			t.Errorf("%s: got %d %s", query, status, body)
		}
	}
}

func TestSecretProxyKnowsAnotherSignInByItsName(t *testing.T) {
	for _, name := range []string{"key", "apikey", "API_KEY", "APIKey", "x-api-key", "client_secret", "accessToken", "authtoken", "oauth_token", "auth", "password", "user_pass", "pwd", "jwt", "sig", "X-Amz-Signature", "X-Amz-Credential", "session", "user_session", "session_id", "sessionId", "PHPSESSID", "_sid", "sid", "connect.sid", "userSid", "requestSig", "client_seCret", "toKen", "seCret", "kEy", "access_toKen", "token2", "dbpass", "mykey", "usersession", "appid", "hapikey"} {
		if !signsIn(name) {
			t.Errorf("%s was taken for something else", name)
		}
	}
}

func TestSecretProxySwapsOnlyTheQueryThatItChecked(t *testing.T) {
	seen := ""
	client, _ := secretWorld(t, approvedSecrets(), func(_ http.ResponseWriter, r *http.Request) { seen = r.URL.RawQuery })
	// A query with a fault in it is one that ReverseProxy would write anew.
	for _, query := range []string{"text=yaksec%2D" + strings.TrimPrefix(testStandIn, "yaksec-") + "&a=%zz", "key=" + testStandIn + "&text=yaksec%2D" + strings.TrimPrefix(testStandIn, "yaksec-") + "&a=%zz"} {
		request, _ := http.NewRequest(http.MethodPost, "https://api.example.com/comments", nil)
		request.URL.RawQuery = query
		status, body, _ := sendSecretRequest(t, client, request)
		if want := strings.Replace(query, testStandIn, "real-key-123456", 1); status != http.StatusOK || seen != want {
			t.Fatalf("got %d %s: %q, want %q", status, body, seen, want)
		}
	}
}

func TestSecretProxyTakesAnOverriddenMethodAsAWrite(t *testing.T) {
	client, _ := secretWorld(t, approvedSecrets(), func(http.ResponseWriter, *http.Request) {})
	for name, test := range map[string]struct{ query, header string }{"a header": {"", "X-HTTP-Method-Override"}, "a parameter": {"&_method=put", "X-Any"}} {
		request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/v2/0a1b2c3d4e5f6a7b8c9d/note?key="+testStandIn+test.query, nil)
		request.Header.Set(test.header, "PUT")
		if status, _, _ := sendSecretRequest(t, client, request); status != http.StatusForbidden {
			t.Errorf("%s: got %d", name, status)
		}
	}
}

func TestSecretProxyDoesNotPublishAKeyThroughTheAddress(t *testing.T) {
	reached := false
	client, _ := secretWorld(t, approvedSecrets(), func(http.ResponseWriter, *http.Request) { reached = true })
	for name, test := range map[string]struct{ address, header, value string }{
		"beside its own sign-in":                    {"/comments?text=" + testStandIn, "X-Api-Key", testStandIn},
		"beside another account":                    {"/comments?text=" + testStandIn, "Authorization", "Bearer of-somebody-else"},
		"in a path beside a login":                  {"/pages/" + testStandIn, "Cookie", "session=1"},
		"in a path beside a session":                {"/pages/" + testStandIn, "X-Metabase-Session", "of-somebody-else"},
		"in a path beside a secret":                 {"/pages/" + testStandIn, "X-Api-Secret", "of-somebody-else"},
		"in a path beside a password":               {"/pages/" + testStandIn, "X-Password", "of-somebody-else"},
		"in a write beside a session token":         {"/comments?session_token=of-somebody-else&key=" + testStandIn, "X-Any", "1"},
		"in a path beside a session token":          {"/pages/" + testStandIn + "?sessionToken=of-somebody-else", "X-Any", "1"},
		"twice in the query":                        {"/comments?key=" + testStandIn + "&text=" + testStandIn, "X-Any", "1"},
		"in the path and query":                     {"/bot" + testStandIn + "/send?text=" + testStandIn, "X-Any", "1"},
		"as text without a login":                   {"/comments?text=" + testStandIn, "X-Any", "1"},
		"beside another token in the query":         {"/comments?access_token=of-somebody-else&key=" + testStandIn, "X-Any", "1"},
		"beside an account of another name":         {"/comments?user_session=of-somebody-else&key=" + testStandIn, "X-Any", "1"},
		"as text beside an encoded stand-in":        {"/comments?key=yaksec%2Dx&text=" + testStandIn, "X-Any", "1"},
		"as a key beside a token of letters":        {"/bot123456:AAEabcdefghijklmnopqrst/set?key=" + testStandIn, "X-Any", "1"},
		"as a key beside a short bot token":         {"/Bot-1:AAEabcdefghijkl-9/set?key=" + testStandIn, "X-Any", "1"},
		"as the name of a parameter":                {"/comments?" + testStandIn + "=1", "X-Any", "1"},
		"as a key beside a token in the path":       {"/v2/0a1b2c3d4e5f6a7b8c9d/note?key=" + testStandIn, "X-Any", "1"},
		"beside the same parameter":                 {"/comments?token=of-somebody-else&token=" + testStandIn, "X-Any", "1"},
		"in a path beside a token in the query":     {"/pages/" + testStandIn + "?api-key=of-somebody-else", "X-Any", "1"},
		"as text beside a token in the path":        {"/bot123456:AAEabcdefghijklmnop_1/send?text=" + testStandIn, "X-Any", "1"},
		"as a token beside a token in the path":     {"/bot123456:AAEabcdefghijklmnop_1/set?token=" + testStandIn, "X-Any", "1"},
		"in a path beside a token in the path":      {"/v2/0a1b2c3d4e5f6a7b8c9d/note/" + testStandIn, "X-Any", "1"},
		"in a query that websites read in two ways": {"/comments?key=" + testStandIn + ";text=1", "X-Any", "1"},
	} {
		t.Run(name, func(t *testing.T) {
			request, _ := http.NewRequest(http.MethodPost, "https://api.example.com"+test.address, nil)
			request.Header.Set(test.header, test.value)
			if status, body, _ := sendSecretRequest(t, client, request); status != http.StatusForbidden || !strings.Contains(body, "could publish the key") {
				t.Fatalf("got %d %s", status, body)
			}
		})
	}
	if reached {
		t.Fatal("a refused request reached the website")
	}
}

func TestSecretProxyRefusesWithAReason(t *testing.T) {
	reached := false
	client, _ := secretWorld(t, approvedSecrets(), func(http.ResponseWriter, *http.Request) { reached = true })
	for name, test := range map[string]struct {
		address, host, header string
		status                int
		says                  string
	}{
		"website nobody approved": {"https://evil.example.com/", "", testStandIn, http.StatusForbidden, "approved for evil.example.com"},
		"paused or removed key":   {"https://paused.example.com/", "", testStandIn, http.StatusForbidden, "does not use this key here now"},
		"unknown stand-in":        {"https://api.example.com/", "", "yaksec-other", http.StatusForbidden, "does not use this key here now"},
		"another host header":     {"https://api.example.com/", "evil.example.com", testStandIn, http.StatusMisdirectedRequest, "another website"},
	} {
		t.Run(name, func(t *testing.T) {
			request, _ := http.NewRequest(http.MethodGet, test.address, nil)
			request.Host = test.host
			request.Header.Set("Authorization", "Bearer "+test.header)
			status, body, _ := sendSecretRequest(t, client, request)
			if status != test.status || !strings.Contains(body, test.says) {
				t.Fatalf("got %d %s", status, body)
			}
		})
	}
	if reached {
		t.Fatal("a refused request reached the website")
	}
}

func TestSecretProxyLetsRequestsWithoutAKeyThroughWhilePaused(t *testing.T) {
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, _ *http.Request) { _, _ = io.WriteString(w, "docs") })
	request, _ := http.NewRequest(http.MethodGet, "https://paused.example.com/docs", nil)
	if status, body, _ := sendSecretRequest(t, client, request); status != http.StatusOK || body != "docs" {
		t.Fatalf("got %d %s", status, body)
	}
}

func TestSecretProxyReportsAFailedLookup(t *testing.T) {
	client, _ := secretWorld(t, &fakeSecrets{err: errors.New("down")}, func(http.ResponseWriter, *http.Request) {})
	request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/", nil)
	if status, _, _ := sendSecretRequest(t, client, request); status != http.StatusServiceUnavailable {
		t.Fatalf("got %d", status)
	}
}

func TestSecretProxyCleansTheAnswer(t *testing.T) {
	source := &fakeSecrets{hosts: map[string][]HostSecret{"api.example.com": {{Placeholder: testStandIn, Value: testKey}}}}
	client, _ := secretWorld(t, source, func(w http.ResponseWriter, r *http.Request) {
		got := r.URL.Query().Get("key")
		encoded, _ := json.Marshal(map[string]string{"key": got, "basic": base64.StdEncoding.EncodeToString([]byte(got))})
		w.Header().Set("X-Echo", got)
		w.Header().Set("Location", "https://api.example.com/?"+r.URL.RawQuery)
		_, _ = w.Write(encoded)
		_, _ = io.WriteString(w, got)
	})
	request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/?key="+testStandIn, nil)
	_, body, headers := sendSecretRequest(t, client, request)

	if !strings.HasPrefix(body, `{"basic":"`+testStandIn) || !strings.HasSuffix(body, `"key":"`+testStandIn+`"}`+testStandIn) {
		t.Errorf("body: %s", body)
	}
	if headers.Get("X-Echo") != testStandIn || headers.Get("Location") != "https://api.example.com/?key="+testStandIn {
		t.Errorf("headers: %v", headers)
	}
}

func TestSecretProxyRefusesAnAnswerItCannotCheck(t *testing.T) {
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Encoding", "br")
		_, _ = io.WriteString(w, "packed")
	})
	request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/", nil)
	if status, _, _ := sendSecretRequest(t, client, request); status != http.StatusBadGateway {
		t.Fatalf("got %d", status)
	}
}

func TestSecretProxyStreamsEventsAtOnce(t *testing.T) {
	goOn := make(chan struct{})
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, r *http.Request) {
		_, _ = io.WriteString(w, "data: first\n\n")
		w.(http.Flusher).Flush()
		<-goOn
		_, _ = io.WriteString(w, "data: second\n\n")
	})
	request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/", nil)
	response, err := client.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	first := make([]byte, 13)
	if _, err := io.ReadFull(response.Body, first); err != nil || string(first) != "data: first\n\n" {
		t.Fatalf("got %q, %v", first, err)
	}
	close(goOn)
}

func TestSecretProxyAsksAgainAfterTheCacheTime(t *testing.T) {
	source := approvedSecrets()
	proxy := newSecretProxy(source, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), nil)
	for range 2 {
		if _, err := proxy.secretsFor(context.Background(), "api.example.com", "10.0.0.2"); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := proxy.secretsFor(context.Background(), "api.example.com", "10.0.0.3"); err != nil {
		t.Fatal(err)
	}
	if len(source.asked) != 2 {
		t.Fatalf("each sandbox has its own answer, asked %v", source.asked)
	}
	key := [2]string{"api.example.com", "10.0.0.2"}
	proxy.cache[key] = secretCacheEntry{proxy.cache[key].secrets, time.Now().Add(-time.Second)}
	_, _ = proxy.secretsFor(context.Background(), "api.example.com", "10.0.0.2")
	if len(source.asked) != 3 {
		t.Fatalf("asked %v", source.asked)
	}
}

// slowSecrets answers only once a test lets it.
type slowSecrets struct {
	asked  atomic.Int32
	answer chan error
}

func (s *slowSecrets) Secrets(ctx context.Context, _, _ string) ([]HostSecret, error) {
	s.asked.Add(1)
	answer := <-s.answer
	// Like the socket, it gives no keys to a request that went away.
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	return []HostSecret{{Placeholder: testStandIn, Value: "real-key-123456"}}, answer
}

func TestSecretProxyAsksOnceForABurst(t *testing.T) {
	for name, failure := range map[string]error{"keys": nil, "a failure": errors.New("down")} {
		t.Run(name, func(t *testing.T) {
			source := &slowSecrets{answer: make(chan error)}
			proxy := newSecretProxy(source, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), nil)
			first, goAway := context.WithCancel(context.Background())
			results := make(chan error, 50)
			ask := func(ctx context.Context) {
				secrets, err := proxy.secretsFor(ctx, "api.example.com", "10.0.0.2")
				if err == nil && len(secrets) != 1 {
					err = errors.New("no keys")
				}
				results <- err
			}
			go ask(first)
			for source.asked.Load() == 0 {
				runtime.Gosched()
			}
			for range 49 {
				go ask(context.Background())
			}
			goAway()
			source.answer <- failure
			for range 50 {
				select {
				case err := <-results:
					if !errors.Is(err, failure) {
						t.Fatalf("got %v, want %v", err, failure)
					}
				case source.answer <- failure:
					// A request that started after the answer of a failed lookup asks again.
					if failure == nil {
						t.Fatal("the app was asked twice")
					}
				}
			}
		})
	}
}

func TestSecretProxyIsWiredToRefusePrivateAddresses(t *testing.T) {
	private, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer private.Close()
	proxy := NewSecretProxy(approvedSecrets(), nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	connection, err := proxy.reverse.Transport.(*http.Transport).DialContext(context.Background(), "tcp", private.Addr().String())
	if err == nil {
		connection.Close()
		t.Fatal("the proxy reached a private address")
	}
	if !strings.Contains(err.Error(), "not public") {
		t.Fatalf("got %v", err)
	}
}

func TestSecretBodyIsCleanedAcrossChunks(t *testing.T) {
	text := "start real-key-123456 middle real-key-real-key-123456 end real-key-1234"
	body := &cleanBody{source: io.NopCloser(iotest.OneByteReader(strings.NewReader(text))), list: replacementsFor([]HostSecret{{Placeholder: "yaksec-1", Value: "real-key-123456"}})}
	got, err := io.ReadAll(body)
	if err != nil {
		t.Fatal(err)
	}
	if want := strings.ReplaceAll(text, "real-key-123456", "yaksec-1"); string(got) != want {
		t.Fatalf("got %q, want %q", got, want)
	}
}

func TestSecretProxyDialsPublicAddressesOnly(t *testing.T) {
	for address, public := range map[string]bool{
		"93.184.216.34": true, "2606:2800:220:1::1": true,
		"127.0.0.1": false, "10.100.0.1": false, "192.168.1.1": false, "172.17.0.1": false, "169.254.169.254": false, "100.64.0.1": false, "0.0.0.0": false, "::1": false, "fd00::1": false, "fe80::1": false, "224.0.0.1": false, "64:ff9b::a00:1": false,
	} {
		if isPublicAddress(netip.MustParseAddr(address)) != public {
			t.Errorf("%s: want public %v", address, public)
		}
	}
	if refusePrivateAddress("tcp", "[::ffff:127.0.0.1]:443", nil) == nil {
		t.Error("a mapped loopback address was allowed")
	}
}

func TestSecretAuthorityIsKeptAcrossRestarts(t *testing.T) {
	directory := t.TempDir()
	first, err := loadSecretAuthority(directory)
	if err != nil {
		t.Fatal(err)
	}
	second, err := loadSecretAuthority(directory)
	if err != nil {
		t.Fatal(err)
	}
	if string(first.publicPEM) != string(second.publicPEM) {
		t.Fatal("the certificate changed")
	}
	stat, err := os.Stat(filepath.Join(directory, secretAuthorityFile))
	if err != nil || stat.Mode().Perm() != 0o600 {
		t.Fatalf("mode %v, %v", stat.Mode(), err)
	}
	if err := os.WriteFile(filepath.Join(directory, secretAuthorityFile), []byte("broken"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := loadSecretAuthority(directory); err == nil {
		t.Fatal("a broken file was accepted")
	}
}

func TestSecretLookupOverTheCredentialSocket(t *testing.T) {
	for name, test := range map[string]struct {
		reply   string
		secrets int
		unknown bool
		fails   bool
	}{
		"keys":        {`{"secrets":[{"placeholder":"yaksec-1","value":"key"}]}`, 1, false, false},
		"paused":      {`{"secrets":[]}`, 0, false, false},
		"unknown":     {`{"error":"unknown"}`, 0, true, true},
		"forbidden":   {`{"error":"forbidden"}`, 0, false, true},
		"no value":    {`{"secrets":[{"placeholder":"yaksec-1","value":""}]}`, 0, false, true},
		"not a stand": {`{"secrets":[{"placeholder":"a","value":"key"}]}`, 0, false, true},
	} {
		t.Run(name, func(t *testing.T) {
			path := filepath.Join(t.TempDir(), "s.sock")
			listener, err := net.Listen("unix", path)
			if err != nil {
				t.Fatal(err)
			}
			defer listener.Close()
			request := make(chan string, 1)
			go func() {
				connection, err := listener.Accept()
				if err != nil {
					return
				}
				defer connection.Close()
				buffer := make([]byte, 4096)
				count, _ := connection.Read(buffer)
				request <- string(buffer[:count])
				_, _ = io.WriteString(connection, test.reply+"\n")
			}()
			secrets, err := SocketCredentialSource{Path: path}.Secrets(context.Background(), "api.example.com", "10.0.0.2")
			if got := <-request; got != `{"secret_host":"api.example.com","container_ip":"10.0.0.2"}`+"\n" {
				t.Errorf("request %q", got)
			}
			if len(secrets) != test.secrets || errors.Is(err, ErrHostNotApproved) != test.unknown || (err != nil) != test.fails {
				t.Fatalf("got %v, %v", len(secrets), err)
			}
		})
	}
}

func TestSecretIsRecognisedInsideBase64(t *testing.T) {
	for _, encoding := range []*base64.Encoding{base64.StdEncoding, base64.URLEncoding, base64.RawStdEncoding} {
		for _, user := range []string{"", "a", "ab", "abc", "abcd"} {
			for _, value := range []string{"real-key-123456", "??>>~~real>>??", testKey} {
				text := encoding.EncodeToString([]byte(user + ":" + value + ":tail"))
				cleaned := cleanText(text, replacementsFor([]HostSecret{{Placeholder: testStandIn, Value: value}}))
				if !strings.Contains(cleaned, testStandIn) {
					t.Errorf("%q with user %q was not recognised in %s", value, user, text)
				}
			}
		}
	}
}

func TestSecretProxyTakesNoPartsAndNoWebSockets(t *testing.T) {
	var ranged string
	status := http.StatusOK
	client, _ := secretWorld(t, approvedSecrets(), func(w http.ResponseWriter, r *http.Request) {
		ranged = r.Header.Get("Range") + r.Header.Get("If-Range")
		w.WriteHeader(status)
	})
	send := func(name, value string) int {
		request, _ := http.NewRequest(http.MethodGet, "https://api.example.com/", nil)
		request.Header.Set(name, value)
		got, _, _ := sendSecretRequest(t, client, request)
		return got
	}
	if got := send("Range", "bytes=0-3"); got != http.StatusOK || ranged != "" {
		t.Errorf("got %d, the website saw range %q", got, ranged)
	}
	status = http.StatusPartialContent
	if got := send("X-Any", "1"); got != http.StatusBadGateway {
		t.Errorf("a partial answer came through with %d", got)
	}
	request := httptest.NewRequest(http.MethodGet, "https://api.example.com/", nil)
	request.TLS = &tls.ConnectionState{ServerName: "api.example.com"}
	request.Header.Set("Upgrade", "websocket")
	recorder := httptest.NewRecorder()
	newSecretProxy(approvedSecrets(), nil, slog.New(slog.NewTextHandler(io.Discard, nil)), nil).ServeHTTP(recorder, request)
	if recorder.Code != http.StatusNotImplemented {
		t.Errorf("an upgrade got %d", recorder.Code)
	}
}

// flakyListener fails the first accept the way a host without free file handles does.
type flakyListener struct {
	net.Listener
	failed bool
}

func (l *flakyListener) Accept() (net.Conn, error) {
	if !l.failed {
		l.failed = true
		return nil, &net.OpError{Op: "accept", Err: syscall.EMFILE}
	}
	return l.Listener.Accept()
}

func TestSecretListenerSurvivesATemporaryError(t *testing.T) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	plain, _ := splitListener(&flakyListener{Listener: listener})
	t.Cleanup(func() { _ = plain.Close() })
	client, err := net.Dial("tcp", listener.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	_, _ = io.WriteString(client, "GET / HTTP/1.1\r\n")
	if _, err := plain.Accept(); err != nil {
		t.Fatalf("the listener ended: %v", err)
	}
}
