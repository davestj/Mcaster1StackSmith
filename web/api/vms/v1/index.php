<?php
/**
 * /api/vms/v1/ — Virtual Machines API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/VmsApi.class.php';
(new VmsApi())->run();
