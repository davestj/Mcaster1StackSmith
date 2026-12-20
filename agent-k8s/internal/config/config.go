// Package config loads agent.yaml from the mounted ConfigMap.
package config

import (
	"fmt"
	"os"

	"gopkg.in/yaml.v3"
)

type Config struct {
	StackSmith StackSmith `yaml:"stacksmith"`
	API        APIConfig  `yaml:"api"`
	ClusterID  int        `yaml:"cluster_id"`
	NodeName   string     `yaml:"node_name"` // populated from K8s downward API at deploy time
}

type StackSmith struct {
	BaseURL        string `yaml:"base_url"`        // https://stacksmith.bthlcorp.local:9580
	BootstrapToken string `yaml:"bootstrap_token"` // one-time at register; replaced by long-lived token after register
	CABundle       string `yaml:"ca_bundle"`       // path to PEM with StackSmith CA
}

type APIConfig struct {
	BindAddr string `yaml:"bind_addr"` // 0.0.0.0
	Port     int    `yaml:"port"`      // 31430
	TLSCert  string `yaml:"tls_cert"`
	TLSKey   string `yaml:"tls_key"`
	ClientCA string `yaml:"client_ca"` // path to StackSmith client cert CA — for mTLS verification
}

func Load(path string) (*Config, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("read %s: %w", path, err)
	}
	var c Config
	if err := yaml.Unmarshal(b, &c); err != nil {
		return nil, fmt.Errorf("parse %s: %w", path, err)
	}
	if c.NodeName == "" {
		c.NodeName, _ = os.Hostname()
	}
	if c.API.Port == 0 {
		c.API.Port = 31430
	}
	if c.API.BindAddr == "" {
		c.API.BindAddr = "0.0.0.0"
	}
	return &c, nil
}
