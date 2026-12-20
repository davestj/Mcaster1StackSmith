/*
 * Mcaster1StackSmith — DevSecOps Container & Infrastructure Management Platform
 * Copyright (c) 2026 MCaster1 LLC / David St John <davestj@gmail.com>
 * Celenite Stack: C++ HTTPS daemon + FastCGI to PHP-FPM + Docker Engine API client
 */
#include <iostream>
#include <fstream>
#include <sstream>
#include <string>
#include <map>
#include <vector>
#include <thread>
#include <atomic>
#include <algorithm>
#include <cstring>
#include <cerrno>
#include <cctype>
#include <climits>
#include <csignal>
#include <sys/socket.h>
#include <sys/un.h>
#include <sys/stat.h>
#include <netinet/in.h>
#include <arpa/inet.h>
#include <unistd.h>
#include <openssl/ssl.h>
#include <openssl/err.h>
#include <yaml-cpp/yaml.h>

// ═══ Config ═══
struct AppConfig {
    std::string app_name = "Mcaster1StackSmith";
    std::string bind_addr = "0.0.0.0";
    uint16_t port = 9580;
    uint16_t api_port = 9581;
    bool enable_https = true;
    std::string tls_cert, tls_key, web_root, fcgi_socket;
    std::string log_dir = "./logs";
    std::string docker_socket = "/var/run/docker.sock";
    int stats_interval = 30;
};
static AppConfig g_cfg;

void load_config(const std::string& path) {
    YAML::Node y = YAML::LoadFile(path);
    if (y["app_name"]) g_cfg.app_name = y["app_name"].as<std::string>();
    auto h = y["http"];
    if (h) {
        if (h["bind_addr"]) g_cfg.bind_addr = h["bind_addr"].as<std::string>();
        if (h["port"]) g_cfg.port = h["port"].as<uint16_t>();
        if (h["api_port"]) g_cfg.api_port = h["api_port"].as<uint16_t>();
        if (h["enable_https"]) g_cfg.enable_https = h["enable_https"].as<bool>();
        if (h["tls_cert"]) g_cfg.tls_cert = h["tls_cert"].as<std::string>();
        if (h["tls_key"]) g_cfg.tls_key = h["tls_key"].as<std::string>();
        if (h["web_root"]) g_cfg.web_root = h["web_root"].as<std::string>();
        if (h["fastcgi_socket"]) g_cfg.fcgi_socket = h["fastcgi_socket"].as<std::string>();
    }
    auto d = y["docker"];
    if (d) {
        if (d["socket"]) g_cfg.docker_socket = d["socket"].as<std::string>();
        if (d["stats_interval_secs"]) g_cfg.stats_interval = d["stats_interval_secs"].as<int>();
    }
    auto l = y["log"];
    if (l && l["dir"]) g_cfg.log_dir = l["dir"].as<std::string>();
}

// ═══ Logger ═══
static std::ofstream g_log_file;
void log_msg(const std::string& level, const std::string& msg) {
    time_t now = time(nullptr); char ts[32];
    strftime(ts, sizeof(ts), "%Y-%m-%dT%H:%M:%SZ", gmtime(&now));
    std::string line = std::string(ts) + " [" + level + "] " + msg + "\n";
    if (g_log_file.is_open()) g_log_file << line << std::flush;
    std::cerr << line;
}
#define LOG_INFO(m) log_msg("INFO", m)
#define LOG_WARN(m) log_msg("WARN", m)
#define LOG_ERROR(m) log_msg("ERROR", m)

// ═══ HTTP types ═══
struct HttpReq {
    std::string method, path, query, body, remote_addr;
    std::map<std::string, std::string> headers;
    std::string header(const std::string& k) const {
        std::string lk = k; std::transform(lk.begin(), lk.end(), lk.begin(), ::tolower);
        auto it = headers.find(lk); return it != headers.end() ? it->second : "";
    }
};
struct HttpRes {
    int status = 200; std::string content_type = "text/html; charset=UTF-8";
    std::map<std::string, std::string> headers; std::string body;
};

// ═══ Parse/Build HTTP ═══
static constexpr int MAX_BODY = 12 * 1024 * 1024;
HttpReq parse_request(const std::string& raw) {
    HttpReq req; std::istringstream ss(raw); std::string line;
    if (!std::getline(ss, line)) return req;
    if (!line.empty() && line.back() == '\r') line.pop_back();
    std::istringstream rl(line); std::string fp; rl >> req.method >> fp;
    auto q = fp.find('?');
    if (q != std::string::npos) { req.path = fp.substr(0, q); req.query = fp.substr(q+1); }
    else req.path = fp;
    int cl = 0;
    while (std::getline(ss, line)) {
        if (!line.empty() && line.back() == '\r') line.pop_back();
        if (line.empty()) break;
        auto c = line.find(':'); if (c == std::string::npos) continue;
        std::string k = line.substr(0, c), v = line.substr(c+1);
        auto lv = v.find_first_not_of(" \t"); if (lv != std::string::npos) v = v.substr(lv);
        std::transform(k.begin(), k.end(), k.begin(), ::tolower);
        req.headers[k] = v;
        if (k == "content-length") try { cl = std::stoi(v); if (cl > MAX_BODY) cl = MAX_BODY; } catch(...) {}
    }
    if (cl > 0) { std::string r(std::istreambuf_iterator<char>(ss), {}); req.body = r.substr(0, (size_t)cl); }
    return req;
}
std::string build_response(const HttpRes& res) {
    static const std::map<int,std::string> R = {
        {200,"OK"},{201,"Created"},{204,"No Content"},{301,"Moved Permanently"},{302,"Found"},
        {400,"Bad Request"},{401,"Unauthorized"},{403,"Forbidden"},{404,"Not Found"},{500,"Internal Server Error"},{502,"Bad Gateway"}
    };
    auto it = R.find(res.status); std::string reason = it != R.end() ? it->second : "Unknown";
    std::ostringstream o;
    o << "HTTP/1.1 " << res.status << " " << reason << "\r\n"
      << "Content-Type: " << res.content_type << "\r\n"
      << "Content-Length: " << res.body.size() << "\r\n"
      << "Connection: close\r\n";
    for (auto& [k,v] : res.headers) o << k << ": " << v << "\r\n";
    o << "\r\n" << res.body;
    return o.str();
}

