package main

// ssl_probe.go — POST /ssl/probe.
//
// Pulls the leaf TLS certificate from a target host:port and computes the
// hashes needed for TLSA / DANE auto-pinning. The bind-zone-editor "Auto-pin
// from current cert" button consumes this directly.
//
// Hard rules:
//   - Go stdlib only (crypto/tls, crypto/sha256, crypto/sha512, crypto/x509,
//     encoding/pem, encoding/hex, encoding/json, net, net/http).
//   - InsecureSkipVerify is intentional: we probe arbitrary self-signed and
//     expired certs since DANE pins them anyway. We never use the resulting
//     connection for anything but cert extraction.
//   - All hash output is lower-case hex.
//   - Never echo private key material — leaf SubjectPublicKeyInfo is public.

import (
	"bufio"
	"context"
	"crypto/sha256"
	"crypto/sha512"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"net"
	"net/http"
	"strings"
	"time"
)

type sslProbeRequest struct {
	Host     string `json:"host"`
	Port     int    `json:"port"`
	Proto    string `json:"proto"`     // "tcp" | "udp" — only tcp probe lands TLS today
	StartTLS string `json:"starttls"`  // "none" | "smtp" | "imap" | "ldap"
}

// runStartTLS executes the protocol-specific STARTTLS handshake on a raw conn,
// leaving the connection ready to be wrapped by tls.Client.
func runStartTLS(conn net.Conn, proto string) error {
	r := bufio.NewReader(conn)
	switch strings.ToLower(proto) {
	case "smtp":
		// Read greeting (220 ...).
		if _, err := r.ReadString('\n'); err != nil {
			return fmt.Errorf("smtp greeting: %w", err)
		}
		if _, err := conn.Write([]byte("EHLO stacksmith-agent\r\n")); err != nil {
			return fmt.Errorf("smtp ehlo: %w", err)
		}
		// Drain EHLO response (multi-line, last has space after code).
		for {
			line, err := r.ReadString('\n')
			if err != nil {
				return fmt.Errorf("smtp ehlo response: %w", err)
			}
			if len(line) >= 4 && line[3] == ' ' {
				break
			}
		}
		if _, err := conn.Write([]byte("STARTTLS\r\n")); err != nil {
			return fmt.Errorf("smtp starttls: %w", err)
		}
		if _, err := r.ReadString('\n'); err != nil {
			return fmt.Errorf("smtp starttls response: %w", err)
		}
	case "imap":
		// Server greeting "* OK ..."
		if _, err := r.ReadString('\n'); err != nil {
			return fmt.Errorf("imap greeting: %w", err)
		}
		if _, err := conn.Write([]byte("a001 STARTTLS\r\n")); err != nil {
			return fmt.Errorf("imap starttls: %w", err)
		}
		if _, err := r.ReadString('\n'); err != nil {
			return fmt.Errorf("imap starttls response: %w", err)
		}
	case "ldap":
		// LDAP StartTLS (RFC 4511, OID 1.3.6.1.4.1.1466.20037). The full
		// extended-request encoding is fixed: 30 1d 02 01 01 77 18 80 16 ...
		// We send the canonical 31-byte form.
		req := []byte{
			0x30, 0x1d, 0x02, 0x01, 0x01, 0x77, 0x18, 0x80, 0x16,
			0x31, 0x2e, 0x33, 0x2e, 0x36, 0x2e, 0x31, 0x2e, 0x34,
			0x2e, 0x31, 0x2e, 0x31, 0x34, 0x36, 0x36, 0x2e, 0x32,
			0x30, 0x30, 0x33, 0x37,
		}
		if _, err := conn.Write(req); err != nil {
			return fmt.Errorf("ldap starttls: %w", err)
		}
		// Read at least the first response PDU. Don't parse — just drain.
		buf := make([]byte, 256)
		if err := conn.SetReadDeadline(time.Now().Add(3 * time.Second)); err == nil {
			_, _ = conn.Read(buf)
			_ = conn.SetReadDeadline(time.Time{})
		}
	default:
		return fmt.Errorf("unknown starttls protocol: %s", proto)
	}
	return nil
}

