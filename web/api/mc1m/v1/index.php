<?php
/**
 * /api/mc1m/v1/ — MC1M (Mcaster1 Machine Images) API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/Mc1mApi.class.php';
(new Mc1mApi())->run();
