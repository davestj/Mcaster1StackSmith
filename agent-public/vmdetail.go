package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"runtime"
	"strconv"
	"strings"
)

// VMDetail is a deep-probed VM with full specs.
type VMDetail struct {
	Name        string       `json:"name"`
	State       string       `json:"state"`
	ID          string       `json:"id,omitempty"`
	CPU         int          `json:"cpu"`
	MemoryMB    int          `json:"memory_mb"`
	OS          string       `json:"os,omitempty"`
	Platform    string       `json:"platform"` // kvm, hyperv
	Generation  string       `json:"generation,omitempty"`
	Firmware    string       `json:"firmware,omitempty"` // BIOS, UEFI
	Disks       []VMDisk     `json:"disks"`
	NICs        []VMNIC      `json:"nics"`
	Snapshots   int          `json:"snapshots"`
	Uptime      string       `json:"uptime,omitempty"`
	AutoStart   bool         `json:"autostart"`
	Notes       string       `json:"notes,omitempty"`
	Integration string       `json:"integration,omitempty"` // guest tools status
}

// VMDisk is a virtual disk attached to a VM.
type VMDisk struct {
	Path       string  `json:"path"`
	Format     string  `json:"format"`     // qcow2, raw, vhdx, vhd, vdi, img, vmdk
	SizeGB     float64 `json:"size_gb"`    // virtual size
	ActualGB   float64 `json:"actual_gb"`  // actual disk usage (sparse)
	Device     string  `json:"device"`     // vda, sda, IDE Controller 0
	Bus        string  `json:"bus"`        // virtio, ide, sata, scsi
	ReadOnly   bool    `json:"readonly"`
	Thin       bool    `json:"thin"`       // sparse/dynamic
}

// VMNIC is a virtual NIC.
type VMNIC struct {
	MAC     string `json:"mac"`
	Network string `json:"network"` // bridge name, vswitch
	Model   string `json:"model"`   // virtio, e1000, hyperv
	State   string `json:"state"`   // up, down
	IP      string `json:"ip,omitempty"`
}

// handleVMDeepProbe returns detailed specs for a single VM.
func handleVMDeepProbe(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "vm name required")
			return
		}

		var detail VMDetail
		detail.Name = name
		detail.Platform = string(platform)

		switch platform {
		case PlatformKVM:
			probeKVM(&detail, name)
		case PlatformHyperV:
			probeHyperV(&detail, name)
		default:
			writeError(w, http.StatusServiceUnavailable, "no hypervisor detected")
			return
		}

		writeJSON(w, http.StatusOK, detail)
	}
}

// handleVMDeepProbeAll returns detailed specs for ALL VMs.
func handleVMDeepProbeAll(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var vms []VMDetail

		switch platform {
		case PlatformKVM:
			vms = probeAllKVM()
		case PlatformHyperV:
			vms = probeAllHyperV()
		default:
			writeJSON(w, http.StatusOK, map[string]any{"vms": []any{}, "total": 0})
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"vms":      vms,
			"total":    len(vms),
			"platform": string(platform),
		})
	}
}

// --- KVM deep probe ---

