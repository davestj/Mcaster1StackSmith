package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
)

// containerRuntime returns "podman" or "docker" based on what's installed.
func containerRuntime() string {
	if _, err := runCommand("which", "podman"); err == nil {
		return "podman"
	}
	if _, err := runCommand("which", "docker"); err == nil {
		return "docker"
	}
	return ""
}

// --- Container List ---

type ContainerInfo struct {
	ID      string `json:"id"`
	Name    string `json:"name"`
	Image   string `json:"image"`
	State   string `json:"state"`
	Status  string `json:"status"`
	Ports   string `json:"ports"`
	Created string `json:"created"`
}

func handleContainerList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime found (podman/docker)")
			return
		}

		out, err := runCommand(rt, "ps", "-a", "--format", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, "failed to list containers: "+err.Error())
			return
		}

		var containers []ContainerInfo

		// Podman outputs JSON array, Docker outputs line-delimited JSON
		if rt == "podman" {
			var podmanList []struct {
				ID      string   `json:"Id"`
				Names   []string `json:"Names"`
				Image   string   `json:"Image"`
				State   string   `json:"State"`
				Status  string   `json:"Status"`
				Ports   []struct {
					HostPort      int    `json:"host_port"`
					ContainerPort int    `json:"container_port"`
					Protocol      string `json:"protocol"`
				} `json:"Ports"`
				Created interface{} `json:"Created"`
			}
			if json.Unmarshal([]byte(out), &podmanList) == nil {
				for _, c := range podmanList {
					name := ""
					if len(c.Names) > 0 {
						name = c.Names[0]
					}
					ports := ""
					for i, p := range c.Ports {
						if i > 0 {
							ports += ", "
						}
						ports += fmt.Sprintf("%d:%d/%s", p.HostPort, p.ContainerPort, p.Protocol)
					}
					containers = append(containers, ContainerInfo{
						ID:      c.ID[:12],
						Name:    name,
						Image:   c.Image,
						State:   c.State,
						Status:  c.Status,
						Ports:   ports,
						Created: fmt.Sprintf("%v", c.Created),
					})
				}
			}
		} else {
			// Docker line-delimited JSON
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				var c struct {
					ID      string `json:"ID"`
					Names   string `json:"Names"`
					Image   string `json:"Image"`
					State   string `json:"State"`
					Status  string `json:"Status"`
					Ports   string `json:"Ports"`
					Created string `json:"CreatedAt"`
				}
				if json.Unmarshal([]byte(line), &c) == nil {
					containers = append(containers, ContainerInfo{
						ID:      c.ID[:12],
						Name:    c.Names,
						Image:   c.Image,
						State:   c.State,
						Status:  c.Status,
						Ports:   c.Ports,
						Created: c.Created,
					})
				}
			}
		}

		if containers == nil {
			containers = []ContainerInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"containers": containers,
			"total":      len(containers),
			"runtime":    rt,
		})
	}
}

// --- Container Inspect ---

func handleContainerInspect() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "container name required")
			return
		}
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		out, err := runCommand(rt, "inspect", name)
		if err != nil {
			writeError(w, http.StatusNotFound, "container not found: "+name)
			return
		}

		var data interface{}
		if json.Unmarshal([]byte(out), &data) != nil {
			writeJSON(w, http.StatusOK, map[string]any{"raw": out})
			return
		}
		writeJSON(w, http.StatusOK, data)
	}
}

// --- Container Actions (start/stop/restart/rm) ---

func handleContainerAction(action string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "container name required")
			return
		}
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		args := []string{action}
		if action == "rm" {
			args = append(args, "-f")
		}
		args = append(args, name)

		out, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("%s %s failed: %s", action, name, err.Error()))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":        true,
			"container": name,
			"action":    action,
			"output":    strings.TrimSpace(out),
		})
	}
}

// --- Container Logs ---

func handleContainerLogs() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "container name required")
			return
		}
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		tail := r.URL.Query().Get("tail")
		if tail == "" {
			tail = "100"
		}

		out, _ := runCommand(rt, "logs", "--tail", tail, name)
		writeJSON(w, http.StatusOK, map[string]any{
			"container": name,
			"logs":      out,
			"tail":      tail,
		})
	}
}

// --- Image List ---

