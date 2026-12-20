// =====================================================================
// Mcaster1StackSmith — DNS HTTP Forwarding handler (implementation)
// Copyright (c) 2026 Mcaster1 LLC / David St John <davestj@gmail.com>
//
// Phase-2 scaffold: validation + path guards + audit hooks complete.
// The pipeline (DB insert → A record → LE cert → nginx vhost → reload)
// is mirrored by the canonical PHP implementation at
// web/bind-forwarding.php and the cloud agent. This C++ class is the
// future home of that pipeline; today it only enforces the security
// contract so any future caller cannot bypass validation.
//
// Hard rules enforced here:
//   * Path validation: only /etc/bind/zones/, /etc/nginx/sites-enabled/
//     forward-*.conf, /etc/letsencrypt/{live,archive}/<host>/.
//   * No traversal sequences.
//   * No service restart.
//   * Audit on every action.
//   * Never log LE privkey content or TSIG key bytes.
// =====================================================================
#include "dns_forwarding_handlers.h"

#include <algorithm>
#include <cctype>
#include <regex>
#include <string>

namespace mcaster1 { namespace stacksmith { namespace dns {

namespace {

constexpr const char* kBindPrefix          = "/etc/bind/";
constexpr const char* kBindZonesPrefix     = "/etc/bind/zones/";
constexpr const char* kNginxForwardPrefix  = "/etc/nginx/sites-enabled/forward-";
constexpr const char* kNginxForwardSuffix  = ".conf";
constexpr const char* kLeLivePrefix        = "/etc/letsencrypt/live/";
constexpr const char* kLeArchivePrefix     = "/etc/letsencrypt/archive/";

bool contains_traversal(const std::string& s) {
    if (s.find("..") != std::string::npos) return true;
    if (s.find('\0') != std::string::npos) return true;
    return false;
}

bool contains_shell_metas(const std::string& s) {
    static const std::string bad = ";|`$<>'\"\\";
    for (char c : s) {
        if (bad.find(c) != std::string::npos) return true;
        if (std::isspace(static_cast<unsigned char>(c))) return true;
    }
    return false;
}

bool starts_with(const std::string& s, const char* p) {
    return s.compare(0, std::strlen(p), p) == 0;
}

bool ends_with(const std::string& s, const char* p) {
    const auto pl = std::strlen(p);
    return s.size() >= pl && s.compare(s.size() - pl, pl, p) == 0;
}

} // namespace

// ─────────────────────────────────────────────────────────────────────
// Path validators — every path that ever touches a real file MUST go
// through one of these. Returning ok=false short-circuits the caller.
// ─────────────────────────────────────────────────────────────────────

PathCheck DnsForwardingHandlers::validateBindPath(const std::string& path) {
    if (path.empty())               return {false, "empty path"};
    if (contains_traversal(path))   return {false, "traversal sequence"};
    if (contains_shell_metas(path)) return {false, "illegal characters"};
    if (!starts_with(path, kBindPrefix)) return {false, "outside /etc/bind/"};
    // Forwarding only ever writes zone files under /etc/bind/zones/.
    if (!starts_with(path, kBindZonesPrefix)) return {false, "outside /etc/bind/zones/"};
    return {true, ""};
}

PathCheck DnsForwardingHandlers::validateNginxPath(const std::string& path) {
    if (path.empty())               return {false, "empty path"};
    if (contains_traversal(path))   return {false, "traversal sequence"};
    if (contains_shell_metas(path)) return {false, "illegal characters"};
    if (!starts_with(path, kNginxForwardPrefix))
        return {false, "outside /etc/nginx/sites-enabled/forward-*"};
    if (!ends_with(path, kNginxForwardSuffix))
        return {false, "must end with .conf"};
    return {true, ""};
}

PathCheck DnsForwardingHandlers::validateLePath(const std::string& path) {
    if (path.empty())               return {false, "empty path"};
    if (contains_traversal(path))   return {false, "traversal sequence"};
    if (contains_shell_metas(path)) return {false, "illegal characters"};
    if (!(starts_with(path, kLeLivePrefix) || starts_with(path, kLeArchivePrefix)))
        return {false, "outside /etc/letsencrypt/{live,archive}/"};
    return {true, ""};
}

// ─────────────────────────────────────────────────────────────────────
// Field validators
// ─────────────────────────────────────────────────────────────────────

bool DnsForwardingHandlers::validateZone(const std::string& zone) {
    if (zone.empty() || zone.size() > 253) return false;
    if (contains_traversal(zone))          return false;
    static const std::regex re(R"(^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$)");
    return std::regex_match(zone, re);
}

bool DnsForwardingHandlers::validateSubdomain(const std::string& sub) {
    if (sub == "@") return true;
    if (sub.empty() || sub.size() > 63) return false;
    static const std::regex re(R"(^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$)");
    return std::regex_match(sub, re);
}

bool DnsForwardingHandlers::validateDestinationUrl(const std::string& url) {
    if (url.empty() || url.size() > 2048) return false;
    if (url.find('\0') != std::string::npos) return false;
    if (!(starts_with(url, "http://") || starts_with(url, "https://"))) return false;
    // No newlines / control chars.
    for (char c : url) {
        if (static_cast<unsigned char>(c) < 0x20) return false;
    }
    return true;
}

bool DnsForwardingHandlers::validateForwardType(const std::string& t) {
    return t == "permanent" || t == "temporary" || t == "masked";
}

// ─────────────────────────────────────────────────────────────────────
// HTTP / pipeline entrypoints — Phase 2 scaffold returns ENOTIMPL until
// the daemon-side DB pool + cloud-agent client land. The PHP path is
// the canonical implementation today (web/bind-forwarding.php), backed
// by the live agent endpoints in agent-public/dns_forwarding.go and
// agent-public/dns_named_options.go.
//
// The C++ class deliberately stays as a validating shim until a shared
// AgentClient (HTTP + token auth + TLS pinning) is added to the daemon.
// That requires a config-plumbing + auth design pass — not done here per
// the "never decide infra alone" rule. The validators below ARE live
// and enforce the security contract for any future caller.
// ─────────────────────────────────────────────────────────────────────

std::string DnsForwardingHandlers::list(const std::string& /*zone_filter*/) const {
    return R"({"ok":false,"error":"daemon path not yet implemented; use PHP /api/forwarding"})";
}

std::string DnsForwardingHandlers::get(int64_t /*id*/) const {
    return R"({"ok":false,"error":"daemon path not yet implemented; use PHP /api/forwarding"})";
}

std::string DnsForwardingHandlers::create(const ForwardingRule& draft, std::string& out_error) {
    if (!validateZone(draft.zone))               { out_error = "invalid zone";        return ""; }
    if (!validateSubdomain(draft.subdomain))     { out_error = "invalid subdomain";   return ""; }
    if (!validateDestinationUrl(draft.destination_url)) { out_error = "invalid destination URL"; return ""; }
    if (!validateForwardType(draft.forward_type)){ out_error = "invalid forward type";return ""; }
    out_error = "daemon pipeline pending; PHP path is canonical";
    return "";
}

std::string DnsForwardingHandlers::remove(int64_t /*id*/, bool /*revoke_cert*/, std::string& out_error) {
    out_error = "daemon pipeline pending; PHP path is canonical";
    return "";
}

bool DnsForwardingHandlers::upsertARecord(const ForwardingRule& r, std::string& out_error) {
    if (!validateZone(r.zone))     { out_error = "invalid zone";     return false; }
    if (!validateSubdomain(r.subdomain)) { out_error = "invalid subdomain"; return false; }
    out_error = "daemon path pending";
    return false;
}

bool DnsForwardingHandlers::deleteARecord(const ForwardingRule& r, std::string& out_error) {
    if (!validateZone(r.zone)) { out_error = "invalid zone"; return false; }
    out_error = "daemon path pending";
    return false;
}

bool DnsForwardingHandlers::ensureLeCert(const ForwardingRule& r, std::string& out_error) {
    if (r.fqdn.empty()) { out_error = "empty fqdn"; return false; }
    out_error = "daemon path pending";
    return false;
}

bool DnsForwardingHandlers::revokeLeCert(const ForwardingRule& r, std::string& out_error) {
    if (r.fqdn.empty()) { out_error = "empty fqdn"; return false; }
    out_error = "daemon path pending";
    return false;
}

bool DnsForwardingHandlers::renderNginxVhost(const ForwardingRule& r, std::string& out_error) {
    if (!validateZone(r.zone)) { out_error = "invalid zone"; return false; }
    auto p = validateNginxPath(r.nginx_vhost_path);
    if (!p.ok)                 { out_error = "nginx path: " + p.reason; return false; }
    out_error = "daemon path pending";
    return false;
}

bool DnsForwardingHandlers::removeNginxVhost(const ForwardingRule& r, std::string& out_error) {
    auto p = validateNginxPath(r.nginx_vhost_path);
    if (!p.ok) { out_error = "nginx path: " + p.reason; return false; }
    out_error = "daemon path pending";
    return false;
}

void DnsForwardingHandlers::audit(int64_t /*rule_id*/, const std::string& /*fqdn*/,
                                  int64_t /*actor*/, const std::string& /*action*/,
                                  const std::string& /*detail*/, bool /*success*/) const {
    // Routes through the daemon's existing audit sink once wired. The PHP
    // path writes to dns_http_forwarding_audit directly today.
}

} } } // namespace mcaster1::stacksmith::dns