// ═══ JSON helper ═══
HttpRes json_ok(const std::string& body) { return {200, "application/json", {}, body}; }
HttpRes json_err(int code, const std::string& msg) {
    return {code, "application/json", {}, "{\"ok\":false,\"error\":\"" + msg + "\"}"}; }

// ═══ MIME ═══
std::string get_mime(const std::string& ext) {
    static const std::map<std::string,std::string> m = {
        {".html","text/html; charset=UTF-8"},{".css","text/css"},{".js","application/javascript"},
        {".svg","image/svg+xml"},{".ico","image/x-icon"},{".png","image/png"},
        {".jpg","image/jpeg"},{".gif","image/gif"},{".webp","image/webp"},
        {".woff2","font/woff2"},{".json","application/json"},{".txt","text/plain; charset=UTF-8"},
    };
    auto it = m.find(ext); return it != m.end() ? it->second : "application/octet-stream";
}

// ═══ Static file serving ═══
HttpRes serve_static(const HttpReq& req) {
    std::string cand = g_cfg.web_root + req.path;
    char resolved[PATH_MAX]{}; if (!realpath(cand.c_str(), resolved))
        return json_err(404, "Not Found");
    std::string fp = resolved;
    if (fp.rfind(g_cfg.web_root, 0) != 0) return json_err(403, "Forbidden");
    struct stat st{}; if (stat(fp.c_str(), &st) != 0 || !S_ISREG(st.st_mode))
        return json_err(404, "Not Found");
    std::ifstream f(fp, std::ios::binary); if (!f) return json_err(500, "Cannot open");
    std::ostringstream ss; ss << f.rdbuf();
    auto dot = fp.rfind('.'); std::string ext = dot != std::string::npos ? fp.substr(dot) : "";
    std::transform(ext.begin(), ext.end(), ext.begin(), ::tolower);
    return {200, get_mime(ext), {{"Cache-Control","public, max-age=3600"}}, ss.str()};
}

// ═══ FastCGI ═══
namespace {
constexpr uint8_t FV=1,FB=1,FE=3,FP=4,FI=5,FO=6,FS=7; constexpr uint16_t FID=1,FR=1;
std::string fcgi_rec(uint8_t t, const std::string& c) {
    uint16_t l=(uint16_t)c.size(); std::string r(8,'\0');
    r[0]=FV;r[1]=t;r[2]=(FID>>8)&0xFF;r[3]=FID&0xFF;r[4]=(l>>8)&0xFF;r[5]=l&0xFF;
    return r+c;
}
std::string fcgi_el(size_t l) {
    if (l<128) return std::string(1,(char)l);
    std::string s(4,'\0');
    s[0]=(char)(((l>>24)&0xFF)|0x80);s[1]=(char)((l>>16)&0xFF);s[2]=(char)((l>>8)&0xFF);s[3]=(char)(l&0xFF);
    return s;
}
std::string fcgi_nv(const std::string& n, const std::string& v) { return fcgi_el(n.size())+fcgi_el(v.size())+n+v; }
bool recv_all(int s, char* b, size_t n) {
    size_t g=0; while(g<n){ssize_t r=recv(s,b+g,n-g,0);if(r<=0)return false;g+=(size_t)r;} return true;
}
}

