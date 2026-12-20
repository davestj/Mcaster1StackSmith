<?php
/**
 * /api/mc1vol/v1/ — MC1Vol Volume Management API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/Mc1volApi.class.php';
(new Mc1volApi())->run();
