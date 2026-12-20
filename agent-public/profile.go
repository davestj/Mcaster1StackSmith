package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
)

// SystemProfile is the full hardware/software inventory of a host.
type SystemProfile struct {
	Hostname       string            `json:"hostname"`
	Platform       string            `json:"platform"`        // kvm, hyperv, proxmox, vbox, bare
	OS             string            `json:"os"`              // Ubuntu 24.04, Debian 13, Windows 11 Pro
	OSVersion      string            `json:"os_version"`      // 24.04, 13, 11
	Kernel         string            `json:"kernel"`          // 6.17.0-20-generic
	Arch           string            `json:"arch"`            // amd64, arm64
	CPU            CPUInfo           `json:"cpu"`
	Memory         MemoryInfo        `json:"memory"`
	Disks          []ProfileDisk        `json:"disks"`
	NICs           []NICInfo         `json:"nics"`
	GPU            []GPUInfo         `json:"gpu"`
	Hypervisor     HypervisorInfo    `json:"hypervisor"`
	Services       map[string]string `json:"services"`        // service → status
	AgentVersion   string            `json:"agent_version"`
	CollectedAt    string            `json:"collected_at"`
}

type CPUInfo struct {
	Model    string `json:"model"`
	Vendor   string `json:"vendor"`
	Cores    int    `json:"cores"`
	Threads  int    `json:"threads"`
	Sockets  int    `json:"sockets"`
	MHz      string `json:"mhz"`
	Cache    string `json:"cache"`
}

type MemoryInfo struct {
	TotalMB   int `json:"total_mb"`
	UsedMB    int `json:"used_mb"`
	FreeMB    int `json:"free_mb"`
	SwapMB    int `json:"swap_mb"`
	DIMMs     int `json:"dimms"`
}

type ProfileDisk struct {
	Name       string  `json:"name"`
	Type       string  `json:"type"`       // nvme, ssd, hdd
	Model      string  `json:"model"`
	SizeGB     float64 `json:"size_gb"`
	Serial     string  `json:"serial"`
	Transport  string  `json:"transport"`  // sata, nvme, usb, scsi
	Rotational bool    `json:"rotational"`
}

type NICInfo struct {
	Name      string `json:"name"`
	MAC       string `json:"mac"`
	IP        string `json:"ip"`
	Speed     string `json:"speed"`
	State     string `json:"state"` // up, down
	Driver    string `json:"driver"`
}

type GPUInfo struct {
	Name   string `json:"name"`
	Vendor string `json:"vendor"`
	VRAM   string `json:"vram"`
	Driver string `json:"driver"`
}

type HypervisorInfo struct {
	Type       string `json:"type"`        // kvm, hyperv, proxmox, vbox, none
	Version    string `json:"version"`
	LibvirtVer string `json:"libvirt_ver"`
	VMCount    int    `json:"vm_count"`
	Capable    bool   `json:"capable"`
}

// handleProfile returns a full system profile.
func handleProfile(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var profile SystemProfile
		profile.AgentVersion = "1.0.0"
		profile.Platform = string(platform)
		profile.Arch = runtime.GOARCH
		profile.CollectedAt = fmt.Sprintf("%s", timeNowUTC())

		hostname, _ := os.Hostname()
		profile.Hostname = hostname

		if runtime.GOOS == "windows" {
			profileWindows(&profile)
		} else {
			profileLinux(&profile)
		}

		writeJSON(w, http.StatusOK, profile)
	}
}

func timeNowUTC() string {
	return fmt.Sprintf("%s", strings.Split(fmt.Sprintf("%v", exec.Command("date", "-u", "+%Y-%m-%dT%H:%M:%SZ").Args), " "))
}

// --- Linux profiling ---