HttpRes fcgi_proxy(const HttpReq& req) {
    if (g_cfg.fcgi_socket.empty()) return json_err(500, "FCGI not configured");
    std::string script = g_cfg.web_root + req.path;
    { char r[PATH_MAX]{}; if(!realpath(script.c_str(),r)) return json_err(404, "Not Found");
      if(std::string(r).rfind(g_cfg.web_root,0)!=0) return json_err(403, "Forbidden"); }
    struct stat st{}; if(stat(script.c_str(),&st)!=0||!S_ISREG(st.st_mode))
        return json_err(404, "Not Found");

    std::string params; auto add=[&](const std::string&k,const std::string&v){params+=fcgi_nv(k,v);};
    add("GATEWAY_INTERFACE","CGI/1.1"); add("SERVER_SOFTWARE",g_cfg.app_name+"/1.0");
    add("SERVER_PROTOCOL","HTTP/1.1"); add("REQUEST_METHOD",req.method);
    add("SCRIPT_FILENAME",script); add("SCRIPT_NAME",req.path);
    add("REQUEST_URI",req.path+(req.query.empty()?"":"?"+req.query));
    add("QUERY_STRING",req.query); add("DOCUMENT_ROOT",g_cfg.web_root);
    add("REDIRECT_STATUS","200"); add("HTTPS","on");
    std::string host=req.header("host"); add("SERVER_NAME",host.empty()?"localhost":host);
    add("SERVER_PORT",std::to_string(g_cfg.port));
    add("REMOTE_ADDR",req.remote_addr.empty()?"127.0.0.1":req.remote_addr);
    if(!req.body.empty()){add("CONTENT_LENGTH",std::to_string(req.body.size()));
        std::string ct=req.header("content-type"); if(!ct.empty()) add("CONTENT_TYPE",ct);}
    for(auto&[k,v]:req.headers){if(k=="content-type"||k=="content-length")continue;
        std::string env="HTTP_"; for(char c:k) env+=(c=='-')?'_':(char)::toupper(c); add(env,v);}

    int sock=socket(AF_UNIX,SOCK_STREAM,0);
    if(sock<0) return json_err(500, "socket() failed");
    struct sockaddr_un a{}; a.sun_family=AF_UNIX;
    std::strncpy(a.sun_path,g_cfg.fcgi_socket.c_str(),sizeof(a.sun_path)-1);
    if(connect(sock,(struct sockaddr*)&a,sizeof(a))<0){close(sock);
        return json_err(502, "PHP-FPM connect failed");}

    std::string bb(8,'\0'); bb[0]=(FR>>8)&0xFF; bb[1]=FR&0xFF;
    auto r=fcgi_rec(FB,bb); send(sock,r.c_str(),r.size(),0);
    size_t off=0; while(off<params.size()){size_t ch=std::min(params.size()-off,size_t(65535));
        auto rc=fcgi_rec(FP,params.substr(off,ch)); send(sock,rc.c_str(),rc.size(),0); off+=ch;}
    auto ep=fcgi_rec(FP,""); send(sock,ep.c_str(),ep.size(),0);
    if(!req.body.empty()){off=0; while(off<req.body.size()){size_t ch=std::min(req.body.size()-off,size_t(65535));
        auto rc=fcgi_rec(FI,req.body.substr(off,ch)); send(sock,rc.c_str(),rc.size(),0); off+=ch;}}
    auto es=fcgi_rec(FI,""); send(sock,es.c_str(),es.size(),0);

    std::string php_out; bool done=false;
    while(!done){char hdr[8]{}; if(!recv_all(sock,hdr,8))break;
        uint8_t rt=(uint8_t)hdr[1]; uint16_t cl=(uint16_t)(((uint8_t)hdr[4]<<8)|(uint8_t)hdr[5]);
        uint8_t pl=(uint8_t)hdr[6]; std::string content(cl,'\0');
        if(cl>0&&!recv_all(sock,&content[0],cl))break;
        if(pl>0){char pad[256]{}; recv_all(sock,pad,pl);}
        if(rt==FO) php_out+=content;
        else if(rt==FS&&!content.empty()) LOG_WARN("FCGI stderr ["+req.path+"]: "+content);
        else if(rt==FE) done=true;}
    close(sock);

    HttpRes res; res.status=200; res.content_type="text/html; charset=UTF-8";
    size_t sep=php_out.find("\r\n\r\n"); size_t sl=4;
    if(sep==std::string::npos){sep=php_out.find("\n\n");sl=2;}
    if(sep==std::string::npos){res.body=php_out;return res;}
    std::string hb=php_out.substr(0,sep); res.body=php_out.substr(sep+sl);
    std::istringstream hs(hb); std::string line;
    while(std::getline(hs,line)){if(!line.empty()&&line.back()=='\r')line.pop_back();
        if(line.empty())continue;
        if(line.rfind("Status:",0)==0){try{res.status=std::stoi(line.substr(8));}catch(...){}continue;}
        if(line.rfind("HTTP/",0)==0){auto sp=line.find(' ');
            if(sp!=std::string::npos)try{res.status=std::stoi(line.substr(sp+1));}catch(...){}continue;}
        auto c=line.find(':'); if(c==std::string::npos)continue;
        std::string k=line.substr(0,c),v=line.substr(c+1);
        auto lv=v.find_first_not_of(" \t"); if(lv!=std::string::npos) v=v.substr(lv);
        std::string kl=k; std::transform(kl.begin(),kl.end(),kl.begin(),::tolower);
        if(kl=="content-type") res.content_type=v;
        else if(kl!="content-length") res.headers[k]=v;}
    return res;
}

// ═══ Docker Engine API client (Unix socket HTTP) ═══
std::string docker_api(const std::string& method, const std::string& endpoint, const std::string& body = "") {
    int sock = socket(AF_UNIX, SOCK_STREAM, 0);
    if (sock < 0) return "{\"error\":\"socket() failed\"}";
    struct sockaddr_un addr{}; addr.sun_family = AF_UNIX;
    std::strncpy(addr.sun_path, g_cfg.docker_socket.c_str(), sizeof(addr.sun_path)-1);
    if (connect(sock, (struct sockaddr*)&addr, sizeof(addr)) < 0) {
        close(sock); return "{\"error\":\"Docker socket connect failed\"}"; }

    std::ostringstream req;
    req << method << " " << endpoint << " HTTP/1.1\r\n"
        << "Host: localhost\r\n";
    if (!body.empty()) {
        req << "Content-Type: application/json\r\n"
            << "Content-Length: " << body.size() << "\r\n";
    }
    req << "Connection: close\r\n\r\n";
    if (!body.empty()) req << body;
    std::string wire = req.str();
    send(sock, wire.c_str(), wire.size(), 0);

    std::string response; char buf[8192];
    while (true) {
        ssize_t n = recv(sock, buf, sizeof(buf), 0);
        if (n <= 0) break;
        response.append(buf, (size_t)n);
    }
    close(sock);

    // Strip HTTP headers
    auto sep = response.find("\r\n\r\n");
    if (sep == std::string::npos) return response;
    std::string headers_str = response.substr(0, sep);
    std::string body_raw = response.substr(sep + 4);

    // Check if chunked transfer encoding
    std::string hdrs_lower = headers_str;
    std::transform(hdrs_lower.begin(), hdrs_lower.end(), hdrs_lower.begin(), ::tolower);
    if (hdrs_lower.find("transfer-encoding: chunked") != std::string::npos) {
        // Decode chunked body
        std::string decoded; size_t pos = 0;
        while (pos < body_raw.size()) {
            auto crlf = body_raw.find("\r\n", pos);
            if (crlf == std::string::npos) break;
            std::string hex_str = body_raw.substr(pos, crlf - pos);
            unsigned long chunk_len = 0;
            try { chunk_len = std::stoul(hex_str, nullptr, 16); } catch(...) { break; }
            if (chunk_len == 0) break;
            pos = crlf + 2;
            if (pos + chunk_len <= body_raw.size()) decoded += body_raw.substr(pos, chunk_len);
            pos += chunk_len + 2; // skip trailing \r\n
        }
        return decoded;
    }
    return body_raw;
}

