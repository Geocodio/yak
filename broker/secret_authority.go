package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"errors"
	"fmt"
	"math/big"
	"os"
	"path/filepath"
	"sync"
	"time"
)

const (
	// secretAuthorityPath is where the Yak app reads the public certificate that
	// it makes a sandbox trust. A broker without this proxy answers 404.
	secretAuthorityPath     = "/yak-secrets/ca.pem"
	secretAuthorityFile     = "secret-proxy-ca.pem"
	secretAuthorityLifetime = 10 * 365 * 24 * time.Hour
	secretLeafLifetime      = 7 * 24 * time.Hour
	maxSecretLeaves         = 1000
)

// secretAuthority signs the certificates the secret proxy shows to sandboxes.
// Only sandboxes trust it. Its key never leaves the host.
type secretAuthority struct {
	certificate *x509.Certificate
	key         *ecdsa.PrivateKey
	publicPEM   []byte

	mu     sync.Mutex
	leaves map[string]*tls.Certificate
}

func secretAuthorityDirectory() string {
	if directory := os.Getenv("YAK_BROKER_SECRET_CA_DIR"); directory != "" {
		return directory
	}
	home, _ := os.UserHomeDir()
	return home
}

// loadSecretAuthority reads the authority from its file, and makes the file on the
// first start. It survives a restart, so running sandboxes keep trusting it.
func loadSecretAuthority(directory string) (*secretAuthority, error) {
	if directory == "" {
		return nil, errors.New("no directory for the secret proxy certificate")
	}
	path := filepath.Join(directory, secretAuthorityFile)
	stored, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		if stored, err = createSecretAuthority(); err != nil {
			return nil, err
		}
		if err := os.WriteFile(path, stored, 0o600); err != nil {
			return nil, fmt.Errorf("write the secret proxy certificate: %w", err)
		}
	} else if err != nil {
		return nil, fmt.Errorf("read the secret proxy certificate: %w", err)
	}

	certificateBlock, rest := pem.Decode(stored)
	if certificateBlock == nil {
		return nil, fmt.Errorf("%s holds no certificate", path)
	}
	keyBlock, _ := pem.Decode(rest)
	if keyBlock == nil {
		return nil, fmt.Errorf("%s holds no key", path)
	}
	certificate, err := x509.ParseCertificate(certificateBlock.Bytes)
	if err != nil {
		return nil, fmt.Errorf("%s holds an unreadable certificate", path)
	}
	key, err := x509.ParseECPrivateKey(keyBlock.Bytes)
	if err != nil {
		return nil, fmt.Errorf("%s holds an unreadable key", path)
	}
	return &secretAuthority{certificate: certificate, key: key, publicPEM: pem.EncodeToMemory(certificateBlock), leaves: map[string]*tls.Certificate{}}, nil
}

func createSecretAuthority() ([]byte, error) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, err
	}
	template, err := certificateTemplate("Yak sandbox keys", secretAuthorityLifetime)
	if err != nil {
		return nil, err
	}
	template.IsCA = true
	template.BasicConstraintsValid = true
	template.MaxPathLenZero = true
	template.KeyUsage = x509.KeyUsageCertSign
	certificate, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		return nil, err
	}
	encodedKey, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		return nil, err
	}
	return append(
		pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: certificate}),
		pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: encodedKey})...,
	), nil
}

func certificateTemplate(name string, lifetime time.Duration) (*x509.Certificate, error) {
	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 127))
	if err != nil {
		return nil, err
	}
	now := time.Now()
	return &x509.Certificate{SerialNumber: serial, Subject: pkix.Name{CommonName: name}, NotBefore: now.Add(-time.Hour), NotAfter: now.Add(lifetime)}, nil
}

// leafFor returns a certificate for one host name, reused until a day before it ends.
func (a *secretAuthority) leafFor(host string) (*tls.Certificate, error) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if leaf, found := a.leaves[host]; found && time.Now().Before(leaf.Leaf.NotAfter.Add(-24*time.Hour)) {
		return leaf, nil
	}
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, err
	}
	template, err := certificateTemplate("", secretLeafLifetime)
	if err != nil {
		return nil, err
	}
	template.DNSNames = []string{host}
	template.KeyUsage = x509.KeyUsageDigitalSignature
	template.ExtKeyUsage = []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}
	raw, err := x509.CreateCertificate(rand.Reader, template, a.certificate, &key.PublicKey, a.key)
	if err != nil {
		return nil, err
	}
	parsed, err := x509.ParseCertificate(raw)
	if err != nil {
		return nil, err
	}
	if len(a.leaves) >= maxSecretLeaves {
		clear(a.leaves)
	}
	leaf := &tls.Certificate{Certificate: [][]byte{raw, a.certificate.Raw}, PrivateKey: key, Leaf: parsed}
	a.leaves[host] = leaf
	return leaf, nil
}