func handleImageList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		out, err := runCommand(rt, "images", "--format", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, "failed to list images: "+err.Error())
			return
		}

		var images []map[string]interface{}
		if rt == "podman" {
			json.Unmarshal([]byte(out), &images)
		} else {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				var img map[string]interface{}
				if json.Unmarshal([]byte(line), &img) == nil {
					images = append(images, img)
				}
			}
		}

		if images == nil {
			images = []map[string]interface{}{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"images":  images,
			"total":   len(images),
			"runtime": rt,
		})
	}
}

// --- Image Pull ---

func handleImagePull() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Image string `json:"image"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Image == "" {
			writeError(w, http.StatusBadRequest, "image name required in JSON body")
			return
		}

		out, err := runCommand(rt, "pull", body.Image)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "pull failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"image":  body.Image,
			"output": strings.TrimSpace(out),
		})
	}
}

// --- Image Remove ---

func handleImageRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Image string `json:"image"`
			Force bool   `json:"force"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Image == "" {
			writeError(w, http.StatusBadRequest, "image name required in JSON body")
			return
		}

		args := []string{"rmi"}
		if body.Force {
			args = append(args, "-f")
		}
		args = append(args, body.Image)

		out, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "remove failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"image":  body.Image,
			"output": strings.TrimSpace(out),
		})
	}
}

// --- Network List ---

func handleNetworkList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		out, err := runCommand(rt, "network", "ls", "--format", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, "failed to list networks: "+err.Error())
			return
		}

		var networks []map[string]interface{}
		if rt == "podman" {
			json.Unmarshal([]byte(out), &networks)
		} else {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				var net map[string]interface{}
				if json.Unmarshal([]byte(line), &net) == nil {
					networks = append(networks, net)
				}
			}
		}

		// Normalize to consistent field names
		var result []map[string]string
		for _, n := range networks {
			entry := map[string]string{
				"name":   fmt.Sprintf("%v", n["Name"]),
				"driver": fmt.Sprintf("%v", n["Driver"]),
				"scope":  fmt.Sprintf("%v", n["Scope"]),
				"id":     fmt.Sprintf("%v", n["ID"]),
			}
			result = append(result, entry)
		}
		if result == nil {
			result = []map[string]string{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"networks": result,
			"total":    len(result),
			"runtime":  rt,
		})
	}
}

// --- Network Create ---

func handleNetworkCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Name    string `json:"name"`
			Driver  string `json:"driver"`
			Subnet  string `json:"subnet"`
			Gateway string `json:"gateway"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "network name required in JSON body")
			return
		}

		args := []string{"network", "create"}
		if body.Driver != "" {
			args = append(args, "--driver", body.Driver)
		}
		if body.Subnet != "" {
			args = append(args, "--subnet", body.Subnet)
		}
		if body.Gateway != "" {
			args = append(args, "--gateway", body.Gateway)
		}
		args = append(args, body.Name)

		out, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "network create failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"name":   body.Name,
			"output": strings.TrimSpace(out),
		})
	}
}

// --- Network Remove ---

func handleNetworkRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Name string `json:"name"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "network name required in JSON body")
			return
		}

		_, err := runCommand(rt, "network", "rm", body.Name)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "network remove failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":   true,
			"name": body.Name,
		})
	}
}

// --- Volume List ---

func handleVolumeList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		out, err := runCommand(rt, "volume", "ls", "--format", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, "failed to list volumes: "+err.Error())
			return
		}

		var volumes []map[string]interface{}
		if rt == "podman" {
			json.Unmarshal([]byte(out), &volumes)
		} else {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				var vol map[string]interface{}
				if json.Unmarshal([]byte(line), &vol) == nil {
					volumes = append(volumes, vol)
				}
			}
		}

		// Normalize to consistent field names
		var result []map[string]string
		for _, v := range volumes {
			entry := map[string]string{
				"name":       fmt.Sprintf("%v", v["Name"]),
				"driver":     fmt.Sprintf("%v", v["Driver"]),
				"mountpoint": fmt.Sprintf("%v", v["Mountpoint"]),
			}
			result = append(result, entry)
		}
		if result == nil {
			result = []map[string]string{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"volumes": result,
			"total":   len(result),
			"runtime": rt,
		})
	}
}

