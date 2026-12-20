<?php
/**
 * /api/security-groups/v1/ — Security Groups API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/SecurityGroupApi.class.php';
(new SecurityGroupApi())->run();
