-- StackSmith Volume Storage Migration
-- Adds: format, storage_path, thin_provisioned, host_name to mc1_volumes

ALTER TABLE mc1_volumes
    ADD COLUMN IF NOT EXISTS format ENUM('qcow2','raw','vhdx','vhd','vmdk','vdi') DEFAULT 'qcow2' AFTER filesystem,
    ADD COLUMN IF NOT EXISTS storage_path VARCHAR(500) DEFAULT NULL AFTER format,
    ADD COLUMN IF NOT EXISTS thin_provisioned TINYINT(1) DEFAULT 1 AFTER storage_path;

-- host_name may already exist from 002; safe to add IF NOT EXISTS
ALTER TABLE mc1_volumes
    ADD COLUMN IF NOT EXISTS host_name VARCHAR(100) DEFAULT NULL AFTER thin_provisioned;
