<?php
/**
 * /api/k8s/v1/ — Kubernetes API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . "/../../../app/inc/api/K8sApi.class.php";
(new K8sApi())->run();