func probeKVM(d *VMDetail, name string) {
	// dominfo
	out, _ := runCommand("virsh", "dominfo", name)
	for _, line := range strings.Split(out, "\n") {
		parts := strings.SplitN(line, ":", 2)
		if len(parts) != 2 { continue }
		key := strings.TrimSpace(parts[0])
		val := strings.TrimSpace(parts[1])
		switch key {
		case "Id":
			d.ID = val
		case "State":
			d.State = strings.ReplaceAll(val, " ", "")
		case "CPU(s)":
			d.CPU, _ = strconv.Atoi(val)
		case "Max memory":
			kb, _ := strconv.Atoi(strings.Fields(val)[0])
			d.MemoryMB = kb / 1024
		case "Autostart":
			d.AutoStart = val == "enable"
		case "OS Type":
			d.OS = val
		}
	}

	// dumpxml for firmware
	xmlOut, _ := runCommand("virsh", "dumpxml", name)
	if strings.Contains(xmlOut, "<loader") && strings.Contains(xmlOut, "OVMF") {
		d.Firmware = "UEFI"
	} else {
		d.Firmware = "BIOS"
	}
	if strings.Contains(xmlOut, "q35") {
		d.Generation = "Q35 (Gen2)"
	} else {
		d.Generation = "i440FX (Gen1)"
	}

	// Disks
	blkOut, _ := runCommand("virsh", "domblklist", name, "--details")
	for _, line := range strings.Split(blkOut, "\n") {
		fields := strings.Fields(line)
		if len(fields) < 4 || fields[0] == "Type" { continue }
		if fields[0] != "file" && fields[0] != "block" { continue }

		diskPath := fields[3]
		device := fields[2]
		bus := fields[1]

		disk := VMDisk{
			Path:   diskPath,
			Device: device,
			Bus:    bus,
		}

		// qemu-img info for format and sizes
		imgOut, err := runCommand("qemu-img", "info", "--output=json", diskPath)
		if err == nil {
			var imgInfo struct {
				Format      string `json:"format"`
				VirtualSize int64  `json:"virtual-size"`
				ActualSize  int64  `json:"actual-size"`
			}
			if json.Unmarshal([]byte(imgOut), &imgInfo) == nil {
				disk.Format = imgInfo.Format
				disk.SizeGB = float64(imgInfo.VirtualSize) / 1073741824
				disk.ActualGB = float64(imgInfo.ActualSize) / 1073741824
				disk.Thin = imgInfo.ActualSize < imgInfo.VirtualSize
			}
		} else {
			// Fallback: detect format from extension
			disk.Format = detectFormatFromPath(diskPath)
		}

		d.Disks = append(d.Disks, disk)
	}

	// NICs
	ifOut, _ := runCommand("virsh", "domiflist", name)
	for _, line := range strings.Split(ifOut, "\n") {
		fields := strings.Fields(line)
		if len(fields) < 5 || fields[0] == "Interface" { continue }
		nic := VMNIC{
			Network: fields[1] + ":" + fields[2],
			Model:   fields[3],
			MAC:     fields[4],
		}
		// Try to get IP
		ifAddr, _ := runCommand("virsh", "domifaddr", name, "--source", "agent")
		for _, al := range strings.Split(ifAddr, "\n") {
			if strings.Contains(al, fields[4]) {
				af := strings.Fields(al)
				if len(af) >= 4 {
					nic.IP = strings.Split(af[3], "/")[0]
				}
			}
		}
		d.NICs = append(d.NICs, nic)
	}

	// Snapshots count
	snapOut, _ := runCommand("virsh", "snapshot-list", name, "--name")
	snapCount := 0
	for _, s := range strings.Split(strings.TrimSpace(snapOut), "\n") {
		if strings.TrimSpace(s) != "" { snapCount++ }
	}
	d.Snapshots = snapCount

	// Guest agent info
	gaOut, _ := runCommand("virsh", "qemu-agent-command", name, `{"execute":"guest-info"}`)
	if strings.Contains(gaOut, "version") {
		d.Integration = "QEMU Guest Agent active"
	} else {
		d.Integration = "No guest agent"
	}
}

func probeAllKVM() []VMDetail {
	out, _ := runCommand("virsh", "list", "--all", "--name")
	var vms []VMDetail
	for _, name := range strings.Split(strings.TrimSpace(out), "\n") {
		name = strings.TrimSpace(name)
		if name == "" { continue }
		var d VMDetail
		d.Name = name
		d.Platform = "kvm"
		probeKVM(&d, name)
		vms = append(vms, d)
	}
	return vms
}

// --- Hyper-V deep probe ---