// ═══ System command executor — runs privileged commands as root ═══
// This is the core privilege boundary. PHP never calls shell_exec for system tools.
// Everything goes through these C++ handlers which run as root.

std::string exec_command(const std::string& cmd) {
    std::string result;
    FILE* pipe = popen(cmd.c_str(), "r");
    if (!pipe) return "{\"error\":\"popen failed\"}";
    char buf[4096];
    while (fgets(buf, sizeof(buf), pipe)) result += buf;
    int status = pclose(pipe);
    // Trim trailing newline
    while (!result.empty() && (result.back() == '\n' || result.back() == '\r')) result.pop_back();
    return result;
}

std::string json_escape(const std::string& s) {
    std::string out;
    for (char c : s) {
        if (c == '"') out += "\\\"";
        else if (c == '\\') out += "\\\\";
        else if (c == '\n') out += "\\n";
        else if (c == '\r') out += "\\r";
        else if (c == '\t') out += "\\t";
        else if ((unsigned char)c < 0x20) continue;
        else out += c;
    }
    return out;
}

// Helper: extract query param from req.query
std::string query_param(const HttpReq& req, const std::string& key) {
    std::string search = key + "=";
    auto pos = req.query.find(search);
    if (pos == std::string::npos) return "";
    auto start = pos + search.size();
    auto end = req.query.find('&', start);
    return req.query.substr(start, end == std::string::npos ? std::string::npos : end - start);
}

// SSH to remote host and run command
std::string ssh_exec(const std::string& user, const std::string& host, const std::string& cmd) {
    return exec_command("ssh -o ConnectTimeout=10 -o StrictHostKeyChecking=no -o BatchMode=yes " +
        user + "@" + host + " " + cmd);
}

// ═══ IAM (Samba AD) — runs samba-tool as root ═══

HttpRes api_iam(const HttpReq& req) {
    std::string action = query_param(req, "action");
    if (action.empty()) return json_err(400, "missing action");

    if (action == "users") {
        std::string raw = exec_command("samba-tool user list 2>/dev/null");
        // Parse into JSON array
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            if (line.empty()) continue;
            // Get user details
            std::string info = exec_command("samba-tool user show '" + line + "' 2>/dev/null");
            std::string displayName, email;
            bool enabled = true;
            auto dnpos = info.find("displayName: ");
            if (dnpos != std::string::npos) { auto nl = info.find('\n', dnpos); displayName = info.substr(dnpos+13, nl-dnpos-13); }
            auto empos = info.find("mail: ");
            if (empos != std::string::npos) { auto nl = info.find('\n', empos); email = info.substr(empos+6, nl-empos-6); }
            auto uac = info.find("userAccountControl: ");
            if (uac != std::string::npos) { int val = std::stoi(info.substr(uac+20)); enabled = !(val & 2); }

            if (!first) json += ",";
            json += "{\"username\":\"" + json_escape(line) + "\",\"displayName\":\"" + json_escape(displayName) +
                    "\",\"email\":\"" + json_escape(email) + "\",\"enabled\":" + (enabled ? "true" : "false") + "}";
            first = false;
        }
        json += "]";
        return json_ok("{\"users\":" + json + ",\"count\":" + std::to_string(std::count(json.begin(), json.end(), '{')) + "}");
    }
    if (action == "groups") {
        std::string raw = exec_command("samba-tool group list 2>/dev/null");
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            if (line.empty()) continue;
            if (!first) json += ",";
            json += "{\"name\":\"" + json_escape(line) + "\"}";
            first = false;
        }
        json += "]";
        return json_ok("{\"groups\":" + json + ",\"count\":" + std::to_string(std::count(json.begin(), json.end(), '{')) + "}");
    }
    if (action == "group-members") {
        std::string group = query_param(req, "group");
        if (group.empty()) return json_err(400, "missing group");
        std::string raw = exec_command("samba-tool group listmembers '" + group + "' 2>/dev/null");
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            if (line.empty()) continue;
            if (!first) json += ",";
            json += "\"" + json_escape(line) + "\"";
            first = false;
        }
        json += "]";
        return json_ok("{\"group\":\"" + json_escape(group) + "\",\"members\":" + json + ",\"count\":" + std::to_string(std::count(json.begin(), json.end(), '"')/2) + "}");
    }
    if (action == "computers") {
        std::string raw = exec_command("samba-tool computer list 2>/dev/null");
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            if (line.empty()) continue;
            if (!first) json += ",";
            json += "\"" + json_escape(line) + "\"";
            first = false;
        }
        json += "]";
        return json_ok("{\"computers\":" + json + ",\"count\":" + std::to_string(std::count(json.begin(), json.end(), '"')/2) + "}");
    }
    if (action == "domain") {
        std::string level = exec_command("samba-tool domain level show 2>/dev/null");
        std::string info = exec_command("samba-tool domain info 127.0.0.1 2>/dev/null");
        std::string fsmo = exec_command("samba-tool fsmo show 2>/dev/null");
        return json_ok("{\"level\":\"" + json_escape(level) + "\",\"info\":\"" + json_escape(info) + "\",\"fsmo\":\"" + json_escape(fsmo) + "\"}");
    }
    return json_err(400, "unknown iam action: " + action);
}

