<?php
/**
 * /api/k8s-agent/v1/ — stacksmith-k8-agent registration + heartbeat + state.
 * Phase C endpoint. Content-Type: application/json (manifest action returns yaml).
 */
require_once __DIR__ . "/../../../app/inc/api/K8sAgentApi.class.php";
(new K8sAgentApi())->run();
