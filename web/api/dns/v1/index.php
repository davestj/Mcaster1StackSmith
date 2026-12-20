<?php
/**
 * /api/dns/v1/ — MC1 DNS Management API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/DnsApi.class.php';
(new DnsApi())->run();
