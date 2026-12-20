//go:build !windows

package main

// On non-Windows platforms, service commands are no-ops.
// The agent runs as a foreground process managed by systemd.

func isWindowsService() bool { return false }

func runAsService(startFunc func()) error {
	startFunc()
	return nil
}

func installService() error {
	println("Windows Service install is only available on Windows. Use systemd on Linux.")
	return nil
}

func uninstallService() error {
	println("Windows Service uninstall is only available on Windows.")
	return nil
}

func startService() error {
	println("Use: systemctl start stacksmith-agent")
	return nil
}

func stopService() error {
	println("Use: systemctl stop stacksmith-agent")
	return nil
}
