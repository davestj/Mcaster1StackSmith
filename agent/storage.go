package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
)

// StorageDisk represents a physical or logical disk with capacity info.
type StorageDisk struct {
	Name       string  `json:"name"`
	MountPoint string  `json:"mount_point"`
	Type       string  `json:"type"`       // ssd, hdd, nvme, virtual
	Filesystem string  `json:"filesystem"` // ext4, xfs, ntfs, btrfs
	TotalGB    float64 `json:"total_gb"`
	UsedGB     float64 `json:"used_gb"`
	FreeGB     float64 `json:"free_gb"`
	UsedPct    float64 `json:"used_pct"`
	Status     string  `json:"status"` // available, full (>85%), readonly
}

// VolumeCreateRequest is the JSON body for creating a volume.
type VolumeCreateRequest struct {
	Name      string `json:"name"`       // volume file name (e.g. "data-vol-1")
	SizeGB    int    `json:"size_gb"`    // size in GB
	Format    string `json:"format"`     // qcow2, vhdx, vdi, raw
	Path      string `json:"path"`       // storage path (e.g. /var/lib/libvirt/images/)
	Thin      bool   `json:"thin"`       // thin provisioning (sparse)
	Encrypted bool   `json:"encrypted"`  // LUKS-encrypt the volume (qcow2 only)
	KeySecret string `json:"key_secret"` // LUKS passphrase, supplied by the control plane (Vault-backed); never persisted by the agent
}

// handleStorageDisks returns detected storage with type, speed hints, and capacity.
func handleStorageDisks(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var disks []StorageDisk

		if runtime.GOOS == "windows" {
			disks = detectWindowsDisks()
		} else {
			disks = detectLinuxDisks()
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"platform": platform,
			"disks":    disks,
			"total":    len(disks),
		})
	}
}