func profileLinux(p *SystemProfile) {
	// OS info
	if data, err := os.ReadFile("/etc/os-release"); err == nil {
		for _, line := range strings.Split(string(data), "\n") {
			if strings.HasPrefix(line, "PRETTY_NAME=") {
				p.OS = strings.Trim(strings.TrimPrefix(line, "PRETTY_NAME="), "\"")
			}
			if strings.HasPrefix(line, "VERSION_ID=") {
				p.OSVersion = strings.Trim(strings.TrimPrefix(line, "VERSION_ID="), "\"")
			}
		}
	}

	// Kernel
	if out, err := exec.Command("uname", "-r").Output(); err == nil {
		p.Kernel = strings.TrimSpace(string(out))
	}

	// CPU
	if data, err := os.ReadFile("/proc/cpuinfo"); err == nil {
		lines := strings.Split(string(data), "\n")
		cores := 0
		for _, line := range lines {
			if strings.HasPrefix(line, "model name") {
				p.CPU.Model = strings.TrimSpace(strings.SplitN(line, ":", 2)[1])
			}
			if strings.HasPrefix(line, "vendor_id") {
				p.CPU.Vendor = strings.TrimSpace(strings.SplitN(line, ":", 2)[1])
			}
			if strings.HasPrefix(line, "cpu MHz") {
				p.CPU.MHz = strings.TrimSpace(strings.SplitN(line, ":", 2)[1])
			}
			if strings.HasPrefix(line, "cache size") {
				p.CPU.Cache = strings.TrimSpace(strings.SplitN(line, ":", 2)[1])
			}
			if strings.HasPrefix(line, "processor") {
				cores++
			}
		}
		p.CPU.Threads = cores
	}
	if out, err := exec.Command("nproc").Output(); err == nil {
		p.CPU.Cores, _ = strconv.Atoi(strings.TrimSpace(string(out)))
	}
	// Physical sockets
	if out, err := exec.Command("bash", "-c", "cat /proc/cpuinfo | grep 'physical id' | sort -u | wc -l").Output(); err == nil {
		p.CPU.Sockets, _ = strconv.Atoi(strings.TrimSpace(string(out)))
		if p.CPU.Sockets == 0 { p.CPU.Sockets = 1 }
	}

	// Memory
	if data, err := os.ReadFile("/proc/meminfo"); err == nil {
		for _, line := range strings.Split(string(data), "\n") {
			if strings.HasPrefix(line, "MemTotal:") {
				kb := extractKB(line)
				p.Memory.TotalMB = kb / 1024
			}
			if strings.HasPrefix(line, "MemFree:") {
				kb := extractKB(line)
				p.Memory.FreeMB = kb / 1024
			}
			if strings.HasPrefix(line, "SwapTotal:") {
				kb := extractKB(line)
				p.Memory.SwapMB = kb / 1024
			}
		}
		p.Memory.UsedMB = p.Memory.TotalMB - p.Memory.FreeMB
	}
	// DIMM count
	if out, err := exec.Command("bash", "-c", "sudo dmidecode -t memory 2>/dev/null | grep -c 'Size:.*MB\\|Size:.*GB' || echo 0").Output(); err == nil {
		p.Memory.DIMMs, _ = strconv.Atoi(strings.TrimSpace(string(out)))
	}

	// Disks
	if out, err := exec.Command("lsblk", "-J", "-o", "NAME,SIZE,TYPE,MODEL,SERIAL,ROTA,TRAN").Output(); err == nil {
		var lsblk struct {
			Blockdevices []struct {
				Name   string      `json:"name"`
				Size   string      `json:"size"`
				Type   string      `json:"type"`
				Model  interface{} `json:"model"`
				Serial interface{} `json:"serial"`
				Rota   interface{} `json:"rota"`
				Tran   interface{} `json:"tran"`
			} `json:"blockdevices"`
		}
		if json.Unmarshal(out, &lsblk) == nil {
			for _, d := range lsblk.Blockdevices {
				if d.Type != "disk" { continue }
				diskType := "hdd"
				rotational := fmt.Sprintf("%v", d.Rota) == "true" || fmt.Sprintf("%v", d.Rota) == "1"
				model := fmt.Sprintf("%v", d.Model)
				serial := fmt.Sprintf("%v", d.Serial)
				tran := fmt.Sprintf("%v", d.Tran)
				if model == "<nil>" { model = "" }
				if serial == "<nil>" { serial = "" }
				if tran == "<nil>" { tran = "" }
				if !rotational {
					if strings.Contains(tran, "nvme") || strings.HasPrefix(d.Name, "nvme") {
						diskType = "nvme"
					} else {
						diskType = "ssd"
					}
				}
				sizeGB := parseSizeToGB(d.Size)
				p.Disks = append(p.Disks, ProfileDisk{
					Name:       d.Name,
					Type:       diskType,
					Model:      strings.TrimSpace(model),
					SizeGB:     sizeGB,
					Serial:     strings.TrimSpace(serial),
					Transport:  tran,
					Rotational: rotational,
				})
			}
		}
	}

	// NICs
	if out, err := exec.Command("ip", "-j", "addr", "show").Output(); err == nil {
		var ifaces []struct {
			Ifname  string `json:"ifname"`
			Address string `json:"address"`
			Link    string `json:"link_type"`
			Operstate string `json:"operstate"`
			AddrInfo []struct {
				Local string `json:"local"`
			} `json:"addr_info"`
		}
		if json.Unmarshal(out, &ifaces) == nil {
			for _, iface := range ifaces {
				if iface.Ifname == "lo" { continue }
				ip := ""
				if len(iface.AddrInfo) > 0 {
					ip = iface.AddrInfo[0].Local
				}
				p.NICs = append(p.NICs, NICInfo{
					Name:  iface.Ifname,
					MAC:   iface.Address,
					IP:    ip,
					State: iface.Operstate,
				})
			}
		}
	}

	// GPU
	if out, err := exec.Command("lspci").Output(); err == nil {
		for _, line := range strings.Split(string(out), "\n") {
			if strings.Contains(line, "VGA") || strings.Contains(line, "3D") || strings.Contains(line, "Display") {
				parts := strings.SplitN(line, ": ", 2)
				if len(parts) == 2 {
					p.GPU = append(p.GPU, GPUInfo{Name: strings.TrimSpace(parts[1])})
				}
			}
		}
	}

	// Hypervisor detection
	p.Hypervisor.Type = "none"
	if _, err := exec.LookPath("virsh"); err == nil {
		p.Hypervisor.Type = "kvm"
		p.Hypervisor.Capable = true
		if out, err := exec.Command("virsh", "version", "--daemon").Output(); err == nil {
			for _, line := range strings.Split(string(out), "\n") {
				if strings.Contains(line, "libvirt") {
					p.Hypervisor.LibvirtVer = strings.TrimSpace(strings.SplitN(line, ":", 2)[1])
				}
				if strings.Contains(line, "hypervisor") || strings.Contains(line, "QEMU") {
					p.Hypervisor.Version = strings.TrimSpace(line)
				}
			}
		}
		if out, err := exec.Command("virsh", "list", "--all", "--name").Output(); err == nil {
			count := 0
			for _, line := range strings.Split(strings.TrimSpace(string(out)), "\n") {
				if strings.TrimSpace(line) != "" { count++ }
			}
			p.Hypervisor.VMCount = count
		}
	}
	if _, err := exec.LookPath("pveversion"); err == nil {
		p.Hypervisor.Type = "proxmox"
		p.Hypervisor.Capable = true
		if out, err := exec.Command("pveversion").Output(); err == nil {
			p.Hypervisor.Version = strings.TrimSpace(string(out))
		}
	}
	if _, err := exec.LookPath("VBoxManage"); err == nil {
		p.Hypervisor.Type = "vbox"
		p.Hypervisor.Capable = true
		if out, err := exec.Command("VBoxManage", "--version").Output(); err == nil {
			p.Hypervisor.Version = strings.TrimSpace(string(out))
		}
	}

	// Key services
	p.Services = map[string]string{}
	for _, svc := range []string{"sshd", "named", "samba-ad-dc", "containerd", "kubelet", "docker", "podman", "nginx", "postfix", "dovecot"} {
		if out, err := exec.Command("systemctl", "is-active", svc).Output(); err == nil {
			p.Services[svc] = strings.TrimSpace(string(out))
		}
	}
}

