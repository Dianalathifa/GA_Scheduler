-- ============================================================
-- DDL TAMBAHAN: Sistem Penjadwalan Produksi GA
-- Target DB  : tmprd (tabel baru + alter)
-- MySQL 8.0 | PHP 7.4
-- Urutan eksekusi: jalankan file ini 1x saat instalasi
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 1. ALTER prd_wo: tambah flag VVIP
-- ------------------------------------------------------------
ALTER TABLE `tmprd`.`prd_wo`
    ADD COLUMN `is_vvip` TINYINT UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'Flag VVIP: 1=WO prioritas darurat, penalti keterlambatan x5 di GA'
    AFTER `stat_confirm`;

-- ------------------------------------------------------------
-- 2. ALTER prd_wo_process: tambah kolom subkon
-- ------------------------------------------------------------
ALTER TABLE `tmprd`.`prd_wo_process`
    ADD COLUMN `is_subkon` TINYINT UNSIGNED NOT NULL DEFAULT 0
        COMMENT '1=proses ini disubkontrakkan ke pihak ke-3, tidak butuh slot mesin internal'
    AFTER `is_completed`,
    ADD COLUMN `subkon_vendor_id` BIGINT UNSIGNED NULL DEFAULT NULL
        COMMENT 'FK ke tmmst.m_vendor jika is_subkon=1'
    AFTER `is_subkon`,
    ADD COLUMN `subkon_lead_days` TINYINT UNSIGNED NULL DEFAULT 3
        COMMENT 'Estimasi lead time subkon dalam hari kerja (default 3)'
    AFTER `subkon_vendor_id`;

-- ------------------------------------------------------------
-- 3. TABEL HEADER BATCH GA SIMULASI
--    1 baris = 1 kali run GA untuk 1 skenario
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `tmprd`.`ga_run_batch`;
CREATE TABLE `tmprd`.`ga_run_batch` (
    `ga_batch_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `batch_code`    VARCHAR(50) NOT NULL  COMMENT 'Format: SIM-YYYYMMDD-NNN, unik per run',
    `scenario_id`   VARCHAR(10) NOT NULL  COMMENT 'SCN-1 / SCN-2A / SCN-2B / SCN-3',
    `run_by`        VARCHAR(100) NULL     COMMENT 'Username PPIC yang trigger',
    `run_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `fitness_score` DECIMAL(12,4) NULL    COMMENT 'Skor GA terbaik (makin tinggi makin baik)',
    `ga_generations` SMALLINT UNSIGNED NULL COMMENT 'Generasi GA yang dijalankan',
    `total_wo`      SMALLINT UNSIGNED NULL COMMENT 'Jumlah WO yang dijadwalkan',
    `total_late_wo` SMALLINT UNSIGNED NULL COMMENT 'Jumlah WO yang masih terlambat',
    `status`        ENUM('DRAFT','CONFIRMED','SUPERSEDED') NOT NULL DEFAULT 'DRAFT'
                    COMMENT 'DRAFT=simulasi, CONFIRMED=sudah deploy ke real, SUPERSEDED=diganti run baru',
    `confirmed_by`  VARCHAR(100) NULL,
    `confirmed_at`  TIMESTAMP NULL DEFAULT NULL,
    `notes`         TEXT NULL,
    `create_log`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `update_log`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`ga_batch_id`),
    UNIQUE INDEX `uq_batch_code` (`batch_code`),
    INDEX `idx_scenario_status` (`scenario_id`, `status`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Header batch simulasi GA Scheduler - 1 baris per run per skenario';

-- ------------------------------------------------------------
-- 4. TABEL DETAIL JADWAL SIMULASI GA
--    1 baris = 1 proses 1 WO hasil kalkulasi GA
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `tmprd`.`ga_schedule`;
CREATE TABLE `tmprd`.`ga_schedule` (
    `ga_sch_id`        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ga_batch_id`      BIGINT UNSIGNED NOT NULL  COMMENT 'FK ke ga_run_batch',
    `wo_id`            BIGINT UNSIGNED NOT NULL  COMMENT 'FK ke prd_wo',
    `wopc_id`          BIGINT UNSIGNED NOT NULL  COMMENT 'FK ke prd_wo_process (target UPDATE saat confirm)',
    `wo_no`            VARCHAR(50) NULL           COMMENT 'Denormalized untuk Gantt Chart',
    `duedate`          DATETIME NULL              COMMENT 'Duedate WO, untuk warning di Gantt',
    `is_vvip`          TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Inherit dari prd_wo.is_vvip',
    `process_seq`      TINYINT UNSIGNED NOT NULL,
    `process_id`       BIGINT UNSIGNED NULL,
    `machine_id`       BIGINT UNSIGNED NULL       COMMENT 'NULL jika is_subkon=1',
    `qty_plan`         DECIMAL(15,4) NOT NULL DEFAULT 0,
    `qty_per_hour`     DECIMAL(15,4) NOT NULL DEFAULT 1,
    `duration_min`     INT UNSIGNED NOT NULL DEFAULT 0  COMMENT 'Durasi efektif dalam menit',
    `start_plan`       DATETIME NOT NULL,
    `end_plan`         DATETIME NOT NULL,
    `shift_id`         BIGINT UNSIGNED NULL,
    `is_overtime`      TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=memakai shift lembur',
    `is_sunday`        TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=jatuh di hari Minggu',
    `is_locked`        TINYINT UNSIGNED NOT NULL DEFAULT 0
                       COMMENT '1=dikunci PPIC via tombol Gantt, GA re-run tidak boleh geser',
    `is_subkon`        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `subkon_vendor_id` BIGINT UNSIGNED NULL,
    `batch_group_id`   VARCHAR(50) NULL  COMMENT 'Kode batch virtual untuk Die Cut identik, misal: VBATCH-14-7',
    `create_log`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `update_log`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`ga_sch_id`),
    INDEX `idx_batch`       (`ga_batch_id`),
    INDEX `idx_wo`          (`wo_id`),
    INDEX `idx_wopc`        (`wopc_id`),
    INDEX `idx_machine_time` (`machine_id`, `start_plan`, `end_plan`),
    CONSTRAINT `fk_gasch_batch`
        FOREIGN KEY (`ga_batch_id`) REFERENCES `ga_run_batch` (`ga_batch_id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Detail jadwal simulasi per proses per WO hasil GA';

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- VERIFIKASI: jalankan query ini untuk memastikan berhasil
-- ============================================================
-- SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
-- WHERE TABLE_SCHEMA='tmprd' AND TABLE_NAME='prd_wo'
-- AND COLUMN_NAME='is_vvip';
--
-- SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
-- WHERE TABLE_SCHEMA='tmprd' AND TABLE_NAME IN ('ga_run_batch','ga_schedule');