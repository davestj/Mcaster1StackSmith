package main

import (
	"fmt"
	"os"
	"strings"
	"time"
)

// logStep prints a timestamped log message.
func logStep(format string, args ...interface{}) {
	ts := time.Now().Format("15:04:05")
	msg := fmt.Sprintf(format, args...)
	fmt.Printf("[%s] %s\n", ts, msg)
}

// logBanner prints a prominent section header.
func logBanner(format string, args ...interface{}) {
	msg := fmt.Sprintf(format, args...)
	sep := strings.Repeat("=", len(msg)+4)
	fmt.Printf("\n%s\n  %s\n%s\n", sep, msg, sep)
}

// writeFile writes content to a file with the given permissions.
func writeFile(path, content string, perm os.FileMode) error {
	return os.WriteFile(path, []byte(content), perm)
}

// removeFile deletes a file, ignoring errors if it doesn't exist.
func removeFile(path string) {
	if err := os.Remove(path); err != nil && !os.IsNotExist(err) {
		logStep("WARNING: Could not remove %s: %v", path, err)
	}
}