// handleCreateVolume creates a disk image on the hypervisor.
func handleCreateVolume(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req VolumeCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.Name == "" || req.SizeGB < 1 {
			writeError(w, http.StatusBadRequest, "name and size_gb required (min 1GB)")
			return
		}
		if req.Format == "" {
			if platform == PlatformKVM {
				req.Format = "qcow2"
			} else {
				req.Format = "vhdx"
			}
		}
		if req.Path == "" {
			if runtime.GOOS == "windows" {
				req.Path = `C:\Hyper-V\Volumes`
			} else {
				req.Path = "/var/lib/libvirt/images"
			}
		}

		// Validate format
		validFormats := map[string]bool{"qcow2": true, "raw": true, "vhdx": true, "vhd": true, "vdi": true}
		if !validFormats[req.Format] {
			writeError(w, http.StatusBadRequest, "unsupported format: "+req.Format+" (supported: qcow2, raw, vhdx, vhd, vdi)")
			return
		}

		// Encryption is LUKS-in-qcow2 only. The key is supplied per-request by the
		// control plane (which owns the Vault trust boundary); the agent never
		// generates, stores, or logs it — it only hands it to qemu-img.
		if req.Encrypted {
			if req.Format != "qcow2" {
				writeError(w, http.StatusBadRequest, "encryption (LUKS) is only supported for qcow2 volumes")
				return
			}
			if req.KeySecret == "" {
				writeError(w, http.StatusBadRequest, "encrypted volumes require key_secret (provisioned by the control plane / Vault)")
				return
			}
		}

		// Build filename
		ext := req.Format
		if ext == "raw" {
			ext = "img"
		}
		filename := filepath.Join(req.Path, req.Name+"."+ext)

		// Check disk space
		freeGB := getDiskFreeGB(req.Path)
		if freeGB >= 0 && float64(req.SizeGB) > freeGB*0.9 {
			writeError(w, http.StatusInsufficientStorage, fmt.Sprintf("insufficient space: need %dGB, only %.1fGB free", req.SizeGB, freeGB))
			return
		}

		var cmd *exec.Cmd
		var cmdStr string
		sizeStr := fmt.Sprintf("%dG", req.SizeGB)

		switch {
		case req.Format == "vhdx" || req.Format == "vhd":
			if runtime.GOOS == "windows" {
				// PowerShell New-VHD
				vhdType := "-Dynamic"
				if !req.Thin {
					vhdType = "-Fixed"
				}
				sizeBytes := int64(req.SizeGB) * 1073741824
				cmdStr = fmt.Sprintf(`New-VHD -Path '%s' %s -SizeBytes %d`, filename, vhdType, sizeBytes)
				cmd = exec.Command("powershell", "-Command", cmdStr)
			} else {
				// qemu-img on Linux
				cmdStr = fmt.Sprintf("qemu-img create -f %s %s %s", req.Format, filename, sizeStr)
				cmd = exec.Command("qemu-img", "create", "-f", req.Format, filename, sizeStr)
			}

		case req.Format == "vdi":
			// VBoxManage
			sizeMB := req.SizeGB * 1024
			cmdStr = fmt.Sprintf("VBoxManage createmedium disk --filename %s --size %d --format VDI", filename, sizeMB)
			cmd = exec.Command("VBoxManage", "createmedium", "disk", "--filename", filename, "--size", strconv.Itoa(sizeMB), "--format", "VDI")

		case req.Encrypted:
			// LUKS-encrypted qcow2. Stage the key in a private (0600) temp file so
			// it never appears in argv/ps, then pass it to qemu-img via a secret
			// object. The temp key is removed as soon as the command returns.
			keyFile, kerr := writeTempKey(req.KeySecret)
			if kerr != nil {
				writeError(w, http.StatusInternalServerError, "failed to stage encryption key: "+kerr.Error())
				return
			}
			defer os.Remove(keyFile)
			encOpts := "encrypt.format=luks,encrypt.key-secret=luks0"
			if !req.Thin {
				encOpts += ",preallocation=full"
			}
			// cmdStr is for display/error output only — mask the key file path.
			cmdStr = fmt.Sprintf("qemu-img create -f qcow2 --object secret,id=luks0,file=*** -o %s %s %s", encOpts, filename, sizeStr)
			cmd = exec.Command("qemu-img", "create", "-f", "qcow2",
				"--object", "secret,id=luks0,file="+keyFile,
				"-o", encOpts, filename, sizeStr)

		default:
			// qemu-img for qcow2, raw
			prealloc := ""
			if !req.Thin && req.Format == "qcow2" {
				prealloc = "-o preallocation=full"
			}
			if prealloc != "" {
				cmdStr = fmt.Sprintf("qemu-img create -f %s %s %s %s", req.Format, prealloc, filename, sizeStr)
				cmd = exec.Command("qemu-img", "create", "-f", req.Format, "-o", "preallocation=full", filename, sizeStr)
			} else {
				cmdStr = fmt.Sprintf("qemu-img create -f %s %s %s", req.Format, filename, sizeStr)
				cmd = exec.Command("qemu-img", "create", "-f", req.Format, filename, sizeStr)
			}
		}

		// Ensure directory exists
		if runtime.GOOS == "windows" {
			exec.Command("powershell", "-Command", fmt.Sprintf("New-Item -ItemType Directory -Force -Path '%s'", req.Path)).Run()
		} else {
			exec.Command("mkdir", "-p", req.Path).Run()
		}

		output, err := cmd.CombinedOutput()
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("volume creation failed: %v\ncmd: %s\noutput: %s", err, cmdStr, string(output)))
			return
		}

		encNote := ""
		if req.Encrypted {
			encNote = " [LUKS-encrypted]"
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":        true,
			"message":   fmt.Sprintf("Volume '%s' created (%dGB %s)%s", req.Name, req.SizeGB, req.Format, encNote),
			"filename":  filename,
			"file_path": filename, // control plane records this as storage_path
			"format":    req.Format,
			"size_gb":   req.SizeGB,
			"thin":      req.Thin,
			"encrypted": req.Encrypted,
			"output":    strings.TrimSpace(string(output)),
		})
	}
}

// writeTempKey stages a LUKS passphrase in a private (0600) temporary file so it
// never appears in the process argument list (argv/ps). The caller is responsible
// for removing the file once qemu-img has consumed it.
func writeTempKey(key string) (string, error) {
	f, err := os.CreateTemp("", "ss-luks-*.key")
	if err != nil {
		return "", err
	}
	if _, err := f.WriteString(key); err != nil {
		f.Close()
		os.Remove(f.Name())
		return "", err
	}
	if err := f.Close(); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	return f.Name(), nil
}

// --- Linux disk detection ---
func detectLinuxDisks() []StorageDisk {
	ctx, cancel := contextWithTimeout(cmdTimeout)
	defer cancel()

	out, err := exec.CommandContext(ctx, "df", "-BG", "--output=target,size,used,avail,pcent,fstype").CombinedOutput()
	if err != nil {
		return nil
	}

	var disks []StorageDisk
	for _, line := range strings.Split(string(out), "\n") {
		fields := strings.Fields(line)
		if len(fields) < 6 || fields[0] == "Mounted" {
			continue
		}
		mount := fields[0]
		// Skip pseudo filesystems
		if strings.HasPrefix(mount, "/dev") || strings.HasPrefix(mount, "/sys") || strings.HasPrefix(mount, "/proc") || strings.HasPrefix(mount, "/run") || strings.HasPrefix(mount, "/snap") {
			if mount != "/dev" {
				// /dev/xxx mounted points are real
			}
		}
		if mount == "/dev" || mount == "/sys" || mount == "/proc" || mount == "/run" {
			continue
		}

		total := parseGBValue(fields[1])
		used := parseGBValue(fields[2])
		free := parseGBValue(fields[3])
		pctStr := strings.TrimSuffix(fields[4], "%")
		pct, _ := strconv.ParseFloat(pctStr, 64)
		fs := fields[5]

		status := "available"
		if pct > 85 {
			status = "full"
		}

		diskType := detectDiskType(mount)

		disks = append(disks, StorageDisk{
			Name:       mount,
			MountPoint: mount,
			Type:       diskType,
			Filesystem: fs,
			TotalGB:    total,
			UsedGB:     used,
			FreeGB:     free,
			UsedPct:    pct,
			Status:     status,
		})
	}

	// Filter to meaningful mounts only
	var filtered []StorageDisk
	for _, d := range disks {
		if d.TotalGB < 1 {
			continue
		}
		filtered = append(filtered, d)
	}
	return filtered
}

