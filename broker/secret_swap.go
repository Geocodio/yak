package main

import (
	"bytes"
	"encoding/base64"
	"encoding/json"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strings"
)

// swapRequest puts the real keys in the places a website reads a key from: the
// headers, Basic auth, the path and the query. The body is left alone on purpose:
// a key in a body could be published, for example in a comment on that website.
func swapRequest(request *http.Request, secrets []HostSecret) {
	for name, values := range request.Header {
		for index, value := range values {
			values[index] = swapHeader(name, value, secrets)
		}
	}
	path, query := request.URL.EscapedPath(), request.URL.RawQuery
	for _, secret := range secrets {
		path = strings.ReplaceAll(path, secret.Placeholder, url.PathEscape(secret.Value))
		query = strings.ReplaceAll(query, secret.Placeholder, url.QueryEscape(secret.Value))
	}
	request.URL.RawQuery = query
	if decoded, err := url.PathUnescape(path); err == nil {
		request.URL.Path, request.URL.RawPath = decoded, path
	}
}

func swapHeader(name, value string, secrets []HostSecret) string {
	if name == "Authorization" && len(value) > 6 && strings.EqualFold(value[:6], "basic ") {
		if decoded, err := base64.StdEncoding.DecodeString(strings.TrimSpace(value[6:])); err == nil {
			return value[:6] + base64.StdEncoding.EncodeToString([]byte(swapText(string(decoded), secrets)))
		}
	}
	return swapText(value, secrets)
}

func swapText(text string, secrets []HostSecret) string {
	for _, secret := range secrets {
		text = strings.ReplaceAll(text, secret.Placeholder, secret.Value)
	}
	return text
}

// signInParameters are the names under which websites read a key from a query, as
// plainName writes them. A stand-in goes out under these only.
var signInParameters = map[string]bool{
	"key": true, "apikey": true, "xapikey": true, "hapikey": true, "appkey": true, "authkey": true, "accesskey": true, "userkey": true,
	"licensekey": true, "subscriptionkey": true, "token": true, "apitoken": true, "accesstoken": true, "authtoken": true, "usertoken": true,
	"auth": true, "authorization": true, "appid": true, "apisecret": true, "secret": true, "password": true, "pass": true, "pwd": true,
}

var (
	// maySignIn matches every name, as wordsOf writes it, that can sign in beside a stand-in. The id of an app or an
	// account is no secret. A name such as series_id or with_keywords only looks alike.
	maySignIn = regexp.MustCompile(`(?:token|key|pass)(?:_|$)|(?:session|auth|pwd)$|session_?id$|sessid$|(?:^|_)sid$` +
		`|(?:^|_)(?:pwd|sig|o?auth|authorization|authentication)(?:_|$)|authcode` +
		`|secret|password|passwd|passphrase|passcode|credential|jwt|bearer|signature`)
	// neverSignsIn matches the names of pages, of sorting, of searches and of the number of a crypto token among those.
	neverSignsIn = regexp.MustCompile(`^(?:(?:next|prev|previous)_?)?(?:page|sync|continuation)_?token$|^next_?token$|^(?:start_?)?token_?ids?$|^key_?words?$|^(?:sort|order|start|end)_?key$`)
	wordStart    = regexp.MustCompile(`([a-z0-9])([A-Z])`)
	notAWord     = regexp.MustCompile(`[^a-z0-9]+`)
	// botToken matches a token such as in /bot123456:abc/send. modelCall matches what looks alike, such as model-2.0:streamAnswer.
	botToken  = regexp.MustCompile(`^[^:]*\d:[\w-]{16,}$`)
	modelCall = regexp.MustCompile(`^[A-Za-z]+[-.][\w.-]*:[a-z][A-Za-z]{1,39}$`)
	// longID matches a part of a path that could be a token: long, and with letters and digits.
	longID = regexp.MustCompile(`^[\w.~-]{16,}$`)
)

func plainName(name string) string {
	return strings.NewReplacer("-", "", "_", "", ".", "").Replace(strings.ToLower(name))
}

