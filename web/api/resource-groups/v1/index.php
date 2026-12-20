<?php
/**
 * /api/resource-groups/v1/ — Resource Groups API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/ResourceGroupApi.class.php';
(new ResourceGroupApi())->run();