// --- Windows profiling ---

func profileWindows(p *SystemProfile) {
	ctx, cancel := contextWithTimeout(cmdTimeout)
	defer cancel()

	// OS
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`(Get-CimInstance Win32_OperatingSystem).Caption`).Output(); err == nil {
		p.OS = strings.TrimSpace(string(out))
	}
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`(Get-CimInstance Win32_OperatingSystem).Version`).Output(); err == nil {
		p.OSVersion = strings.TrimSpace(string(out))
	}
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`(Get-CimInstance Win32_OperatingSystem).BuildNumber`).Output(); err == nil {
		p.Kernel = "Build " + strings.TrimSpace(string(out))
	}

	// CPU
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`Get-CimInstance Win32_Processor | Select-Object Name,NumberOfCores,NumberOfLogicalProcessors,MaxClockSpeed | ConvertTo-Json`).Output(); err == nil {
		var cpu struct {
			Name                     string `json:"Name"`
			NumberOfCores            int    `json:"NumberOfCores"`
			NumberOfLogicalProcessors int   `json:"NumberOfLogicalProcessors"`
			MaxClockSpeed            int    `json:"MaxClockSpeed"`
		}
		if json.Unmarshal(out, &cpu) == nil {
			p.CPU.Model = cpu.Name
			p.CPU.Cores = cpu.NumberOfCores
			p.CPU.Threads = cpu.NumberOfLogicalProcessors
			p.CPU.MHz = fmt.Sprintf("%d", cpu.MaxClockSpeed)
			p.CPU.Sockets = 1
		}
	}

	// Memory
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`@{TotalMB=[math]::Round((Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory/1MB);FreeMB=[math]::Round((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory/1KB)} | ConvertTo-Json`).Output(); err == nil {
		var mem struct {
			TotalMB int `json:"TotalMB"`
			FreeMB  int `json:"FreeMB"`
		}
		if json.Unmarshal(out, &mem) == nil {
			p.Memory.TotalMB = mem.TotalMB
			p.Memory.FreeMB = mem.FreeMB
			p.Memory.UsedMB = mem.TotalMB - mem.FreeMB
		}
	}

	// Disks
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`Get-PhysicalDisk | Select-Object FriendlyName,MediaType,Size,SerialNumber,BusType | ConvertTo-Json`).Output(); err == nil {
		var disks []struct {
			FriendlyName string  `json:"FriendlyName"`
			MediaType    int     `json:"MediaType"`
			Size         float64 `json:"Size"`
			SerialNumber string  `json:"SerialNumber"`
			BusType      int     `json:"BusType"`
		}
		if json.Unmarshal(out, &disks) == nil {
			for _, d := range disks {
				diskType := "unknown"
				switch d.MediaType {
				case 3: diskType = "hdd"
				case 4: diskType = "ssd"
				}
				if d.BusType == 17 { diskType = "nvme" }
				transport := "unknown"
				switch d.BusType {
				case 3: transport = "ata"
				case 11: transport = "sata"
				case 17: transport = "nvme"
				case 7: transport = "usb"
				}
				p.Disks = append(p.Disks, ProfileDisk{
					Name:      d.FriendlyName,
					Type:      diskType,
					SizeGB:    d.Size / 1073741824,
					Serial:    strings.TrimSpace(d.SerialNumber),
					Transport: transport,
				})
			}
		}
	}

	// NICs
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`Get-NetAdapter | Where-Object {$_.Status -eq 'Up'} | Select-Object Name,MacAddress,LinkSpeed,Status | ConvertTo-Json`).Output(); err == nil {
		var nics []struct {
			Name       string `json:"Name"`
			MacAddress string `json:"MacAddress"`
			LinkSpeed  string `json:"LinkSpeed"`
			Status     string `json:"Status"`
		}
		if json.Unmarshal(out, &nics) == nil {
			for _, n := range nics {
				p.NICs = append(p.NICs, NICInfo{
					Name:  n.Name,
					MAC:   n.MacAddress,
					Speed: n.LinkSpeed,
					State: strings.ToLower(n.Status),
				})
			}
		}
	}

	// GPU
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`Get-CimInstance Win32_VideoController | Select-Object Name,AdapterRAM,DriverVersion | ConvertTo-Json`).Output(); err == nil {
		var gpus []struct {
			Name          string  `json:"Name"`
			AdapterRAM    float64 `json:"AdapterRAM"`
			DriverVersion string  `json:"DriverVersion"`
		}
		if json.Unmarshal(out, &gpus) == nil {
			for _, g := range gpus {
				vram := ""
				if g.AdapterRAM > 0 {
					vram = fmt.Sprintf("%.0f MB", g.AdapterRAM/1048576)
				}
				p.GPU = append(p.GPU, GPUInfo{
					Name:   g.Name,
					VRAM:   vram,
					Driver: g.DriverVersion,
				})
			}
		}
	}

	// Hypervisor
	p.Hypervisor.Type = "none"
	if out, err := exec.CommandContext(ctx, "powershell", "-Command",
		`(Get-WindowsOptionalFeature -Online -FeatureName Microsoft-Hyper-V).State 2>$null`).Output(); err == nil {
		state := strings.TrimSpace(string(out))
		if state == "Enabled" {
			p.Hypervisor.Type = "hyperv"
			p.Hypervisor.Capable = true
			if out2, err := exec.CommandContext(ctx, "powershell", "-Command",
				`(Get-VM).Count`).Output(); err == nil {
				p.Hypervisor.VMCount, _ = strconv.Atoi(strings.TrimSpace(string(out2)))
			}
		}
	}
	// Check VirtualBox
	if _, err := exec.LookPath("VBoxManage"); err == nil {
		if p.Hypervisor.Type == "none" {
			p.Hypervisor.Type = "vbox"
			p.Hypervisor.Capable = true
		}
		if out, err := exec.Command("VBoxManage", "--version").Output(); err == nil {
			p.Hypervisor.Version = strings.TrimSpace(string(out))
		}
	}

	// Services
	p.Services = map[string]string{}
	for _, svc := range []string{"sshd", "vmms", "dns", "W32Time"} {
		if out, err := exec.CommandContext(ctx, "powershell", "-Command",
			fmt.Sprintf(`(Get-Service '%s' -ErrorAction SilentlyContinue).Status`, svc)).Output(); err == nil {
			status := strings.TrimSpace(string(out))
			if status != "" {
				p.Services[svc] = strings.ToLower(status)
			}
		}
	}
}

// --- Helpers ---

func extractKB(line string) int {
	fields := strings.Fields(line)
	if len(fields) >= 2 {
		v, _ := strconv.Atoi(fields[1])
		return v
	}
	return 0
}

func parseSizeToGB(s string) float64 {
	s = strings.TrimSpace(s)
	multiplier := 1.0
	if strings.HasSuffix(s, "T") {
		multiplier = 1024
		s = strings.TrimSuffix(s, "T")
	} else if strings.HasSuffix(s, "G") {
		s = strings.TrimSuffix(s, "G")
	} else if strings.HasSuffix(s, "M") {
		multiplier = 1.0 / 1024
		s = strings.TrimSuffix(s, "M")
	}
	v, _ := strconv.ParseFloat(s, 64)
	return v * multiplier
}
