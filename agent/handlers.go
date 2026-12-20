package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// --- JSON response helpers ---

// writeJSON marshals v to JSON and writes it with the correct Content-Type.
func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	enc := json.NewEncoder(w)
	enc.SetIndent("", "  ")
	if err := enc.Encode(v); err != nil {
		// Best effort — headers already sent.
		fmt.Fprintf(w, `{"error":"failed to encode response: %s"}`, err)
	}
}

// writeError writes a JSON error response.
func writeError(w http.ResponseWriter, status int, msg string) {
	writeJSON(w, status, map[string]string{"error": msg})
}

// --- Health endpoint ---

func handleHealth(platform Platform, startTime time.Time) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname, _ := os.Hostname()
		uptime := time.Since(startTime).Round(time.Second)
		writeJSON(w, http.StatusOK, map[string]string{
			"status":   "ok",
			"hostname": hostname,
			"platform": string(platform),
			"uptime":   uptime.String(),
		})
	}
}

// --- VM list endpoint ---

func handleListVMs(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var vms []VMInfo
		var err error

		switch platform {
		case PlatformKVM:
			vms, err = kvmListVMs()
		case PlatformHyperV:
			vms, err = hypervListVMs()
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if vms == nil {
			vms = []VMInfo{}
		}
		writeJSON(w, http.StatusOK, vms)
	}
}

// --- VM detail endpoint ---

func handleVMDetail(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "VM name required")
			return
		}

		var vm *VMInfo
		var err error

		switch platform {
		case PlatformKVM:
			vm, err = kvmVMDetails(name)
		case PlatformHyperV:
			vm, err = hypervVMDetails(name)
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusNotFound, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, vm)
	}
}

// --- VM action endpoints (start, stop, reboot, suspend, resume, destroy) ---

func handleVMAction(platform Platform, action string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "VM name required")
			return
		}

		var err error
		switch platform {
		case PlatformKVM:
			err = kvmVMAction(name, action)
		case PlatformHyperV:
			err = hypervVMAction(name, action)
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to %s VM %q: %s", action, name, err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]string{
			"status": "ok",
			"action": action,
			"vm":     name,
		})
	}
}

// --- Snapshot create endpoint ---

func handleCreateSnapshot(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		vmName := r.PathValue("name")
		if vmName == "" {
			writeError(w, http.StatusBadRequest, "VM name required")
			return
		}

		var body struct {
			Name string `json:"name"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"name\":\"snapshot-name\"}")
			return
		}

		var err error
		switch platform {
		case PlatformKVM:
			err = kvmCreateSnapshot(vmName, body.Name)
		case PlatformHyperV:
			err = hypervCreateSnapshot(vmName, body.Name)
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create snapshot: %s", err))
			return
		}
		writeJSON(w, http.StatusCreated, map[string]string{
			"status":   "ok",
			"vm":       vmName,
			"snapshot": body.Name,
		})
	}
}

// --- Snapshot list endpoint ---

func handleListSnapshots(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		vmName := r.PathValue("name")
		if vmName == "" {
			writeError(w, http.StatusBadRequest, "VM name required")
			return
		}

		var snaps []SnapshotInfo
		var err error

		switch platform {
		case PlatformKVM:
			snaps, err = kvmListSnapshots(vmName)
		case PlatformHyperV:
			snaps, err = hypervListSnapshots(vmName)
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if snaps == nil {
			snaps = []SnapshotInfo{}
		}
		writeJSON(w, http.StatusOK, snaps)
	}
}

// --- Host resources endpoint ---

func handleHostResources(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var res *HostResources
		var err error

		switch platform {
		case PlatformKVM:
			res, err = kvmHostResources()
		case PlatformHyperV:
			res, err = hypervHostResources()
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, res)
	}
}

// --- Host disks endpoint ---

func handleHostDisks(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var disks []DiskInfo
		var err error

		switch platform {
		case PlatformKVM:
			disks, err = kvmListDisks()
		case PlatformHyperV:
			disks, err = hypervListDisks()
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if disks == nil {
			disks = []DiskInfo{}
		}
		writeJSON(w, http.StatusOK, disks)
	}
}

// --- Filesystem browser endpoint ---

func handleFSBrowse() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		dirPath := r.URL.Query().Get("path")
		if dirPath == "" {
			dirPath = "/"
		}

		// Resolve to absolute path and clean it to prevent traversal attacks.
		dirPath = filepath.Clean(dirPath)
		if !filepath.IsAbs(dirPath) {
			writeError(w, http.StatusBadRequest, "path must be absolute")
			return
		}

		// Verify it's a directory.
		info, err := os.Stat(dirPath)
		if err != nil {
			if os.IsNotExist(err) {
				writeError(w, http.StatusNotFound, fmt.Sprintf("path not found: %s", dirPath))
			} else if os.IsPermission(err) {
				writeError(w, http.StatusForbidden, fmt.Sprintf("permission denied: %s", dirPath))
			} else {
				writeError(w, http.StatusInternalServerError, err.Error())
			}
			return
		}
		if !info.IsDir() {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("not a directory: %s", dirPath))
			return
		}

		entries, err := os.ReadDir(dirPath)
		if err != nil {
			if os.IsPermission(err) {
				writeError(w, http.StatusForbidden, fmt.Sprintf("permission denied: %s", dirPath))
			} else {
				writeError(w, http.StatusInternalServerError, err.Error())
			}
			return
		}

		files := make([]FileEntry, 0, len(entries))
		for _, e := range entries {
			// Skip hidden files starting with dot unless browsing root-level system dirs.
			name := e.Name()
			if strings.HasPrefix(name, ".") {
				continue
			}

			fi, err := e.Info()
			if err != nil {
				continue // skip entries we can't stat
			}

			files = append(files, FileEntry{
				Name:    name,
				Size:    fi.Size(),
				IsDir:   fi.IsDir(),
				ModTime: fi.ModTime().Format(time.RFC3339),
				Mode:    fi.Mode().String(),
			})
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"path":    dirPath,
			"entries": files,
			"count":   len(files),
		})
	}
}

// --- Catch-all 404 ---

func handleNotFound() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		writeError(w, http.StatusNotFound, fmt.Sprintf("endpoint not found: %s %s", r.Method, r.URL.Path))
	}
}
