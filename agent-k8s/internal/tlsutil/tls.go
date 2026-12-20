// Package tlsutil — cert load + rotation hooks. Skeleton for phase C-2.
package tlsutil

import (
	"crypto/tls"
	"fmt"
	"sync"
)

// HotCert holds a tls.Certificate that can be hot-swapped via Reload().
// Used by the API server's GetCertificate callback.
type HotCert struct {
	mu   sync.RWMutex
	cert *tls.Certificate
	path struct{ crt, key string }
}

func New(certPath, keyPath string) (*HotCert, error) {
	hc := &HotCert{}
	hc.path.crt = certPath
	hc.path.key = keyPath
	if err := hc.Reload(); err != nil {
		return nil, err
	}
	return hc, nil
}

func (h *HotCert) Reload() error {
	c, err := tls.LoadX509KeyPair(h.path.crt, h.path.key)
	if err != nil {
		return fmt.Errorf("load cert: %w", err)
	}
	h.mu.Lock()
	h.cert = &c
	h.mu.Unlock()
	return nil
}

func (h *HotCert) GetCertificate(_ *tls.ClientHelloInfo) (*tls.Certificate, error) {
	h.mu.RLock()
	defer h.mu.RUnlock()
	return h.cert, nil
}