// --- Volume Create ---

func handleVolumeCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Name   string `json:"name"`
			Driver string `json:"driver"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "volume name required in JSON body")
			return
		}

		args := []string{"volume", "create"}
		if body.Driver != "" {
			args = append(args, "--driver", body.Driver)
		}
		args = append(args, body.Name)

		_, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "volume create failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":   true,
			"name": body.Name,
		})
	}
}

// --- Volume Remove ---

func handleVolumeRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Name  string `json:"name"`
			Force bool   `json:"force"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "volume name required in JSON body")
			return
		}

		args := []string{"volume", "rm"}
		if body.Force {
			args = append(args, "-f")
		}
		args = append(args, body.Name)

		_, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "volume remove failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":   true,
			"name": body.Name,
		})
	}
}

// --- Container Stats ---

func handleContainerStats() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "container name required")
			return
		}
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		out, err := runCommand(rt, "stats", "--no-stream", "--format", "json", name)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "stats failed: "+err.Error())
			return
		}

		// Parse the JSON output — podman returns array, docker returns line-delimited
		var stats map[string]interface{}
		if rt == "podman" {
			var arr []map[string]interface{}
			if json.Unmarshal([]byte(out), &arr) == nil && len(arr) > 0 {
				stats = arr[0]
			}
		} else {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				if json.Unmarshal([]byte(line), &stats) == nil {
					break
				}
			}
		}

		if stats == nil {
			stats = map[string]interface{}{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"container": name,
			"stats":     stats,
			"runtime":   rt,
		})
	}
}

// --- Image Tag ---

func handleImageTag() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Source string `json:"source"`
			Target string `json:"target"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Source == "" || body.Target == "" {
			writeError(w, http.StatusBadRequest, "source and target required in JSON body")
			return
		}

		_, err := runCommand(rt, "tag", body.Source, body.Target)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "tag failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"source": body.Source,
			"target": body.Target,
		})
	}
}

// --- Image Search ---

func handleImageSearch() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Term  string `json:"term"`
			Limit int    `json:"limit"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Term == "" {
			writeError(w, http.StatusBadRequest, "search term required in JSON body")
			return
		}

		if body.Limit <= 0 {
			body.Limit = 25
		}

		args := []string{"search", "--format", "json", body.Term, "--limit", fmt.Sprintf("%d", body.Limit)}
		out, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "search failed: "+err.Error())
			return
		}

		var results []map[string]interface{}
		if rt == "podman" {
			json.Unmarshal([]byte(out), &results)
		} else {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				if line == "" {
					continue
				}
				var item map[string]interface{}
				if json.Unmarshal([]byte(line), &item) == nil {
					results = append(results, item)
				}
			}
		}

		if results == nil {
			results = []map[string]interface{}{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"results": results,
			"total":   len(results),
		})
	}
}

// --- Container Run ---

func handleContainerRun() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		rt := containerRuntime()
		if rt == "" {
			writeError(w, http.StatusServiceUnavailable, "no container runtime")
			return
		}

		var body struct {
			Image   string            `json:"image"`
			Name    string            `json:"name"`
			Ports   []string          `json:"ports"`
			Env     map[string]string `json:"env"`
			Volumes []string          `json:"volumes"`
			Detach  bool              `json:"detach"`
			Restart string            `json:"restart"`
		}
		if json.NewDecoder(r.Body).Decode(&body) != nil || body.Image == "" {
			writeError(w, http.StatusBadRequest, "image required in JSON body")
			return
		}

		args := []string{"run"}
		if body.Detach {
			args = append(args, "-d")
		}
		if body.Name != "" {
			args = append(args, "--name", body.Name)
		}
		if body.Restart != "" {
			args = append(args, "--restart", body.Restart)
		}
		for _, p := range body.Ports {
			args = append(args, "-p", p)
		}
		for k, v := range body.Env {
			args = append(args, "-e", k+"="+v)
		}
		for _, v := range body.Volumes {
			args = append(args, "-v", v)
		}
		args = append(args, body.Image)

		out, err := runCommand(rt, args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "run failed: "+err.Error())
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":           true,
			"container_id": strings.TrimSpace(out),
			"image":        body.Image,
			"name":         body.Name,
			"runtime":      rt,
		})
	}
}
