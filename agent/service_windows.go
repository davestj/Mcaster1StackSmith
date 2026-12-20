//go:build windows

package main

import (
	"fmt"
	"log"
	"os"
	"strings"
	"time"

	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/eventlog"
	"golang.org/x/sys/windows/svc/mgr"
)

const serviceName = "StackSmithAgent"
const serviceDesc = "Mcaster1 StackSmith Infrastructure Agent"

// agentService implements svc.Handler for the Windows Service Control Manager.
type agentService struct {
	startFunc func() // the function that starts the HTTP server
}

func (s *agentService) Execute(args []string, req <-chan svc.ChangeRequest, status chan<- svc.Status) (bool, uint32) {
	const accepted = svc.AcceptStop | svc.AcceptShutdown
	status <- svc.Status{State: svc.StartPending}

	// Start the agent server in a goroutine
	go s.startFunc()

	status <- svc.Status{State: svc.Running, Accepts: accepted}
	log.Println("Windows Service: running")

	for c := range req {
		switch c.Cmd {
		case svc.Interrogate:
			status <- c.CurrentStatus
		case svc.Stop, svc.Shutdown:
			log.Println("Windows Service: stop requested")
			status <- svc.Status{State: svc.StopPending}
			return false, 0
		}
	}
	return false, 0
}

// isWindowsService detects if the process is running as a Windows Service.
func isWindowsService() bool {
	isSvc, err := svc.IsWindowsService()
	if err != nil {
		return false
	}
	return isSvc
}

// runAsService starts the agent under the Windows Service Control Manager.
func runAsService(startFunc func()) error {
	elog, err := eventlog.Open(serviceName)
	if err == nil {
		defer elog.Close()
		elog.Info(1, fmt.Sprintf("%s service starting", serviceName))
	}

	return svc.Run(serviceName, &agentService{startFunc: startFunc})
}

// installService installs the agent as a Windows Service.
func installService() error {
	exePath, err := os.Executable()
	if err != nil {
		return fmt.Errorf("getting executable path: %w", err)
	}

	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("connecting to service manager: %w", err)
	}
	defer m.Disconnect()

	// Check if already installed
	s, err := m.OpenService(serviceName)
	if err == nil {
		s.Close()
		return fmt.Errorf("service %s already exists", serviceName)
	}

	// Build args from current command-line flags (minus install/uninstall)
	var args []string
	for _, a := range os.Args[1:] {
		if a != "install" && a != "uninstall" && a != "start" && a != "stop" {
			args = append(args, a)
		}
	}

	s, err = m.CreateService(serviceName, exePath, mgr.Config{
		DisplayName: serviceDesc,
		Description: "StackSmith infrastructure management agent for hypervisor hosts. Provides REST API for VM lifecycle, storage, and monitoring.",
		StartType:   mgr.StartAutomatic,
	}, args...)
	if err != nil {
		return fmt.Errorf("creating service: %w", err)
	}
	defer s.Close()

	// Set recovery: restart on failure
	err = s.SetRecoveryActions([]mgr.RecoveryAction{
		{Type: mgr.ServiceRestart, Delay: 5 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 10 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 30 * time.Second},
	}, 86400) // reset failure count after 24h
	if err != nil {
		log.Printf("WARNING: could not set recovery actions: %v", err)
	}

	// Install event log source
	eventlog.InstallAsEventCreate(serviceName, eventlog.Error|eventlog.Warning|eventlog.Info)

	fmt.Printf("Service '%s' installed successfully.\n", serviceName)
	fmt.Println("Start with: net start StackSmithAgent")
	fmt.Printf("Args: %s %s\n", exePath, strings.Join(args, " "))
	return nil
}

// uninstallService removes the Windows Service.
func uninstallService() error {
	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("connecting to service manager: %w", err)
	}
	defer m.Disconnect()

	s, err := m.OpenService(serviceName)
	if err != nil {
		return fmt.Errorf("service %s not found: %w", serviceName, err)
	}
	defer s.Close()

	// Stop if running
	s.Control(svc.Stop)
	time.Sleep(2 * time.Second)

	err = s.Delete()
	if err != nil {
		return fmt.Errorf("deleting service: %w", err)
	}

	eventlog.Remove(serviceName)
	fmt.Printf("Service '%s' uninstalled.\n", serviceName)
	return nil
}

// startService starts the installed Windows Service.
func startService() error {
	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("connecting to service manager: %w", err)
	}
	defer m.Disconnect()

	s, err := m.OpenService(serviceName)
	if err != nil {
		return fmt.Errorf("service not found: %w", err)
	}
	defer s.Close()

	err = s.Start()
	if err != nil {
		return fmt.Errorf("starting service: %w", err)
	}

	fmt.Printf("Service '%s' started.\n", serviceName)
	return nil
}

// stopService stops the running Windows Service.
func stopService() error {
	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("connecting to service manager: %w", err)
	}
	defer m.Disconnect()

	s, err := m.OpenService(serviceName)
	if err != nil {
		return fmt.Errorf("service not found: %w", err)
	}
	defer s.Close()

	_, err = s.Control(svc.Stop)
	if err != nil {
		return fmt.Errorf("stopping service: %w", err)
	}

	fmt.Printf("Service '%s' stopped.\n", serviceName)
	return nil
}