// ═══ DNS (BIND + Samba) — runs dig, nsupdate, samba-tool dns, named-checkconf ═══

HttpRes api_dns(const HttpReq& req) {
    std::string action = query_param(req, "action");
    if (action.empty()) return json_err(400, "missing action");

    if (action == "zones") {
        std::string raw = exec_command("named-checkconf -l 2>/dev/null | grep -v 'localhost\\|127\\.in\\|0\\.in'");
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            std::istringstream ls(line);
            std::string name, type, file;
            ls >> name >> type >> file;
            if (name.empty()) continue;
            if (!first) json += ",";
            json += "{\"name\":\"" + json_escape(name) + "\",\"type\":\"" + json_escape(type) + "\",\"source\":\"bind\"}";
            first = false;
        }
        // Add AD zone
        if (!first) json += ",";
        json += "{\"name\":\"bthlcorp.local\",\"type\":\"master\",\"source\":\"ad\"}";
        json += "]";
        return json_ok("{\"zones\":" + json + "}");
    }
    if (action == "records") {
        std::string zone = query_param(req, "zone");
        if (zone.empty()) return json_err(400, "missing zone");
        std::string raw = exec_command("dig @127.0.0.1 '" + zone + "' AXFR +noall +answer 2>/dev/null");
        std::string json = "[";
        std::istringstream ss(raw);
        std::string line; bool first = true;
        while (std::getline(ss, line)) {
            // Parse: name TTL IN TYPE data
            std::istringstream ls(line);
            std::string name, ttl, cls, type, data;
            ls >> name >> ttl >> cls >> type;
            std::getline(ls, data);
            if (name.empty() || cls != "IN") continue;
            // Trim leading space from data
            auto sp = data.find_first_not_of(" \t");
            if (sp != std::string::npos) data = data.substr(sp);
            if (!first) json += ",";
            json += "{\"name\":\"" + json_escape(name) + "\",\"ttl\":" + ttl +
                    ",\"type\":\"" + json_escape(type) + "\",\"data\":\"" + json_escape(data) + "\"}";
            first = false;
        }
        json += "]";
        return json_ok("{\"zone\":\"" + json_escape(zone) + "\",\"records\":" + json + "}");
    }
    if (action == "lookup") {
        std::string host = query_param(req, "host");
        if (host.empty()) return json_err(400, "missing host");
        std::string a = exec_command("dig @127.0.0.1 '" + host + "' A +short 2>/dev/null");
        std::string ptr;
        if (!a.empty() && a.find('.') != std::string::npos) {
            ptr = exec_command("dig @127.0.0.1 -x '" + a + "' +short 2>/dev/null");
        }
        return json_ok("{\"host\":\"" + json_escape(host) + "\",\"a\":\"" + json_escape(a) + "\",\"ptr\":\"" + json_escape(ptr) + "\"}");
    }
    return json_err(400, "unknown dns action: " + action);
}

// ═══ K8s — runs kubectl + helm ═══

HttpRes api_k8s(const HttpReq& req) {
    std::string action = query_param(req, "action");
    if (action.empty()) return json_err(400, "missing action");
    std::string kc = "/etc/kubernetes-mcaster1k8.yaml";
    std::string kctl = "KUBECONFIG='" + kc + "' kubectl";
    std::string helm_cmd = "KUBECONFIG='" + kc + "' helm";

    // Read operations — return raw kubectl JSON
    if (action == "nodes") return json_ok(exec_command(kctl + " get nodes -o json 2>/dev/null"));
    if (action == "pods") {
        std::string ns = query_param(req, "ns");
        return json_ok(exec_command(ns.empty() ? kctl + " get pods -A -o json 2>/dev/null" : kctl + " get pods -n '" + ns + "' -o json 2>/dev/null"));
    }
    if (action == "services") return json_ok(exec_command(kctl + " get svc -A -o json 2>/dev/null"));
    if (action == "deployments") return json_ok(exec_command(kctl + " get deployments -A -o json 2>/dev/null"));
    if (action == "namespaces") return json_ok(exec_command(kctl + " get namespaces -o json 2>/dev/null"));
    if (action == "events") {
        std::string ns = query_param(req, "ns");
        return json_ok(exec_command(ns.empty() ? kctl + " get events -A --sort-by=.lastTimestamp -o json 2>/dev/null" : kctl + " get events -n '" + ns + "' --sort-by=.lastTimestamp -o json 2>/dev/null"));
    }
    if (action == "helm-releases") return json_ok(exec_command(helm_cmd + " list -A -o json 2>/dev/null"));
    if (action == "cluster-info") {
        std::string ver_raw = exec_command(kctl + " version -o json --client=false 2>/dev/null");
        std::string nodes = exec_command(kctl + " get nodes --no-headers 2>/dev/null");
        int total = 0, ready = 0;
        { std::istringstream ss(nodes); std::string l; while(std::getline(ss,l)) { if(!l.empty()) total++; if(l.find(" Ready")!=std::string::npos) ready++; } }
        int pods = std::stoi(exec_command(kctl + " get pods -A --no-headers 2>/dev/null | wc -l"));
        int svcs = std::stoi(exec_command(kctl + " get svc -A --no-headers 2>/dev/null | wc -l"));
        int nss = std::stoi(exec_command(kctl + " get ns --no-headers 2>/dev/null | wc -l"));
        // Extract version from JSON
        std::string ver = "unknown";
        auto gv = ver_raw.find("\"gitVersion\"");
        if (gv != std::string::npos) {
            auto q1 = ver_raw.find('"', gv+13);
            auto q2 = ver_raw.find('"', q1+1);
            if (q1 != std::string::npos && q2 != std::string::npos) ver = ver_raw.substr(q1+1, q2-q1-1);
        }
        return json_ok("{\"version\":\"" + ver + "\",\"nodes_total\":" + std::to_string(total) +
            ",\"nodes_ready\":" + std::to_string(ready) + ",\"pod_count\":" + std::to_string(pods) +
            ",\"svc_count\":" + std::to_string(svcs) + ",\"ns_count\":" + std::to_string(nss) +
            ",\"api_endpoint\":\"https://k8s.mcaster1.local:6443\"}");
    }
    return json_err(400, "unknown k8s action: " + action);
}

