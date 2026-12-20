// =====================================================================
// Mcaster1StackSmith — DNS HTTP Forwarding handler
// Copyright (c) 2026 Mcaster1 LLC / David St John <davestj@gmail.com>
//
// GoDaddy-style HTTP forwarding rules (301 / 302 / masked-iframe). The
// PHP page web/bind-forwarding.php is the canonical implementation today;
// this header/source pair scaffolds the future C++ migration so the
// Celenite-stack daemon can own the rule lifecycle directly.
//
// IMPORTANT — design contract:
//   * Path validation is enforced for every file written: only
//       /etc/bind/zones/db.<zone>
//       /etc/nginx/sites-enabled/forward-<zone>.conf
//       /etc/letsencrypt/live/<host>/...
//       /etc/letsencrypt/archive/<host>/...
//     Anything outside these prefixes must be REJECTED before any I/O.
//   * No traversal: reject any input containing "..".
//   * Never echo TSIG bytes or Let's Encrypt private-key contents to
//     logs, JSON responses, or audit rows.
//   * Service control is restricted to `nginx -s reload` and
//     `rndc reload <zone>` — never restart, ever.
//
// This class does NOT modify the existing DnsApi. It is a NEW handler
// (`/api/dns/v1/forwarding/*`) registered alongside DnsApi by the
// daemon's router.
// =====================================================================
#pragma once

#include <string>
#include <vector>
#include <optional>
#include <cstdint>

namespace mcaster1 { namespace stacksmith { namespace dns {

// One redirect rule.
struct ForwardingRule {
    int64_t     id              = 0;
    std::string zone;                       // "mcaster1.net"
    std::string subdomain       = "@";      // "@" for apex, else label
    std::string fqdn;                       // "redirect-test.mcaster1.net"
    std::string scheme          = "https";  // "http" | "https"
    std::string destination_url;            // "https://example.com"
    std::string forward_type    = "permanent"; // permanent | temporary | masked
    std::string a_record_target = "15.204.91.208";
    bool        a_record_added  = false;
    std::string nginx_vhost_path;           // /etc/nginx/sites-enabled/forward-<zone>.conf
    std::string le_cert_name;               // <host>.<zone>
    bool        le_cert_issued  = false;
    std::string status          = "pending";
    std::string last_error;
    int64_t     created_by      = 0;
};

// Result of a path-validation pass.
struct PathCheck {
    bool        ok = false;
    std::string reason;
};

class DnsForwardingHandlers {
public:
    DnsForwardingHandlers() = default;
    ~DnsForwardingHandlers() = default;

    // ── HTTP entrypoints (bound by the daemon's router) ─────────────────
    // GET  /api/dns/v1/forwarding             list all rules
    // GET  /api/dns/v1/forwarding?zone=<zone> list rules for a zone
    // POST /api/dns/v1/forwarding             create a rule (full pipeline)
    // GET  /api/dns/v1/forwarding/<id>        fetch single rule
    // POST /api/dns/v1/forwarding/<id>/delete delete (nginx + DB + optional cert revoke)
    //
    // These return JSON only. The implementation lives in the .cpp file.
    std::string list(const std::string& zone_filter) const;
    std::string get(int64_t id) const;
    std::string create(const ForwardingRule& draft, std::string& out_error);
    std::string remove(int64_t id, bool revoke_cert, std::string& out_error);

    // ── Side-effect helpers (each called by create/remove) ──────────────
    // 1. Insert / update the <host> A record in /etc/bind/zones/db.<zone>,
    //    bump SOA serial, then `rndc reload <zone>`. NO restart.
    bool upsertARecord(const ForwardingRule& r, std::string& out_error);
    bool deleteARecord(const ForwardingRule& r, std::string& out_error);

    // 2. Issue / verify Let's Encrypt cert via certbot-webroot at
    //    /var/www/letsencrypt. No-op if a valid cert already exists.
    bool ensureLeCert(const ForwardingRule& r, std::string& out_error);
    bool revokeLeCert(const ForwardingRule& r, std::string& out_error);

    // 3. Render the nginx vhost from etc/nginx-templates/forward.conf.tmpl
    //    and drop it at /etc/nginx/sites-enabled/forward-<zone>.conf, then
    //    `nginx -t && nginx -s reload`. Reload, never restart.
    bool renderNginxVhost(const ForwardingRule& r, std::string& out_error);
    bool removeNginxVhost(const ForwardingRule& r, std::string& out_error);

    // ── Validation ──────────────────────────────────────────────────────
    static PathCheck validateBindPath(const std::string& path);    // /etc/bind/...
    static PathCheck validateNginxPath(const std::string& path);   // /etc/nginx/sites-enabled/forward-*.conf
    static PathCheck validateLePath(const std::string& path);      // /etc/letsencrypt/{live,archive}/<host>/...
    static bool      validateZone(const std::string& zone);
    static bool      validateSubdomain(const std::string& sub);
    static bool      validateDestinationUrl(const std::string& url);
    static bool      validateForwardType(const std::string& t);

    // ── Audit ───────────────────────────────────────────────────────────
    void audit(int64_t rule_id, const std::string& fqdn, int64_t actor,
               const std::string& action, const std::string& detail,
               bool success) const;

private:
    // No-op placeholder; the real implementation will hold a connection
    // pool handle from the existing daemon DB layer.
    void* db_handle_ = nullptr;
};

} } } // namespace mcaster1::stacksmith::dns
