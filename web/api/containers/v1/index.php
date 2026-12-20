<?php
/**
 * /api/containers/v1/ — Containers + Registry API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/ContainersApi.class.php';
(new ContainersApi())->run();