// ═══ VMs — runs virsh (KVM) + SSH to Hyper-V hosts ═══

HttpRes api_vms(const HttpReq& req) {
    std::string action = query_param(req, "action");
    if (action.empty()) return json_err(400, "missing action");

    if (action == "hosts") {
        std::string json = "[";
        // KVM hosts
        auto kvm_check = [&](const std::string& name, const std::string& ip) {
            std::string up = exec_command("ssh -o ConnectTimeout=5 -o BatchMode=yes dstjohn@" + ip + " 'uptime -p' 2>/dev/null");
            if (!json.empty() && json.back() != '[') json += ",";
            json += "{\"name\":\"" + name + "\",\"ip\":\"" + ip + "\",\"type\":\"kvm\",\"status\":\"" + (up.empty()?"offline":"online") + "\"}";
        };
        kvm_check("mc1desktop", "10.3.3.179");
        kvm_check("mc1-kvm-1", "10.3.3.228");
        // Hyper-V hosts
        auto hv_check = [&](const std::string& name, const std::string& ip) {
            std::string up = exec_command("ssh -o ConnectTimeout=5 -o BatchMode=yes Administrator@" + ip + " hostname 2>/dev/null");
            json += ",{\"name\":\"" + name + "\",\"ip\":\"" + ip + "\",\"type\":\"hyperv\",\"status\":\"" + (up.empty()?"offline":"online") + "\"}";
        };
        hv_check("SPIRITWALKER", "10.3.3.229");
        hv_check("GRRCORE", "10.5.5.41");
        json += "]";
        return json_ok("{\"hosts\":" + json + ",\"total\":4}");
    }
    return json_err(400, "unknown vms action: " + action);
}

// ═══ Original C++ API endpoints ═══
HttpRes api_health(const HttpReq&) {
    return json_ok("{\"ok\":true,\"app\":\"" + g_cfg.app_name + "\",\"version\":\"1.1.1-beta\",\"architecture\":\"celenite-stack\"}");
}

HttpRes api_docker_info(const HttpReq&) {
    std::string info = docker_api("GET", "/v1.45/info");
    return json_ok(info);
}

HttpRes api_containers(const HttpReq& req) {
    std::string all = (req.query.find("all=1") != std::string::npos) ? "true" : "false";
    std::string data = docker_api("GET", "/v1.45/containers/json?all=" + all);
    return json_ok(data);
}

HttpRes api_container_action(const HttpReq& req) {
    // /api/v1/containers/{id}/{action}
    // Parse: /api/v1/containers/abc123/start
    auto parts_str = req.path.substr(21); // after "/api/v1/containers/"
    auto slash = parts_str.find('/');
    if (slash == std::string::npos) return json_err(400, "Missing action");
    std::string cid = parts_str.substr(0, slash);
    std::string action = parts_str.substr(slash + 1);

    if (action == "start") {
        docker_api("POST", "/v1.45/containers/" + cid + "/start");
        LOG_INFO("Container " + cid + " started");
        return json_ok("{\"ok\":true,\"action\":\"start\",\"container\":\"" + cid + "\"}");
    } else if (action == "stop") {
        docker_api("POST", "/v1.45/containers/" + cid + "/stop");
        LOG_INFO("Container " + cid + " stopped");
        return json_ok("{\"ok\":true,\"action\":\"stop\",\"container\":\"" + cid + "\"}");
    } else if (action == "restart") {
        docker_api("POST", "/v1.45/containers/" + cid + "/restart");
        LOG_INFO("Container " + cid + " restarted");
        return json_ok("{\"ok\":true,\"action\":\"restart\",\"container\":\"" + cid + "\"}");
    } else if (action == "remove") {
        docker_api("DELETE", "/v1.45/containers/" + cid + "?force=true");
        LOG_INFO("Container " + cid + " removed");
        return json_ok("{\"ok\":true,\"action\":\"remove\",\"container\":\"" + cid + "\"}");
    } else if (action == "logs") {
        std::string logs = docker_api("GET", "/v1.45/containers/" + cid + "/logs?stdout=true&stderr=true&tail=100");
        // Docker logs API returns raw stream with 8-byte header per frame — strip headers
        std::string clean; size_t pos = 0;
        while (pos + 8 <= logs.size()) {
            uint32_t flen = ((uint8_t)logs[pos+4] << 24) | ((uint8_t)logs[pos+5] << 16) |
                            ((uint8_t)logs[pos+6] << 8)  | (uint8_t)logs[pos+7];
            pos += 8;
            if (pos + flen <= logs.size()) clean += logs.substr(pos, flen);
            pos += flen;
        }
        // Escape for JSON
        std::string escaped;
        for (char c : clean) {
            if (c == '"') escaped += "\\\"";
            else if (c == '\\') escaped += "\\\\";
            else if (c == '\n') escaped += "\\n";
            else if (c == '\r') escaped += "\\r";
            else if (c == '\t') escaped += "\\t";
            else if ((unsigned char)c < 0x20) continue;
            else escaped += c;
        }
        return json_ok("{\"ok\":true,\"container\":\"" + cid + "\",\"logs\":\"" + escaped + "\"}");
    } else if (action == "inspect") {
        std::string data = docker_api("GET", "/v1.45/containers/" + cid + "/json");
        return json_ok(data);
    } else if (action == "stats") {
        std::string data = docker_api("GET", "/v1.45/containers/" + cid + "/stats?stream=false");
        return json_ok(data);
    }
    return json_err(400, "Unknown action: " + action);
}