// --- Windows disk detection ---
func detectWindowsDisks() []StorageDisk {
	ctx, cancel := contextWithTimeout(cmdTimeout)
	defer cancel()

	out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`Get-PSDrive -PSProvider FileSystem | Select-Object Name,@{N='TotalGB';E={[math]::Round($_.Used/1GB + $_.Free/1GB,2)}},@{N='UsedGB';E={[math]::Round($_.Used/1GB,2)}},@{N='FreeGB';E={[math]::Round($_.Free/1GB,2)}} | ConvertTo-Json`).CombinedOutput()
	if err != nil {
		return nil
	}

	var raw []map[string]any
	if err := json.Unmarshal(out, &raw); err != nil {
		// Single drive returns object not array
		var single map[string]any
		if err := json.Unmarshal(out, &single); err == nil {
			raw = []map[string]any{single}
		}
	}

	var disks []StorageDisk
	for _, d := range raw {
		name := fmt.Sprintf("%v:", d["Name"])
		total := toFloat(d["TotalGB"])
		used := toFloat(d["UsedGB"])
		free := toFloat(d["FreeGB"])
		pct := 0.0
		if total > 0 {
			pct = (used / total) * 100
		}
		status := "available"
		if pct > 85 {
			status = "full"
		}

		disks = append(disks, StorageDisk{
			Name:       name,
			MountPoint: name + `\`,
			Type:       "unknown",
			Filesystem: "ntfs",
			TotalGB:    total,
			UsedGB:     used,
			FreeGB:     free,
			UsedPct:    pct,
			Status:     status,
		})
	}
	return disks
}

// --- Helpers ---

func parseGBValue(s string) float64 {
	s = strings.TrimSuffix(s, "G")
	v, _ := strconv.ParseFloat(s, 64)
	return v
}

func toFloat(v any) float64 {
	switch t := v.(type) {
	case float64:
		return t
	case int:
		return float64(t)
	case string:
		f, _ := strconv.ParseFloat(t, 64)
		return f
	}
	return 0
}

func detectDiskType(mount string) string {
	// Try to detect SSD vs HDD on Linux
	ctx, cancel := contextWithTimeout(cmdTimeout)
	defer cancel()

	// Find device for mount point
	out, err := exec.CommandContext(ctx, "findmnt", "-n", "-o", "SOURCE", mount).CombinedOutput()
	if err != nil {
		return "unknown"
	}
	dev := strings.TrimSpace(string(out))
	// Strip partition number to get base device
	dev = strings.TrimRight(dev, "0123456789")
	dev = strings.TrimSuffix(dev, "p") // for nvme0n1p1
	baseDev := filepath.Base(dev)

	// Check rotational flag
	rotFile := fmt.Sprintf("/sys/block/%s/queue/rotational", baseDev)
	rot, err := exec.CommandContext(ctx, "cat", rotFile).CombinedOutput()
	if err != nil {
		if strings.Contains(baseDev, "nvme") {
			return "nvme"
		}
		return "unknown"
	}

	if strings.TrimSpace(string(rot)) == "0" {
		if strings.Contains(baseDev, "nvme") {
			return "nvme"
		}
		return "ssd"
	}
	return "hdd"
}

func getDiskFreeGB(path string) float64 {
	if runtime.GOOS == "windows" {
		drive := path[:2] // "C:"
		out, err := exec.Command("powershell", "-Command",
			fmt.Sprintf(`(Get-PSDrive %s).Free / 1GB`, string(drive[0]))).CombinedOutput()
		if err != nil {
			return -1
		}
		v, _ := strconv.ParseFloat(strings.TrimSpace(string(out)), 64)
		return v
	}

	out, err := exec.Command("df", "-BG", "--output=avail", path).CombinedOutput()
	if err != nil {
		return -1
	}
	lines := strings.Split(strings.TrimSpace(string(out)), "\n")
	if len(lines) < 2 {
		return -1
	}
	return parseGBValue(strings.TrimSpace(lines[1]))
}
