package main

import (
	"bytes"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"
)

// agentCall makes an HTTP request to a StackSmith agent endpoint.
// host: IP address or hostname
// port: agent port (e.g., "9590" for hypervisor agent, "9591" for k8s-agent)
// token: bearer token for authentication
// method: HTTP method (GET, POST, etc.)
// path: API path (e.g., "/health", "/exec")
// body: request body (will be JSON-encoded if non-nil)
func agentCall(host, port, token, method, path string, body interface{}) (map[string]interface{}, error) {
	url := fmt.Sprintf("https://%s:%s%s", host, port, path)

	var reqBody io.Reader
	if body != nil {
		data, err := json.Marshal(body)
		if err != nil {
			return nil, fmt.Errorf("marshaling request body: %w", err)
		}
		reqBody = bytes.NewReader(data)
	}

	client := &http.Client{
		Timeout: 120 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
		},
	}
	req, err := http.NewRequest(method, url, reqBody)
	if err != nil {
		return nil, fmt.Errorf("building request to %s: %w", url, err)
	}

	if token != "" {
		req.Header.Set("X-Agent-Token", token)
	}
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	req.Header.Set("Accept", "application/json")

	resp, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("agent call %s %s: %w", method, url, err)
	}
	defer resp.Body.Close()

	respBody, err := io.ReadAll(resp.Body)
	if err != nil {
		return nil, fmt.Errorf("reading response from %s: %w", url, err)
	}

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return nil, fmt.Errorf("agent %s %s returned %d: %s", method, url, resp.StatusCode, string(respBody))
	}

	var result map[string]interface{}
	if len(respBody) > 0 {
		if err := json.Unmarshal(respBody, &result); err != nil {
			// Not JSON — return raw text in "output" key
			result = map[string]interface{}{
				"output": string(respBody),
			}
		}
	}

	return result, nil
}

// agentExec runs a command on a remote host via the agent's /exec endpoint.
// Returns the command output (stdout + stderr combined).
func agentExec(host, port, token, command string) (string, error) {
	payload := map[string]string{
		"command": command,
	}

	result, err := agentCall(host, port, token, "POST", "/exec", payload)
	if err != nil {
		return "", err
	}

	// Extract output from response
	if output, ok := result["output"]; ok {
		return fmt.Sprintf("%v", output), nil
	}
	if stdout, ok := result["stdout"]; ok {
		return fmt.Sprintf("%v", stdout), nil
	}

	// Return the entire response as JSON if no recognized output field
	data, _ := json.MarshalIndent(result, "", "  ")
	return string(data), nil
}

// agentHealthCheck verifies an agent is responding.
func agentHealthCheck(host, port, token string) error {
	_, err := agentCall(host, port, token, "GET", "/health", nil)
	if err != nil {
		return fmt.Errorf("agent at %s:%s not responding: %w", host, port, err)
	}
	return nil
}

// waitForAgent polls an agent until it responds or timeout is reached.
func waitForAgent(host, port, token string, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	interval := 5 * time.Second

	for time.Now().Before(deadline) {
		err := agentHealthCheck(host, port, token)
		if err == nil {
			return nil
		}
		logStep("  waiting for agent at %s:%s ... (%v)", host, port, err)
		time.Sleep(interval)
	}

	return fmt.Errorf("agent at %s:%s did not respond within %v", host, port, timeout)
}