// wordsOf writes page-token and page_token2 as page_token.
func wordsOf(name string) string {
	return strings.TrimRight(strings.Trim(notAWord.ReplaceAllString(strings.ToLower(name), "_"), "_"), "0123456789_")
}

// signsIn reports whether a parameter beside a stand-in can sign in. Websites that
// ignore upper case also read toKen, so the name counts with and without its humps.
func signsIn(parameter string) bool {
	asSent, split := wordsOf(parameter), wordsOf(wordStart.ReplaceAllString(parameter, "${1}_${2}"))
	if signInParameters[plainName(parameter)] && split != "app_id" {
		return true
	}
	for _, words := range []string{asSent, split} {
		if maySignIn.MatchString(words) && !neverSignsIn.MatchString(words) {
			return true
		}
	}
	return false
}

// couldPublishPlaceholder reports whether a stand-in stands in an address where the
// website may not read a key from. When the request signs in elsewhere, or the address
// has a stand-in twice, one of them is content, such as the text of a public comment.
// It does not read the body.
func couldPublishPlaceholder(request *http.Request) bool {
	inQuery, inPath := strings.Count(request.URL.RawQuery, secretPlaceholderPrefix), strings.Count(request.URL.Path, secretPlaceholderPrefix)
	if inQuery+inPath != 1 {
		return inQuery+inPath > 1
	}
	// Reading a file or a record by its long id is common with a key in the query.
	onlyReads := inQuery == 1 && (request.Method == http.MethodGet || request.Method == http.MethodHead)
	for name := range request.Header {
		lowered := strings.ToLower(name)
		for _, part := range []string{"auth", "cookie", "key", "token", "session", "secret", "pass", "credential", "jwt", "bearer", "signature"} {
			if strings.Contains(lowered, part) {
				return true
			}
		}
		// Such as X-HTTP-Method-Override, which makes a write of it.
		onlyReads = onlyReads && !strings.Contains(lowered, "method")
	}
	// Some websites also split a query there.
	if strings.Contains(request.URL.RawQuery, ";") {
		return true
	}
	hasSessionToken := false
	// As swapRequest does, it looks for the stand-in in the query as it was sent: an encoded one stays as it is.
	for _, pair := range strings.Split(request.URL.RawQuery, "&") {
		sent, value, _ := strings.Cut(pair, "=")
		decoded, err := url.QueryUnescape(sent)
		if err != nil {
			return true
		}
		name := plainName(decoded)
		onlyReads = onlyReads && !strings.Contains(name, "method")
		if strings.Contains(pair, secretPlaceholderPrefix) {
			if !signInParameters[name] || !strings.Contains(value, secretPlaceholderPrefix) {
				return true
			}
		} else if name == "sessiontoken" {
			hasSessionToken = true
		} else if signsIn(decoded) {
			return true
		}
	}
	// A search that is paid by its session sends a session token beside the key in the query.
	if hasSessionToken && !onlyReads {
		return true
	}
	for _, part := range strings.Split(request.URL.Path, "/") {
		isLongID := longID.MatchString(part) && strings.ContainsAny(part, "0123456789") && strings.ContainsAny(strings.ToLower(part), "abcdefghijklmnopqrstuvwxyz")
		if !strings.Contains(part, secretPlaceholderPrefix) && ((botToken.MatchString(part) && !modelCall.MatchString(part)) || (isLongID && !onlyReads)) {
			return true
		}
	}
	return false
}

// presentsPlaceholder reports whether a request still carries a stand-in.
func presentsPlaceholder(request *http.Request) bool {
	if strings.Contains(request.URL.RawQuery, secretPlaceholderPrefix) || strings.Contains(request.URL.Path, secretPlaceholderPrefix) {
		return true
	}
	for _, values := range request.Header {
		for _, value := range values {
			if strings.Contains(value, secretPlaceholderPrefix) {
				return true
			}
		}
	}
	_, password, _ := request.BasicAuth()
	user, _, _ := request.BasicAuth()
	return strings.Contains(password, secretPlaceholderPrefix) || strings.Contains(user, secretPlaceholderPrefix)
}

