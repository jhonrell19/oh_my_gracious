-- Oh My Gracious: restore the missing base users table in the Render database.
-- Run this once in Enzonic/phpMyAdmin with the target database set to main.
-- This is additive: it does not drop, truncate, or alter existing tables or rows.
-- IMPORTANT: if old customer/owner accounts existed only in a different database,
-- this creates the required table but does not copy those account records.

USE main;

CREATE TABLE IF NOT EXISTS technicians (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(150) NOT NULL,
  specialization VARCHAR(150) NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NULL,
  phone_number VARCHAR(25) NULL,
  password_hash VARCHAR(255) NULL,
  date_of_birth DATE NULL,
  preferred_technician_id INT NULL,
  nail_preferences TEXT NULL,
  allergy_notes TEXT NULL,
  role ENUM('user','admin','super_admin') NOT NULL DEFAULT 'user',
  account_status ENUM('pending_verification','active','suspended') NOT NULL DEFAULT 'pending_verification',
  email_verified_at DATETIME NULL,
  phone_verified_at DATETIME NULL,
  last_login_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_phone (phone_number),
  KEY idx_users_role_status (role, account_status),
  CONSTRAINT fk_users_preferred_technician
    FOREIGN KEY (preferred_technician_id) REFERENCES technicians(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
