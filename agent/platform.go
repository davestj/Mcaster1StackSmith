package main

import (
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"
)

// Platform identifies the hypervisor type the agent is running on.
type Platform string

const (
	PlatformKVM    Platform = "kvm"
	PlatformHyperV Platform = "hyperv"
	PlatformNone   Platform = "none"
)

// VMInfo holds normalized virtual machine metadata across platforms.
type VMInfo struct {
	Name   string `json:"name"`
	State  string `json:"state"`
	ID     string `json:"id,omitempty"`
	CPU    int    `json:"cpu,omitempty"`
	Memory string `json:"memory,omitempty"`
	Uptime string `json:"uptime,omitempty"`
}

// SnapshotInfo holds normalized snapshot metadata across platforms.
type SnapshotInfo struct {
	Name         string `json:"name"`
	CreationTime string `json:"creation_time,omitempty"`
	State        string `json:"state,omitempty"`
	Description  string `json:"description,omitempty"`
	Parent       string `json:"parent,omitempty"`
}

// HostResources holds normalized host resource information.
type HostResources struct {
	CPUCount  int    `json:"cpu_count"`
	TotalRAM  string `json:"total_ram_mb"`
	UsedRAM   string `json:"used_ram_mb,omitempty"`
	DiskTotal string `json:"disk_total,omitempty"`
	DiskUsed  string `json:"disk_used,omitempty"`
	DiskFree  string `json:"disk_free,omitempty"`
}

// DiskInfo holds a single disk entry.
type DiskInfo struct {
	Name       string `json:"name"`
	Size       string `json:"size"`
	Type       string `json:"type,omitempty"`
	MountPoint string `json:"mount_point,omitempty"`
	Model      string `json:"model,omitempty"`
}

// FileEntry holds a single directory listing entry.
type FileEntry struct {
	Name    string `json:"name"`
	Size    int64  `json:"size"`
	IsDir   bool   `json:"is_dir"`
	ModTime string `json:"mod_time"`
	Mode    string `json:"mode"`
}

// detectPlatform probes the host for KVM (virsh) or Hyper-V (PowerShell module).
func detectPlatform() Platform {
	if runtime.GOOS == "windows" {
		// Check for Hyper-V PowerShell module.
		out, err := exec.Command("powershell", "-NoProfile", "-Command",
			"Get-Module -ListAvailable -Name Hyper-V | Select-Object -ExpandProperty Name").Output()
		if err == nil && strings.TrimSpace(string(out)) == "Hyper-V" {
			return PlatformHyperV
		}
		return PlatformNone
	}

	// Linux: check for virsh.
	if _, err := exec.LookPath("virsh"); err == nil {
		return PlatformKVM
	}
	return PlatformNone
}