// replacement is one written form of a key and the stand-in that goes in its place.
type replacement struct{ find, put []byte }

// replacementsFor lists the forms in which a website may repeat a key: as it is,
// in an address, in JSON and in base64. A key that a website changes in another way
// is not recognised.
func replacementsFor(secrets []HostSecret) []replacement {
	var list []replacement
	for _, secret := range secrets {
		seen := map[string]bool{}
		escaped, _ := json.Marshal(secret.Value)
		var plainJSON bytes.Buffer
		encoder := json.NewEncoder(&plainJSON)
		encoder.SetEscapeHTML(false)
		_ = encoder.Encode(secret.Value)
		for _, form := range []string{
			secret.Value,
			url.QueryEscape(secret.Value),
			url.PathEscape(secret.Value),
			strings.Trim(string(escaped), `"`),
			strings.Trim(strings.TrimSpace(plainJSON.String()), `"`),
			strings.ReplaceAll(strings.Trim(string(escaped), `"`), "/", `\/`),
		} {
			if form != "" && !seen[form] {
				seen[form] = true
				list = append(list, replacement{[]byte(form), []byte(secret.Placeholder)})
			}
		}
	}
	for _, secret := range secrets {
		for _, form := range base64Forms(secret.Value) {
			list = append(list, replacement{[]byte(form), []byte(secret.Placeholder)})
		}
	}
	return list
}

// minimumBase64Form keeps a short key from matching ordinary text.
const minimumBase64Form = 8

// base64Forms returns what a key looks like inside a longer base64 text, such as
// Basic auth: once for each of the three places it can start in a group of three
// bytes. The characters that also depend on the neighbours of the key are left out.
func base64Forms(value string) []string {
	var forms []string
	for offset := range 3 {
		padded := append(make([]byte, offset), value...)
		start, end := (offset*8+5)/6, len(padded)*8/6
		if end-start < minimumBase64Form {
			continue
		}
		standard := base64.RawStdEncoding.EncodeToString(padded)[start:end]
		forms = append(forms, standard)
		if urlSafe := base64.RawURLEncoding.EncodeToString(padded)[start:end]; urlSafe != standard {
			forms = append(forms, urlSafe)
		}
	}
	return forms
}

func cleanText(text string, list []replacement) string {
	for _, item := range list {
		text = strings.ReplaceAll(text, string(item.find), string(item.put))
	}
	return text
}

// cleanBody replaces keys in a response while it streams. It holds back only the
// end of a chunk that could be the start of a key, so events arrive at once.
type cleanBody struct {
	source io.ReadCloser
	list   []replacement
	held   []byte
	ready  []byte
	err    error
}

func (b *cleanBody) Read(into []byte) (int, error) {
	for len(b.ready) == 0 && b.err == nil {
		chunk := make([]byte, 32<<10)
		count, err := b.source.Read(chunk)
		b.held = append(b.held, chunk[:count]...)
		b.err = err
		for _, item := range b.list {
			b.held = bytes.ReplaceAll(b.held, item.find, item.put)
		}
		keep := 0
		if err == nil {
			keep = b.possibleStart()
		}
		cut := len(b.held) - keep
		b.ready, b.held = b.held[:cut:cut], append([]byte(nil), b.held[cut:]...)
	}
	if len(b.ready) > 0 {
		count := copy(into, b.ready)
		b.ready = b.ready[count:]
		return count, nil
	}
	return 0, b.err
}

// possibleStart is the length of the longest tail that is the start of a key.
func (b *cleanBody) possibleStart() int {
	longest := 0
	for _, item := range b.list {
		for length := min(len(item.find)-1, len(b.held)); length > longest; length-- {
			if bytes.HasPrefix(item.find, b.held[len(b.held)-length:]) {
				longest = length
			}
		}
	}
	return longest
}

func (b *cleanBody) Close() error { return b.source.Close() }