func probeHyperV(d *VMDetail, name string) {
	if runtime.GOOS != "windows" { return }

	out, _ := runCommand("powershell", "-Command", fmt.Sprintf(
		`$vm = Get-VM -Name '%s'; @{
			State = $vm.State
			CPU = $vm.ProcessorCount
			MemoryMB = [math]::Round($vm.MemoryAssigned/1MB)
			Generation = $vm.Generation
			Uptime = $vm.Uptime.ToString()
			AutoStart = $vm.AutomaticStartAction.ToString()
			Notes = $vm.Notes
			IntegrationServices = ($vm | Get-VMIntegrationService | Where-Object Enabled | Select-Object -ExpandProperty Name) -join ','
		} | ConvertTo-Json`, name))

	var info struct {
		State               int    `json:"State"`
		CPU                 int    `json:"CPU"`
		MemoryMB            int    `json:"MemoryMB"`
		Generation          int    `json:"Generation"`
		Uptime              string `json:"Uptime"`
		AutoStart           string `json:"AutoStart"`
		Notes               string `json:"Notes"`
		IntegrationServices string `json:"IntegrationServices"`
	}
	if json.Unmarshal([]byte(out), &info) == nil {
		stateMap := map[int]string{2: "running", 3: "shutoff", 6: "saved", 9: "paused"}
		d.State = stateMap[info.State]
		if d.State == "" { d.State = fmt.Sprintf("unknown(%d)", info.State) }
		d.CPU = info.CPU
		d.MemoryMB = info.MemoryMB
		d.Generation = fmt.Sprintf("Gen%d", info.Generation)
		d.Firmware = "UEFI"
		if info.Generation == 1 { d.Firmware = "BIOS" }
		d.Uptime = info.Uptime
		d.AutoStart = info.AutoStart != "Nothing"
		d.Notes = info.Notes
		d.Integration = info.IntegrationServices
	}

	// Disks
	diskOut, _ := runCommand("powershell", "-Command", fmt.Sprintf(
		`Get-VMHardDiskDrive -VMName '%s' | ForEach-Object {
			$vhd = Get-VHD -Path $_.Path -ErrorAction SilentlyContinue
			@{
				Path = $_.Path
				ControllerType = $_.ControllerType.ToString()
				ControllerNumber = $_.ControllerNumber
				Format = if($vhd){$vhd.VhdFormat.ToString()}else{'unknown'}
				SizeGB = if($vhd){[math]::Round($vhd.Size/1GB,2)}else{0}
				ActualGB = if($vhd){[math]::Round($vhd.FileSize/1GB,2)}else{0}
				Type = if($vhd){$vhd.VhdType.ToString()}else{'unknown'}
			}
		} | ConvertTo-Json`, name))

	var disks []struct {
		Path             string  `json:"Path"`
		ControllerType   string  `json:"ControllerType"`
		ControllerNumber int     `json:"ControllerNumber"`
		Format           string  `json:"Format"`
		SizeGB           float64 `json:"SizeGB"`
		ActualGB         float64 `json:"ActualGB"`
		Type             string  `json:"Type"`
	}
	if json.Unmarshal([]byte(diskOut), &disks) == nil {
		for _, dd := range disks {
			d.Disks = append(d.Disks, VMDisk{
				Path:     dd.Path,
				Format:   strings.ToLower(dd.Format),
				SizeGB:   dd.SizeGB,
				ActualGB: dd.ActualGB,
				Device:   fmt.Sprintf("%s %d", dd.ControllerType, dd.ControllerNumber),
				Bus:      strings.ToLower(dd.ControllerType),
				Thin:     dd.Type == "Dynamic",
			})
		}
	} else {
		// Single disk
		var single struct {
			Path string `json:"Path"`; ControllerType string `json:"ControllerType"`
			Format string `json:"Format"`; SizeGB float64 `json:"SizeGB"`; ActualGB float64 `json:"ActualGB"`; Type string `json:"Type"`
		}
		if json.Unmarshal([]byte(diskOut), &single) == nil && single.Path != "" {
			d.Disks = append(d.Disks, VMDisk{Path: single.Path, Format: strings.ToLower(single.Format), SizeGB: single.SizeGB, ActualGB: single.ActualGB, Thin: single.Type == "Dynamic"})
		}
	}

	// NICs
	nicOut, _ := runCommand("powershell", "-Command", fmt.Sprintf(
		`Get-VMNetworkAdapter -VMName '%s' | Select-Object Name,SwitchName,MacAddress,Status,@{N='IPs';E={$_.IPAddresses -join ','}} | ConvertTo-Json`, name))

	var nics []struct {
		Name       string `json:"Name"`
		SwitchName string `json:"SwitchName"`
		MacAddress string `json:"MacAddress"`
		Status     string `json:"Status"`
		IPs        string `json:"IPs"`
	}
	if json.Unmarshal([]byte(nicOut), &nics) == nil {
		for _, n := range nics {
			ip := ""
			for _, addr := range strings.Split(n.IPs, ",") {
				if strings.Contains(addr, ".") { ip = addr; break }
			}
			d.NICs = append(d.NICs, VMNIC{
				MAC:     formatMAC(n.MacAddress),
				Network: n.SwitchName,
				Model:   "hyperv",
				State:   strings.ToLower(n.Status),
				IP:      ip,
			})
		}
	}

	// Snapshots
	snapOut, _ := runCommand("powershell", "-Command", fmt.Sprintf(
		`(Get-VMSnapshot -VMName '%s' -ErrorAction SilentlyContinue).Count`, name))
	d.Snapshots, _ = strconv.Atoi(strings.TrimSpace(snapOut))
}

func probeAllHyperV() []VMDetail {
	if runtime.GOOS != "windows" { return nil }

	out, _ := runCommand("powershell", "-Command", `Get-VM | Select-Object -ExpandProperty Name`)
	var vms []VMDetail
	for _, name := range strings.Split(strings.TrimSpace(out), "\n") {
		name = strings.TrimSpace(name)
		if name == "" { continue }
		var d VMDetail
		d.Name = name
		d.Platform = "hyperv"
		probeHyperV(&d, name)
		vms = append(vms, d)
	}
	return vms
}

// --- Helpers ---

func detectFormatFromPath(path string) string {
	lower := strings.ToLower(path)
	switch {
	case strings.HasSuffix(lower, ".qcow2"):
		return "qcow2"
	case strings.HasSuffix(lower, ".vhdx"):
		return "vhdx"
	case strings.HasSuffix(lower, ".vhd"):
		return "vhd"
	case strings.HasSuffix(lower, ".vdi"):
		return "vdi"
	case strings.HasSuffix(lower, ".vmdk"):
		return "vmdk"
	case strings.HasSuffix(lower, ".img"):
		return "raw"
	case strings.HasSuffix(lower, ".raw"):
		return "raw"
	case strings.HasSuffix(lower, ".iso"):
		return "iso"
	default:
		return "unknown"
	}
}

func formatMAC(mac string) string {
	mac = strings.ReplaceAll(mac, "-", ":")
	if len(mac) == 12 {
		return mac[0:2] + ":" + mac[2:4] + ":" + mac[4:6] + ":" + mac[6:8] + ":" + mac[8:10] + ":" + mac[10:12]
	}
	return mac
}
