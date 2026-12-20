// Package prom discovers existing in-cluster Prometheus.
// TODO: phase C-4 — implement opt-in helm install of kube-prometheus-stack.
package prom

import (
	"context"
	"fmt"

	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/k8s"
	metav1 "k8s.io/apimachinery/pkg/apis/meta/v1"
)

type Presence struct {
	Found     bool
	Namespace string
	Service   string
	URL       string
}

// Discover walks well-known namespaces (monitoring, prometheus, kube-prometheus-stack)
// looking for a Prometheus service. Returns nil + nil if no Prometheus found.
// Does NOT install Prometheus — that's phase C-4.
func Discover(ctx context.Context, kc *k8s.Client) (*Presence, error) {
	candidates := []string{"monitoring", "prometheus", "kube-prometheus-stack", "default"}
	for _, ns := range candidates {
		svcs, err := kc.Services(ctx, ns)
		if err != nil {
			continue
		}
		for _, s := range svcs.Items {
			name := s.Name
			if name == "prometheus-operated" || name == "prometheus-server" ||
				name == "kube-prometheus-stack-prometheus" || name == "prometheus-k8s" {
				port := int32(9090)
				if len(s.Spec.Ports) > 0 {
					port = s.Spec.Ports[0].Port
				}
				return &Presence{
					Found:     true,
					Namespace: ns,
					Service:   name,
					URL:       fmt.Sprintf("http://%s.%s.svc.cluster.local:%d", name, ns, port),
				}, nil
			}
		}
	}
	_ = metav1.ListOptions{} // keep import alive for future label-selector usage
	return &Presence{Found: false}, nil
}