HttpRes api_images(const HttpReq&) {
    std::string data = docker_api("GET", "/v1.45/images/json");
    return json_ok(data);
}

HttpRes api_volumes(const HttpReq&) {
    std::string data = docker_api("GET", "/v1.45/volumes");
    return json_ok(data);
}

HttpRes api_networks(const HttpReq&) {
    std::string data = docker_api("GET", "/v1.45/networks");
    return json_ok(data);
}

// ═══ Dispatcher ═══
HttpRes dispatch(const HttpReq& req) {
    // CORS preflight
    if (req.method == "OPTIONS") {
        HttpRes r; r.status = 204;
        r.headers["Access-Control-Allow-Methods"] = "GET, POST, PUT, DELETE, OPTIONS";
        r.headers["Access-Control-Allow-Headers"] = "Content-Type, X-Requested-With, X-API-Token";
        return r;
    }

    // C++ API routes — the privilege boundary. All system commands run here as root.
    if (req.path == "/api/v1/health") return api_health(req);

    // Infrastructure APIs (new — replaces PHP shell_exec)
    if (req.path == "/api/v1/iam") return api_iam(req);
    if (req.path == "/api/v1/dns") return api_dns(req);
    if (req.path == "/api/v1/k8s") return api_k8s(req);
    if (req.path == "/api/v1/vms") return api_vms(req);

    // Docker/Podman APIs (existing)
    if (req.path == "/api/v1/docker/info") return api_docker_info(req);
    if (req.path == "/api/v1/containers" && req.method == "GET") return api_containers(req);
    if (req.path.rfind("/api/v1/containers/", 0) == 0 && req.path.size() > 20) return api_container_action(req);
    if (req.path == "/api/v1/images" && req.method == "GET") return api_images(req);
    if (req.path == "/api/v1/volumes" && req.method == "GET") return api_volumes(req);
    if (req.path == "/api/v1/networks" && req.method == "GET") return api_networks(req);

    // Root redirect
    if (req.path.empty() || req.path == "/") {
        HttpRes r; r.status = 302; r.headers["Location"] = "/login.php";
        r.content_type = "text/html"; return r;
    }

    // Block includes and dotfiles
    if (req.path.find("/app/inc/") != std::string::npos) return json_err(403, "Forbidden");
    if (req.path.find("/.") != std::string::npos) return json_err(403, "Forbidden");

    // PHP via FastCGI — explicit .php extension
    if (req.path.size() > 4 && req.path.compare(req.path.size()-4, 4, ".php") == 0) return fcgi_proxy(req);

    // Directory index — resolve /api/k8s/v1/ to /api/k8s/v1/index.php
    {
        std::string idx_path = g_cfg.web_root + req.path;
        if (!idx_path.empty() && idx_path.back() == '/') idx_path += "index.php";
        else idx_path += "/index.php";
        struct stat idx_st{};
        if (stat(idx_path.c_str(), &idx_st) == 0 && S_ISREG(idx_st.st_mode)) {
            HttpReq idx_req = req;
            idx_req.path = req.path;
            if (idx_req.path.back() != '/') idx_req.path += "/";
            idx_req.path += "index.php";
            return fcgi_proxy(idx_req);
        }
    }

    // Static files
    return serve_static(req);
}

// ═══ TLS Server ═══
static std::atomic<bool> g_running{true};
static SSL_CTX* g_ssl_ctx = nullptr;

