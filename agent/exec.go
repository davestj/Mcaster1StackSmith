package main

import (
	"bytes"
	"encoding/json"
	"net/http"
	"os/exec"
	"runtime"
	"time"
)

type ExecRequest struct {
	Command string `json:"command"`
	Timeout int    `json:"timeout"` // seconds, default 30
}

type ExecResponse struct {
	OK       bool   `json:"ok"`
	Stdout   string `json:"stdout"`
	Stderr   string `json:"stderr"`
	ExitCode int    `json:"exit_code"`
	Duration int64  `json:"duration_ms"`
}

// handleExec runs a command on the host and returns stdout/stderr/exit code.
func handleExec() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req ExecRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}
		if req.Command == "" {
			writeError(w, http.StatusBadRequest, "command required")
			return
		}
		if req.Timeout <= 0 {
			req.Timeout = 30
		}
		if req.Timeout > 300 {
			req.Timeout = 300 // cap at 5 minutes
		}

		ctx, cancel := contextWithTimeout(time.Duration(req.Timeout) * time.Second)
		defer cancel()

		var cmd *exec.Cmd
		if runtime.GOOS == "windows" {
			cmd = exec.CommandContext(ctx, "powershell", "-Command", req.Command)
		} else {
			cmd = exec.CommandContext(ctx, "bash", "-c", req.Command)
		}

		var stdout, stderr bytes.Buffer
		cmd.Stdout = &stdout
		cmd.Stderr = &stderr

		start := time.Now()
		err := cmd.Run()
		duration := time.Since(start).Milliseconds()

		exitCode := 0
		if err != nil {
			if exitErr, ok := err.(*exec.ExitError); ok {
				exitCode = exitErr.ExitCode()
			} else {
				exitCode = -1
			}
		}

		writeJSON(w, http.StatusOK, ExecResponse{
			OK:       exitCode == 0,
			Stdout:   stdout.String(),
			Stderr:   stderr.String(),
			ExitCode: exitCode,
			Duration: duration,
		})
	}
}

// handleTasks is polled by the agent to check for pending work from StackSmith.
func handleTasks(platform Platform) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// For now, return empty task list — the scheduler will push tasks
		// via the /exec endpoint. Future: agent polls StackSmith /api/agent/v1/?action=pending-tasks
		writeJSON(w, http.StatusOK, map[string]any{
			"tasks":    []any{},
			"platform": string(platform),
		})
	}
}
