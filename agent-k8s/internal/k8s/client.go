// Package k8s wraps the in-cluster client-go.
package k8s

import (
	"context"
	"fmt"

	corev1 "k8s.io/api/core/v1"
	metav1 "k8s.io/apimachinery/pkg/apis/meta/v1"
	"k8s.io/client-go/kubernetes"
	"k8s.io/client-go/rest"
)

type Client struct {
	Cs *kubernetes.Clientset
}

func NewInCluster() (*Client, error) {
	cfg, err := rest.InClusterConfig()
	if err != nil {
		return nil, fmt.Errorf("in-cluster config: %w", err)
	}
	cs, err := kubernetes.NewForConfig(cfg)
	if err != nil {
		return nil, fmt.Errorf("clientset: %w", err)
	}
	return &Client{Cs: cs}, nil
}

func (c *Client) Nodes(ctx context.Context) (*corev1.NodeList, error) {
	return c.Cs.CoreV1().Nodes().List(ctx, metav1.ListOptions{})
}

func (c *Client) Pods(ctx context.Context, ns string) (*corev1.PodList, error) {
	if ns == "" {
		return c.Cs.CoreV1().Pods("").List(ctx, metav1.ListOptions{})
	}
	return c.Cs.CoreV1().Pods(ns).List(ctx, metav1.ListOptions{})
}

func (c *Client) Events(ctx context.Context, ns string) (*corev1.EventList, error) {
	if ns == "" {
		return c.Cs.CoreV1().Events("").List(ctx, metav1.ListOptions{Limit: 100})
	}
	return c.Cs.CoreV1().Events(ns).List(ctx, metav1.ListOptions{Limit: 100})
}

func (c *Client) Services(ctx context.Context, ns string) (*corev1.ServiceList, error) {
	return c.Cs.CoreV1().Services(ns).List(ctx, metav1.ListOptions{})
}

// NodeReadySummary returns (total, ready) — used in heartbeat payload.
func (c *Client) NodeReadySummary(ctx context.Context) (int, int, error) {
	nl, err := c.Nodes(ctx)
	if err != nil {
		return 0, 0, err
	}
	ready := 0
	for _, n := range nl.Items {
		for _, cond := range n.Status.Conditions {
			if cond.Type == corev1.NodeReady && cond.Status == corev1.ConditionTrue {
				ready++
				break
			}
		}
	}
	return len(nl.Items), ready, nil
}