// handleSSLProbe extracts the leaf cert from <host>:<port>, optionally going
// through STARTTLS first, and returns the hashes the TLSA pin button needs.
func handleSSLProbe() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Accept either query-string (compatibility with the existing
		// PHP caller using GET-like semantics) or JSON body.
		var req sslProbeRequest
		if r.Method == http.MethodPost && r.Body != nil {
			_ = json.NewDecoder(r.Body).Decode(&req)
		}
		if r.URL.Query().Get("host") != "" {
			req.Host = r.URL.Query().Get("host")
		}
		if p := r.URL.Query().Get("port"); p != "" {
			fmt.Sscanf(p, "%d", &req.Port)
		}
		if v := r.URL.Query().Get("proto"); v != "" {
			req.Proto = v
		}
		if v := r.URL.Query().Get("starttls"); v != "" {
			req.StartTLS = v
		}

		host := strings.ToLower(strings.TrimSpace(req.Host))
		if host == "" || strings.ContainsAny(host, " \t\n\r;|`$<>'\"") {
			writeError(w, http.StatusBadRequest, "invalid host")
			return
		}
		if req.Port <= 0 || req.Port > 65535 {
			req.Port = 443
		}
		proto := strings.ToLower(req.Proto)
		if proto == "" {
			proto = "tcp"
		}
		if proto != "tcp" && proto != "udp" {
			writeError(w, http.StatusBadRequest, "proto must be tcp or udp")
			return
		}
		starttls := strings.ToLower(req.StartTLS)
		if starttls == "" {
			starttls = "none"
		}
		switch starttls {
		case "none", "smtp", "imap", "ldap":
		default:
			writeError(w, http.StatusBadRequest, "starttls must be none|smtp|imap|ldap")
			return
		}

		ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
		defer cancel()

		addr := net.JoinHostPort(host, fmt.Sprintf("%d", req.Port))
		dialer := &net.Dialer{Timeout: 5 * time.Second}

		var tlsConn *tls.Conn
		tlsCfg := &tls.Config{
			InsecureSkipVerify: true, // intentional — DANE probes self-signed too
			ServerName:         host,
			MinVersion:         tls.VersionTLS10,
		}

		if starttls == "none" {
			rawTLS, err := tls.DialWithDialer(dialer, proto, addr, tlsCfg)
			if err != nil {
				writeError(w, http.StatusBadGateway, "tls dial failed: "+err.Error())
				return
			}
			defer rawTLS.Close()
			tlsConn = rawTLS
		} else {
			raw, err := dialer.DialContext(ctx, proto, addr)
			if err != nil {
				writeError(w, http.StatusBadGateway, "dial failed: "+err.Error())
				return
			}
			_ = raw.SetDeadline(time.Now().Add(6 * time.Second))
			if err := runStartTLS(raw, starttls); err != nil {
				_ = raw.Close()
				writeError(w, http.StatusBadGateway, "starttls failed: "+err.Error())
				return
			}
			_ = raw.SetDeadline(time.Time{})
			c := tls.Client(raw, tlsCfg)
			if err := c.HandshakeContext(ctx); err != nil {
				_ = c.Close()
				writeError(w, http.StatusBadGateway, "tls handshake failed: "+err.Error())
				return
			}
			defer c.Close()
			tlsConn = c
		}

		state := tlsConn.ConnectionState()
		if len(state.PeerCertificates) == 0 {
			writeError(w, http.StatusBadGateway, "no peer certificate received")
			return
		}
		leaf := state.PeerCertificates[0]

		// Cert SHA hashes over full DER.
		der := leaf.Raw
		certSha256 := sha256.Sum256(der)
		certSha512 := sha512.Sum512(der)

		// SPKI hashes — TLSA selector=1 ("SPKI") matches this.
		spkiSha256 := sha256.Sum256(leaf.RawSubjectPublicKeyInfo)
		spkiSha512 := sha512.Sum512(leaf.RawSubjectPublicKeyInfo)

		// PEM the public key for inspection / debugging.
		pubPEM := pem.EncodeToMemory(&pem.Block{
			Type:  "PUBLIC KEY",
			Bytes: leaf.RawSubjectPublicKeyInfo,
		})

		san := append([]string{}, leaf.DNSNames...)

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":           true,
			"host":         host,
			"port":         req.Port,
			"proto":        proto,
			"starttls":     starttls,
			"cert_sha256":  hex.EncodeToString(certSha256[:]),
			"cert_sha512":  hex.EncodeToString(certSha512[:]),
			"spki_sha256":  hex.EncodeToString(spkiSha256[:]),
			"spki_sha512":  hex.EncodeToString(spkiSha512[:]),
			"pubkey_pem":   string(pubPEM),
			"subject":      leaf.Subject.CommonName,
			"san":          san,
			"issuer":       leaf.Issuer.CommonName,
			"not_before":   leaf.NotBefore.UTC().Format(time.RFC3339),
			"not_after":    leaf.NotAfter.UTC().Format(time.RFC3339),
			"chain_len":    len(state.PeerCertificates),
			"tls_version":  state.Version,
			"cipher_suite": tls.CipherSuiteName(state.CipherSuite),
		})
	}
}

// registerSSLProbeRoute wires the /ssl/probe endpoint onto the shared mux.
// We accept GET (for the simple query-string flow used by bind_agent today)
// AND POST so the documented JSON body works.
func registerSSLProbeRoute(mux *http.ServeMux) {
	mux.HandleFunc("GET /ssl/probe", handleSSLProbe())
	mux.HandleFunc("POST /ssl/probe", handleSSLProbe())
}