void handle_tls_client(int fd) {
    struct sockaddr_in peer{}; socklen_t pl = sizeof(peer);
    getpeername(fd, (struct sockaddr*)&peer, &pl);
    char pip[INET_ADDRSTRLEN] = "?"; inet_ntop(AF_INET, &peer.sin_addr, pip, sizeof(pip));

    SSL* ssl = SSL_new(g_ssl_ctx);
    if (!ssl) { close(fd); return; }
    SSL_set_fd(ssl, fd);
    if (SSL_accept(ssl) <= 0) { ERR_clear_error(); SSL_free(ssl); close(fd); return; }

    static constexpr size_t MR = 8*1024 + 12*1024*1024;
    std::string raw; raw.reserve(4096); char buf[4096];
    while (raw.size() < MR) {
        int n = SSL_read(ssl, buf, (int)sizeof(buf));
        if (n <= 0) break;
        raw.append(buf, (size_t)n);
        if (raw.find("\r\n\r\n") != std::string::npos) {
            auto he = raw.find("\r\n\r\n");
            auto cp = raw.find("Content-Length:");
            if (cp == std::string::npos) break;
            try { int c = std::stoi(raw.substr(cp+15)); if(c>MAX_BODY)c=MAX_BODY;
                int bg = (int)raw.size()-(int)he-4; if(bg>=c) break; } catch(...) { break; }
        }
    }

    if (!raw.empty()) {
        HttpReq req = parse_request(raw);
        req.remote_addr = pip;
        HttpRes res = dispatch(req);
        std::string wire = build_response(res);
        SSL_write(ssl, wire.c_str(), (int)wire.size());
        LOG_INFO("HTTPS " + req.method + " " + req.path + " -> " + std::to_string(res.status) + " from " + pip);
    }

    SSL_shutdown(ssl); SSL_free(ssl); close(fd);
}

void sig_handler(int) { g_running = false; }

int main(int argc, char* argv[]) {
    std::string cfg_path;
    for (int i = 1; i < argc; ++i) {
        std::string a = argv[i];
        if ((a == "-c" || a == "--config") && i+1 < argc) cfg_path = argv[++i];
        else if (a == "-h" || a == "--help") {
            std::cout << "Mcaster1StackSmith — Celenite Stack DevSecOps Platform\n"
                      << "Usage: " << argv[0] << " -c <config.yaml>\n"; return 0; }
    }
    if (cfg_path.empty()) { std::cerr << "Error: -c <config.yaml> required\n"; return 1; }

    try { load_config(cfg_path); } catch(const std::exception& e) {
        std::cerr << "Config error: " << e.what() << "\n"; return 1; }

    // Init logging
    { struct stat st{}; if (stat(g_cfg.log_dir.c_str(), &st) != 0) mkdir(g_cfg.log_dir.c_str(), 0755); }
    g_log_file.open(g_cfg.log_dir + "/" + g_cfg.app_name + ".log", std::ios::app);

    LOG_INFO("═══════════════════════════════════════════════════════");
    LOG_INFO(g_cfg.app_name + " v0.1.0-alpha starting");
    LOG_INFO("Architecture: Celenite Stack (C++ core + PHP-FPM + Qt6 Desktop)");
    LOG_INFO("═══════════════════════════════════════════════════════");

    // Check Docker socket
    struct stat ds{}; if (stat(g_cfg.docker_socket.c_str(), &ds) == 0)
        LOG_INFO("Docker socket: " + g_cfg.docker_socket + " (available)");
    else
        LOG_WARN("Docker socket: " + g_cfg.docker_socket + " (NOT FOUND — container management disabled)");

    // TLS init
    SSL_library_init(); SSL_load_error_strings(); OpenSSL_add_all_algorithms();
    g_ssl_ctx = SSL_CTX_new(TLS_server_method());
    if (!g_ssl_ctx) { LOG_ERROR("SSL_CTX_new failed"); return 1; }
    if (SSL_CTX_use_certificate_chain_file(g_ssl_ctx, g_cfg.tls_cert.c_str()) != 1) {
        LOG_ERROR("TLS cert load failed: " + g_cfg.tls_cert); return 1; }
    if (SSL_CTX_use_PrivateKey_file(g_ssl_ctx, g_cfg.tls_key.c_str(), SSL_FILETYPE_PEM) != 1) {
        LOG_ERROR("TLS key load failed: " + g_cfg.tls_key); return 1; }
    SSL_CTX_set_mode(g_ssl_ctx, SSL_MODE_AUTO_RETRY);
    SSL_CTX_set_num_tickets(g_ssl_ctx, 0);
    LOG_INFO("TLS enabled (cert: " + g_cfg.tls_cert + ")");

    // Bind listener
    int lfd = socket(AF_INET, SOCK_STREAM, 0);
    if (lfd < 0) { LOG_ERROR("socket() failed"); return 1; }
    int opt = 1; setsockopt(lfd, SOL_SOCKET, SO_REUSEADDR, &opt, sizeof(opt));
    struct sockaddr_in addr{}; addr.sin_family = AF_INET; addr.sin_port = htons(g_cfg.port);
    inet_pton(AF_INET, g_cfg.bind_addr.c_str(), &addr.sin_addr);
    if (bind(lfd, (struct sockaddr*)&addr, sizeof(addr)) < 0) {
        LOG_ERROR("bind() failed on " + g_cfg.bind_addr + ":" + std::to_string(g_cfg.port)); return 1; }
    if (listen(lfd, 128) < 0) { LOG_ERROR("listen() failed"); return 1; }

    LOG_INFO("Web UI: https://" + g_cfg.bind_addr + ":" + std::to_string(g_cfg.port));
    LOG_INFO("API:    https://" + g_cfg.bind_addr + ":" + std::to_string(g_cfg.port) + "/api/v1/health");
    LOG_INFO("Ready. Waiting for connections...");

    signal(SIGTERM, sig_handler); signal(SIGINT, sig_handler); signal(SIGPIPE, SIG_IGN);

    while (g_running) {
        struct sockaddr_in cl{}; socklen_t cl2 = sizeof(cl);
        int cfd = accept(lfd, (struct sockaddr*)&cl, &cl2);
        if (cfd < 0) { if (g_running) LOG_WARN("accept() error"); continue; }
        std::thread(handle_tls_client, cfd).detach();
    }

    close(lfd); SSL_CTX_free(g_ssl_ctx);
    LOG_INFO(g_cfg.app_name + " stopped");
    return 0;
}