// runCommand executes a command with a timeout and returns stdout as a string.
func runCommand(name string, args ...string) (string, error) {
	ctx, cancel := contextWithTimeout(30 * time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	out, err := cmd.CombinedOutput()
	if err != nil {
		return string(out), fmt.Errorf("command %q failed: %w — output: %s", name, err, strings.TrimSpace(string(out)))
	}
	return string(out), nil
}

// --- KVM (virsh) implementations ---

func kvmListVMs() ([]VMInfo, error) {
	out, err := runCommand("virsh", "list", "--all")
	if err != nil {
		return nil, err
	}
	return parseVirshList(out), nil
}

func parseVirshList(output string) []VMInfo {
	var vms []VMInfo
	lines := strings.Split(output, "\n")
	// Skip header lines (first two lines are header + separator).
	for i, line := range lines {
		if i < 2 {
			continue
		}
		line = strings.TrimSpace(line)
		if line == "" {
			continue
		}
		// Format: " Id   Name   State"
		// Fields are whitespace-separated but state can be multi-word.
		parts := regexp.MustCompile(`\s{2,}`).Split(line, 3)
		if len(parts) < 3 {
			continue
		}
		id := strings.TrimSpace(parts[0])
		if id == "-" {
			id = ""
		}
		vms = append(vms, VMInfo{
			ID:    id,
			Name:  strings.TrimSpace(parts[1]),
			State: strings.TrimSpace(parts[2]),
		})
	}
	return vms
}

func kvmVMDetails(name string) (*VMInfo, error) {
	out, err := runCommand("virsh", "dominfo", name)
	if err != nil {
		return nil, fmt.Errorf("VM %q not found or inaccessible: %w", name, err)
	}
	return parseVirshDominfo(name, out), nil
}

func parseVirshDominfo(name, output string) *VMInfo {
	vm := &VMInfo{Name: name}
	for _, line := range strings.Split(output, "\n") {
		parts := strings.SplitN(line, ":", 2)
		if len(parts) != 2 {
			continue
		}
		key := strings.TrimSpace(parts[0])
		val := strings.TrimSpace(parts[1])
		switch key {
		case "Id":
			if val != "-" {
				vm.ID = val
			}
		case "State":
			vm.State = val
		case "CPU(s)":
			vm.CPU, _ = strconv.Atoi(val)
		case "Max memory":
			vm.Memory = val
		}
	}
	return vm
}

func kvmVMAction(name, action string) error {
	var args []string
	switch action {
	case "start":
		args = []string{"start", name}
	case "stop":
		args = []string{"shutdown", name}
	case "reboot":
		args = []string{"reboot", name}
	case "suspend":
		args = []string{"suspend", name}
	case "resume":
		args = []string{"resume", name}
	case "destroy":
		args = []string{"destroy", name}
	default:
		return fmt.Errorf("unsupported action: %s", action)
	}
	_, err := runCommand("virsh", args...)
	return err
}

func kvmCreateSnapshot(vmName, snapName string) error {
	_, err := runCommand("virsh", "snapshot-create-as", vmName, "--name", snapName)
	return err
}

func kvmListSnapshots(vmName string) ([]SnapshotInfo, error) {
	out, err := runCommand("virsh", "snapshot-list", vmName)
	if err != nil {
		return nil, err
	}
	return parseVirshSnapshotList(out), nil
}

func parseVirshSnapshotList(output string) []SnapshotInfo {
	var snaps []SnapshotInfo
	lines := strings.Split(output, "\n")
	for i, line := range lines {
		if i < 2 { // skip header + separator
			continue
		}
		line = strings.TrimSpace(line)
		if line == "" {
			continue
		}
		parts := regexp.MustCompile(`\s{2,}`).Split(line, 4)
		snap := SnapshotInfo{}
		if len(parts) >= 1 {
			snap.Name = strings.TrimSpace(parts[0])
		}
		if len(parts) >= 2 {
			snap.CreationTime = strings.TrimSpace(parts[1])
		}
		if len(parts) >= 3 {
			snap.State = strings.TrimSpace(parts[2])
		}
		if snap.Name != "" {
			snaps = append(snaps, snap)
		}
	}
	return snaps
}

func kvmHostResources() (*HostResources, error) {
	res := &HostResources{}

	// CPU count.
	out, err := runCommand("nproc")
	if err == nil {
		res.CPUCount, _ = strconv.Atoi(strings.TrimSpace(out))
	}

	// Memory from /proc/meminfo (read directly, no need to shell out).
	memData, err := os.ReadFile("/proc/meminfo")
	if err == nil {
		var totalKB, availKB int
		for _, line := range strings.Split(string(memData), "\n") {
			if strings.HasPrefix(line, "MemTotal:") {
				fields := strings.Fields(line)
				if len(fields) >= 2 {
					totalKB, _ = strconv.Atoi(fields[1])
					res.TotalRAM = strconv.Itoa(totalKB / 1024)
				}
			}
			if strings.HasPrefix(line, "MemAvailable:") {
				fields := strings.Fields(line)
				if len(fields) >= 2 {
					availKB, _ = strconv.Atoi(fields[1])
				}
			}
		}
		if totalKB > 0 && availKB > 0 {
			res.UsedRAM = strconv.Itoa((totalKB - availKB) / 1024)
		}
	}

	// Disk usage of root filesystem.
	out, err = runCommand("df", "-BM", "--output=size,used,avail", "/")
	if err == nil {
		lines := strings.Split(strings.TrimSpace(out), "\n")
		if len(lines) >= 2 {
			fields := strings.Fields(lines[1])
			if len(fields) >= 3 {
				res.DiskTotal = strings.TrimSuffix(fields[0], "M") + " MB"
				res.DiskUsed = strings.TrimSuffix(fields[1], "M") + " MB"
				res.DiskFree = strings.TrimSuffix(fields[2], "M") + " MB"
			}
		}
	}

	return res, nil
}

func kvmListDisks() ([]DiskInfo, error) {
	out, err := runCommand("lsblk", "-J", "-o", "NAME,SIZE,TYPE,MOUNTPOINT,MODEL")
	if err != nil {
		return nil, err
	}

	var lsblkOut struct {
		BlockDevices []struct {
			Name       string `json:"name"`
			Size       string `json:"size"`
			Type       string `json:"type"`
			MountPoint string `json:"mountpoint"`
			Model      string `json:"model"`
		} `json:"blockdevices"`
	}
	if err := json.Unmarshal([]byte(out), &lsblkOut); err != nil {
		return nil, fmt.Errorf("failed to parse lsblk output: %w", err)
	}

	disks := make([]DiskInfo, 0, len(lsblkOut.BlockDevices))
	for _, d := range lsblkOut.BlockDevices {
		disks = append(disks, DiskInfo{
			Name:       d.Name,
			Size:       d.Size,
			Type:       d.Type,
			MountPoint: d.MountPoint,
			Model:      strings.TrimSpace(d.Model),
		})
	}
	return disks, nil
}

// --- Hyper-V (PowerShell) implementations ---

func hypervListVMs() ([]VMInfo, error) {
	out, err := runCommand("powershell", "-NoProfile", "-Command",
		"Get-VM | Select-Object Name,State,VMId,ProcessorCount,@{N='MemoryMB';E={$_.MemoryAssigned/1MB}},Uptime | ConvertTo-Json -Compress")
	if err != nil {
		return nil, err
	}
	return parseHypervVMList(out)
}

func parseHypervVMList(output string) ([]VMInfo, error) {
	output = strings.TrimSpace(output)
	if output == "" {
		return []VMInfo{}, nil
	}

	// PowerShell returns a single object (not array) when there's only one VM.
	// Normalize to always be an array.
	if !strings.HasPrefix(output, "[") {
		output = "[" + output + "]"
	}

	var raw []struct {
		Name     string `json:"Name"`
		State    int    `json:"State"`
		VMId     string `json:"VMId"`
		CPU      int    `json:"ProcessorCount"`
		MemoryMB int    `json:"MemoryMB"`
		Uptime   struct {
			Days    int `json:"Days"`
			Hours   int `json:"Hours"`
			Minutes int `json:"Minutes"`
		} `json:"Uptime"`
	}
	if err := json.Unmarshal([]byte(output), &raw); err != nil {
		return nil, fmt.Errorf("failed to parse Get-VM output: %w", err)
	}

	vms := make([]VMInfo, 0, len(raw))
	for _, r := range raw {
		vm := VMInfo{
			Name:   r.Name,
			State:  hypervStateString(r.State),
			ID:     r.VMId,
			CPU:    r.CPU,
			Memory: fmt.Sprintf("%d MB", r.MemoryMB),
			Uptime: fmt.Sprintf("%dd %dh %dm", r.Uptime.Days, r.Uptime.Hours, r.Uptime.Minutes),
		}
		vms = append(vms, vm)
	}
	return vms, nil
}

func hypervStateString(state int) string {
	switch state {
	case 2:
		return "Running"
	case 3:
		return "Off"
	case 6:
		return "Saved"
	case 9:
		return "Paused"
	default:
		return fmt.Sprintf("Unknown(%d)", state)
	}
}

func hypervVMDetails(name string) (*VMInfo, error) {
	out, err := runCommand("powershell", "-NoProfile", "-Command",
		fmt.Sprintf("Get-VM -Name '%s' | Select-Object Name,State,VMId,ProcessorCount,@{N='MemoryMB';E={$_.MemoryAssigned/1MB}},Uptime | ConvertTo-Json -Compress", name))
	if err != nil {
		return nil, fmt.Errorf("VM %q not found or inaccessible: %w", name, err)
	}

	var r struct {
		Name     string `json:"Name"`
		State    int    `json:"State"`
		VMId     string `json:"VMId"`
		CPU      int    `json:"ProcessorCount"`
		MemoryMB int    `json:"MemoryMB"`
		Uptime   struct {
			Days    int `json:"Days"`
			Hours   int `json:"Hours"`
			Minutes int `json:"Minutes"`
		} `json:"Uptime"`
	}
	if err := json.Unmarshal([]byte(strings.TrimSpace(out)), &r); err != nil {
		return nil, fmt.Errorf("failed to parse VM details: %w", err)
	}

	return &VMInfo{
		Name:   r.Name,
		State:  hypervStateString(r.State),
		ID:     r.VMId,
		CPU:    r.CPU,
		Memory: fmt.Sprintf("%d MB", r.MemoryMB),
		Uptime: fmt.Sprintf("%dd %dh %dm", r.Uptime.Days, r.Uptime.Hours, r.Uptime.Minutes),
	}, nil
}

func hypervVMAction(name, action string) error {
	var psCmd string
	switch action {
	case "start":
		psCmd = fmt.Sprintf("Start-VM -Name '%s'", name)
	case "stop":
		psCmd = fmt.Sprintf("Stop-VM -Name '%s' -Force", name)
	case "reboot":
		psCmd = fmt.Sprintf("Restart-VM -Name '%s' -Force", name)
	case "suspend":
		psCmd = fmt.Sprintf("Suspend-VM -Name '%s'", name)
	case "resume":
		psCmd = fmt.Sprintf("Resume-VM -Name '%s'", name)
	case "destroy":
		psCmd = fmt.Sprintf("Stop-VM -Name '%s' -TurnOff -Force", name)
	default:
		return fmt.Errorf("unsupported action: %s", action)
	}
	_, err := runCommand("powershell", "-NoProfile", "-Command", psCmd)
	return err
}

func hypervCreateSnapshot(vmName, snapName string) error {
	_, err := runCommand("powershell", "-NoProfile", "-Command",
		fmt.Sprintf("Checkpoint-VM -Name '%s' -SnapshotName '%s'", vmName, snapName))
	return err
}

func hypervListSnapshots(vmName string) ([]SnapshotInfo, error) {
	out, err := runCommand("powershell", "-NoProfile", "-Command",
		fmt.Sprintf("Get-VMSnapshot -VMName '%s' | Select-Object Name,CreationTime,@{N='State';E={$_.SnapshotType}},ParentSnapshotName | ConvertTo-Json -Compress", vmName))
	if err != nil {
		return nil, err
	}

	output := strings.TrimSpace(out)
	if output == "" {
		return []SnapshotInfo{}, nil
	}
	if !strings.HasPrefix(output, "[") {
		output = "[" + output + "]"
	}

	var raw []struct {
		Name       string `json:"Name"`
		Creation   string `json:"CreationTime"`
		State      string `json:"State"`
		ParentName string `json:"ParentSnapshotName"`
	}
	if err := json.Unmarshal([]byte(output), &raw); err != nil {
		return nil, fmt.Errorf("failed to parse snapshot list: %w", err)
	}

	snaps := make([]SnapshotInfo, 0, len(raw))
	for _, r := range raw {
		snaps = append(snaps, SnapshotInfo{
			Name:         r.Name,
			CreationTime: r.Creation,
			State:        r.State,
			Parent:       r.ParentName,
		})
	}
	return snaps, nil
}

func hypervHostResources() (*HostResources, error) {
	out, err := runCommand("powershell", "-NoProfile", "-Command",
		`$cpu = (Get-CimInstance Win32_Processor | Measure-Object -Property NumberOfLogicalProcessors -Sum).Sum; `+
			`$mem = Get-CimInstance Win32_OperatingSystem; `+
			`$disk = Get-CimInstance Win32_LogicalDisk -Filter "DeviceID='C:'"; `+
			`@{CPUCount=$cpu; TotalRAM=[math]::Round($mem.TotalVisibleMemorySize/1024); UsedRAM=[math]::Round(($mem.TotalVisibleMemorySize - $mem.FreePhysicalMemory)/1024); DiskTotal=[math]::Round($disk.Size/1MB); DiskUsed=[math]::Round(($disk.Size - $disk.FreeSpace)/1MB); DiskFree=[math]::Round($disk.FreeSpace/1MB)} | ConvertTo-Json -Compress`)
	if err != nil {
		return nil, err
	}

	var r struct {
		CPUCount  int `json:"CPUCount"`
		TotalRAM  int `json:"TotalRAM"`
		UsedRAM   int `json:"UsedRAM"`
		DiskTotal int `json:"DiskTotal"`
		DiskUsed  int `json:"DiskUsed"`
		DiskFree  int `json:"DiskFree"`
	}
	if err := json.Unmarshal([]byte(strings.TrimSpace(out)), &r); err != nil {
		return nil, fmt.Errorf("failed to parse host resources: %w", err)
	}

	return &HostResources{
		CPUCount:  r.CPUCount,
		TotalRAM:  strconv.Itoa(r.TotalRAM),
		UsedRAM:   strconv.Itoa(r.UsedRAM),
		DiskTotal: strconv.Itoa(r.DiskTotal) + " MB",
		DiskUsed:  strconv.Itoa(r.DiskUsed) + " MB",
		DiskFree:  strconv.Itoa(r.DiskFree) + " MB",
	}, nil
}

func hypervListDisks() ([]DiskInfo, error) {
	out, err := runCommand("powershell", "-NoProfile", "-Command",
		"Get-Disk | Select-Object Number,FriendlyName,@{N='SizeGB';E={[math]::Round($_.Size/1GB,2)}},PartitionStyle | ConvertTo-Json -Compress")
	if err != nil {
		return nil, err
	}

	output := strings.TrimSpace(out)
	if output == "" {
		return []DiskInfo{}, nil
	}
	if !strings.HasPrefix(output, "[") {
		output = "[" + output + "]"
	}

	var raw []struct {
		Number         int     `json:"Number"`
		FriendlyName   string  `json:"FriendlyName"`
		SizeGB         float64 `json:"SizeGB"`
		PartitionStyle string  `json:"PartitionStyle"`
	}
	if err := json.Unmarshal([]byte(output), &raw); err != nil {
		return nil, fmt.Errorf("failed to parse disk list: %w", err)
	}

	disks := make([]DiskInfo, 0, len(raw))
	for _, r := range raw {
		disks = append(disks, DiskInfo{
			Name:  fmt.Sprintf("Disk %d", r.Number),
			Size:  fmt.Sprintf("%.2f GB", r.SizeGB),
			Type:  r.PartitionStyle,
			Model: r.FriendlyName,
		})
	}
	return disks, nil
}
