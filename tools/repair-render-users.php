<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

$repairToken = (string)env('DB_REPAIR_TOKEN', '');
$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['repair_token'] ?? '');

    if (strlen($repairToken) < 32 || !hash_equals($repairToken, $submittedToken)) {
        http_response_code(403);
        $message = 'Access denied. Check the repair token configured in Render.';
    } else {
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS technicians (
                id INT AUTO_INCREMENT PRIMARY KEY,
                full_name VARCHAR(150) NOT NULL,
                specialization VARCHAR(150) NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS users (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS audit_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                actor_user_id INT NULL,
                action VARCHAR(120) NOT NULL,
                entity_type VARCHAR(80) NULL,
                entity_id INT NULL,
                details TEXT NULL,
                ip_address VARCHAR(64) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_audit_created (created_at),
                KEY idx_audit_actor (actor_user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS user_security (
                user_id INT PRIMARY KEY,
                session_version INT NOT NULL DEFAULT 1,
                totp_secret TEXT NULL,
                last_totp_step BIGINT NOT NULL DEFAULT -1,
                recovery_hashes TEXT NULL,
                CONSTRAINT fk_user_security_user
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS security_attempts (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                bucket VARCHAR(64) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY security_bucket_time (bucket, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $conn->query("CREATE TABLE IF NOT EXISTS services (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  service_name VARCHAR(120) NOT NULL,\n  category VARCHAR(80) NOT NULL DEFAULT 'General',\n  description VARCHAR(500) NULL,\n  price DECIMAL(10,2) NOT NULL,\n  price_max DECIMAL(10,2) NULL,\n  pricing_type ENUM('fixed','per_nail','range') NOT NULL DEFAULT 'fixed',\n  duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  status ENUM('active','inactive') NOT NULL DEFAULT 'active',\n  booking_availability ENUM('available','unavailable') NOT NULL DEFAULT 'available',\n  unavailable_reason VARCHAR(255) NULL,\n  display_order INT NOT NULL DEFAULT 0,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  UNIQUE KEY uq_service_name (service_name),\n  KEY idx_services_booking (status, booking_availability, category)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS saved_designs (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  user_id INT NOT NULL,\n  design_name VARCHAR(120) NOT NULL DEFAULT 'Saved AR Design',\n  nail_color VARCHAR(20) NOT NULL,\n  nail_shape VARCHAR(40) NOT NULL,\n  nail_finish VARCHAR(40) NOT NULL,\n  nail_size DECIMAL(5,2) NOT NULL DEFAULT 1.00,\n  vertical_offset INT NOT NULL DEFAULT 0,\n  depth_value INT NOT NULL DEFAULT 0,\n  preview_path VARCHAR(255) NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  CONSTRAINT fk_saved_design_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,\n  KEY idx_saved_design_user (user_id, created_at)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS bookings (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  user_id INT NULL,\n  full_name VARCHAR(150) NOT NULL,\n  email VARCHAR(190) NULL,\n  phone_number VARCHAR(25) NULL,\n  service_type VARCHAR(500) NOT NULL DEFAULT '',\n  booking_date DATE NOT NULL,\n  booking_time TIME NOT NULL,\n  total_duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  amount DECIMAL(10,2) NOT NULL DEFAULT 0,\n  amount_is_estimate TINYINT(1) NOT NULL DEFAULT 0,\n  payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash',\n  payment_status VARCHAR(40) NOT NULL DEFAULT 'To Pay',\n  payment_reference VARCHAR(120) NULL,\n  notes TEXT NULL,\n  selected_design_id INT NULL,\n  status VARCHAR(30) NOT NULL DEFAULT 'Pending',\n  booking_source ENUM('customer','frontdesk','walk_in') NOT NULL DEFAULT 'customer',\n  approved_by INT NULL,\n  checked_in_by INT NULL,\n  completed_by INT NULL,\n  check_in_at DATETIME NULL,\n  completed_at DATETIME NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  CONSTRAINT fk_booking_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,\n  CONSTRAINT fk_booking_design FOREIGN KEY (selected_design_id) REFERENCES saved_designs(id) ON DELETE SET NULL,\n  CONSTRAINT fk_booking_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,\n  CONSTRAINT fk_booking_checked_in_by FOREIGN KEY (checked_in_by) REFERENCES users(id) ON DELETE SET NULL,\n  CONSTRAINT fk_booking_completed_by FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE SET NULL,\n  KEY idx_booking_date_time (booking_date, booking_time),\n  KEY idx_booking_user (user_id, created_at),\n  KEY idx_booking_status (status, booking_date)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS booking_items (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  booking_id INT NOT NULL,\n  service_id INT NULL,\n  service_name VARCHAR(120) NOT NULL,\n  unit_price DECIMAL(10,2) NOT NULL,\n  quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,\n  line_total DECIMAL(10,2) NOT NULL DEFAULT 0,\n  duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  CONSTRAINT fk_booking_item_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,\n  CONSTRAINT fk_booking_item_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE SET NULL,\n  KEY idx_booking_items_booking (booking_id)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS booking_time_slots (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  slot_time TIME NOT NULL,\n  period ENUM('AM','PM') NOT NULL,\n  default_capacity SMALLINT UNSIGNED NOT NULL DEFAULT 5,\n  status ENUM('active','inactive') NOT NULL DEFAULT 'active',\n  display_order INT NOT NULL DEFAULT 0,\n  UNIQUE KEY uq_time_slot (slot_time)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS booking_slot_inventory (\n  slot_date DATE NOT NULL,\n  slot_time TIME NOT NULL,\n  capacity SMALLINT UNSIGNED NOT NULL DEFAULT 5,\n  status ENUM('open','closed') NOT NULL DEFAULT 'open',\n  reason VARCHAR(255) NULL,\n  reserved_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  updated_by INT NULL,\n  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  PRIMARY KEY (slot_date, slot_time),\n  CONSTRAINT fk_slot_inventory_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS booking_slots (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  booking_id INT NOT NULL,\n  slot_date DATE NOT NULL,\n  slot_time TIME NOT NULL,\n  CONSTRAINT fk_booking_slot_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,\n  UNIQUE KEY uq_booking_slot_claim (booking_id, slot_date, slot_time),\n  KEY idx_booking_slot_date_time (slot_date, slot_time),\n  KEY idx_booking_slot_booking (booking_id)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS payments (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  booking_id INT NOT NULL,\n  method VARCHAR(30) NOT NULL DEFAULT 'Cash',\n  status VARCHAR(40) NOT NULL DEFAULT 'To Pay',\n  amount DECIMAL(10,2) NOT NULL,\n  reference_number VARCHAR(120) NULL,\n  gateway VARCHAR(30) NOT NULL DEFAULT 'manual',\n  paid_at DATETIME NULL,\n  verified_by INT NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  CONSTRAINT fk_payment_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,\n  CONSTRAINT fk_payment_verified_by FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL,\n  UNIQUE KEY uq_payment_booking (booking_id),\n  KEY idx_payment_status (status, created_at)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS auth_identities (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  user_id INT NOT NULL,\n  provider ENUM('password','google') NOT NULL,\n  provider_user_id VARCHAR(255) NOT NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  CONSTRAINT fk_auth_identity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,\n  UNIQUE KEY uq_provider_identity (provider, provider_user_id),\n  UNIQUE KEY uq_user_provider (user_id, provider),\n  KEY idx_auth_identity_user (user_id)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS email_verification_tokens (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  user_id INT NOT NULL,\n  token_hash CHAR(64) NOT NULL,\n  expires_at DATETIME NOT NULL,\n  used_at DATETIME NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  CONSTRAINT fk_email_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,\n  UNIQUE KEY uq_email_token_hash (token_hash),\n  KEY idx_email_token_user (user_id, expires_at)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS password_reset_tokens (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  user_id INT NOT NULL,\n  token_hash CHAR(64) NOT NULL,\n  expires_at DATETIME NOT NULL,\n  used_at DATETIME NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  CONSTRAINT fk_reset_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,\n  UNIQUE KEY uq_reset_token_hash (token_hash),\n  KEY idx_reset_token_user (user_id, expires_at)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS system_settings (\n  setting_key VARCHAR(100) PRIMARY KEY,\n  setting_value TEXT NOT NULL,\n  updated_by INT NULL,\n  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  CONSTRAINT fk_setting_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS login_attempts (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  identifier_hash CHAR(64) NOT NULL,\n  ip_address VARCHAR(64) NOT NULL,\n  was_successful TINYINT(1) NOT NULL DEFAULT 0,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  KEY idx_login_attempt (identifier_hash, ip_address, created_at)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $conn->query("CREATE TABLE IF NOT EXISTS payment_checkout_requests (\n  booking_id INT PRIMARY KEY,\n  request_key VARCHAR(80) NOT NULL UNIQUE,\n  request_json MEDIUMTEXT NOT NULL,\n  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  session_id VARCHAR(120) NULL UNIQUE,\n  checkout_url TEXT NULL,\n  UNIQUE KEY uq_request_booking (booking_id)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            $conn->query("CREATE TABLE IF NOT EXISTS payment_webhook_events (\n  event_key VARCHAR(190) PRIMARY KEY,\n  booking_id INT NOT NULL,\n  session_id VARCHAR(120) NOT NULL,\n  payment_id VARCHAR(120) NOT NULL UNIQUE,\n  amount_centavos BIGINT NOT NULL,\n  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            // Restore only missing default services; existing service rows are left unchanged.
            $conn->query("INSERT IGNORE INTO services\n(service_name,category,description,price,price_max,pricing_type,duration_minutes,status,booking_availability,display_order)\nVALUES\n('Ultimate Manicure','Nails','Nail care service from the salon menu.',199.00,NULL,'fixed',0,'active','available',1),\n('Ultimate Pedicure','Nails','Foot and nail care service from the salon menu.',249.00,NULL,'fixed',0,'active','available',2),\n('Gel Manicure','Nails','Gel manicure service.',599.00,NULL,'fixed',0,'active','available',3),\n('Gel Pedicure','Nails','Gel pedicure service.',749.00,NULL,'fixed',0,'active','available',4),\n('Soft Gel Manicure','Nails','Soft gel manicure service.',999.00,NULL,'fixed',0,'active','available',5),\n('Soft Gel Pedicure','Nails','Soft gel pedicure service.',1249.00,NULL,'fixed',0,'active','available',6),\n('Poly Gel Extension','Nails','Poly gel nail extension service.',1499.00,NULL,'fixed',0,'active','available',7),\n('Hand Spa','Nails','Hand spa service.',349.00,NULL,'fixed',0,'active','available',8),\n('Foot Spa','Nails','Foot spa service.',499.00,NULL,'fixed',0,'active','available',9),\n('Paraffin Wax','Nails','Paraffin wax service.',299.00,NULL,'fixed',0,'active','available',10),\n('Full Refill','Nails','Full nail refill.',499.00,NULL,'fixed',0,'active','available',11),\n('Repair / Refill Per Nail','Nails','Repair or refill priced per nail.',100.00,NULL,'per_nail',0,'active','available',12),\n('Gel Removal with Cleaning','Nail Removal','Gel removal with cleaning.',250.00,NULL,'fixed',0,'active','available',13),\n('Gel Removal with Cleaning (OMG Work)','Nail Removal','Gel removal with cleaning for OMG work.',120.00,NULL,'fixed',0,'active','available',14),\n('Nail Extension Removal with Cleaning','Nail Removal','Nail extension removal with cleaning.',450.00,NULL,'fixed',0,'active','available',15),\n('Nail Extension Removal with Cleaning (OMG Work)','Nail Removal','Nail extension removal with cleaning for OMG work.',200.00,NULL,'fixed',0,'active','available',16),\n('Full Chrome','Nail Art Add-ons','Nail art add-on priced per nail.',100.00,NULL,'per_nail',0,'active','available',17),\n('Any Designs with Chrome','Nail Art Add-ons','Nail art add-on priced per nail.',100.00,NULL,'per_nail',0,'active','available',18),\n('French Tip','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',19),\n('Cat-eye Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',20),\n('Emboss Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',21),\n('Ombre Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',22),\n('Marble Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',23),\n('Blooming Gel Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',24),\n('Glitters Design','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',25),\n('Hand Drawn Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',26),\n('3D Design','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',27),\n('Simple Line','Nail Art Add-ons','Nail art add-on priced per nail.',30.00,NULL,'per_nail',0,'active','available',28),\n('Charms','Nail Art Add-ons','Nail art add-on priced per nail.',15.00,NULL,'per_nail',0,'active','available',29),\n('Rhinestone','Nail Art Add-ons','Nail art add-on priced per nail.',10.00,NULL,'per_nail',0,'active','available',30),\n('Sticker','Nail Art Add-ons','Nail art add-on priced per nail.',15.00,NULL,'per_nail',0,'active','available',31),\n('Lash Lift','Lashes','Lash lift service.',400.00,NULL,'fixed',0,'active','available',32),\n('Lash Lift with Tint','Lashes','Lash lift with tint.',600.00,NULL,'fixed',0,'active','available',33),\n('Lash Extension - Classic','Lashes','Classic eyelash extension style.',599.00,NULL,'fixed',0,'active','available',34),\n('Lash Extension - Hybrid','Lashes','Hybrid eyelash extension style.',649.00,NULL,'fixed',0,'active','available',35),\n('Lash Extension - Cat-eye','Lashes','Cat-eye eyelash extension style.',649.00,NULL,'fixed',0,'active','available',36),\n('Lash Extension - Wispy','Lashes','Wispy eyelash extension style.',649.00,NULL,'fixed',0,'active','available',37),\n('Lash Extension - Volume','Lashes','Volume eyelash extension style.',699.00,NULL,'fixed',0,'active','available',38),\n('Lash Extension - OMG Signature','Lashes','OMG Signature eyelash extension style.',749.00,NULL,'fixed',0,'active','available',39),\n('Lash Refill','Lashes','Price varies based on the required refill.',150.00,299.00,'range',0,'active','available',40),\n('Lash Removal','Lashes','Lash removal service.',150.00,NULL,'fixed',0,'active','available',41),\n('Brow Laminate','Brows','Brow lamination service.',400.00,NULL,'fixed',0,'active','available',42),\n('Brow Laminate with Tint','Brows','Brow lamination with tint.',650.00,NULL,'fixed',0,'active','available',43),\n('Threading','Brows','Threading service.',199.00,NULL,'fixed',0,'active','available',44),\n('Hair Cut','Hair','Hair cut service.',300.00,NULL,'fixed',0,'active','available',45),\n('Shampoo & Blowdry','Hair','Shampoo and blow-dry service.',250.00,NULL,'fixed',0,'active','available',46),\n('Roots','Hair','Roots service.',800.00,NULL,'fixed',0,'active','available',47),\n('Brazilian','Hair','Brazilian hair service.',1500.00,NULL,'fixed',0,'active','available',48),\n('Basic Hair Color','Hair','Basic hair color service.',1000.00,NULL,'fixed',0,'active','available',49),\n('Highlights','Hair','Hair highlights service.',1500.00,NULL,'fixed',0,'active','available',50),\n('Hair Rebond','Hair','Hair rebond service.',1500.00,NULL,'fixed',0,'active','available',51),\n('Streaks','Hair','Hair streaks service.',800.00,NULL,'fixed',0,'active','available',52),\n('Korean Perm','Hair','Korean perm service.',3500.00,NULL,'fixed',0,'active','available',53),\n('Rebond L''Oréal','Hair','L''Oréal rebond service.',6000.00,NULL,'fixed',0,'active','available',54),\n('Fashion Color - Short','Premium Hair Color','Premium fashion color for short hair.',1500.00,NULL,'fixed',0,'active','available',55),\n('Fashion Color - Medium','Premium Hair Color','Premium fashion color for medium hair.',2000.00,NULL,'fixed',0,'active','available',56),\n('Fashion Color - Long','Premium Hair Color','Premium fashion color for long hair.',2500.00,NULL,'fixed',0,'active','available',57),\n('Zero Ammonia - Short','Premium Hair Color','Zero ammonia hair color for short hair.',2000.00,NULL,'fixed',0,'active','available',58),\n('Zero Ammonia - Medium','Premium Hair Color','Zero ammonia hair color for medium hair.',2500.00,NULL,'fixed',0,'active','available',59),\n('Zero Ammonia - Long','Premium Hair Color','Zero ammonia hair color for long hair.',3000.00,NULL,'fixed',0,'active','available',60),\n('Rebonding Color - Short','Premium Hair Color','Rebonding color for short hair.',2000.00,NULL,'fixed',0,'active','available',61),\n('Rebonding Color - Medium','Premium Hair Color','Rebonding color for medium hair.',2500.00,NULL,'fixed',0,'active','available',62),\n('Rebonding Color - Long','Premium Hair Color','Rebonding color for long hair.',3000.00,NULL,'fixed',0,'active','available',63),\n('Balayage - Short','Premium Hair Color','Balayage for short hair.',4000.00,NULL,'fixed',0,'active','available',64),\n('Balayage - Medium','Premium Hair Color','Balayage for medium hair.',5000.00,NULL,'fixed',0,'active','available',65),\n('Balayage - Long','Premium Hair Color','Balayage for long hair.',6000.00,NULL,'fixed',0,'active','available',66),\n('Cysteine - Short','Hair Treatments','Cysteine treatment for short hair.',2500.00,NULL,'fixed',0,'active','available',67),\n('Cysteine - Medium','Hair Treatments','Cysteine treatment for medium hair.',3000.00,NULL,'fixed',0,'active','available',68),\n('Cysteine - Long','Hair Treatments','Cysteine treatment for long hair.',3500.00,NULL,'fixed',0,'active','available',69),\n('Metal DX L''Oréal - Short','Hair Treatments','Metal DX L''Oréal treatment for short hair.',1500.00,NULL,'fixed',0,'active','available',70),\n('Metal DX L''Oréal - Medium','Hair Treatments','Metal DX L''Oréal treatment for medium hair.',2000.00,NULL,'fixed',0,'active','available',71),\n('Metal DX L''Oréal - Long','Hair Treatments','Metal DX L''Oréal treatment for long hair.',2500.00,NULL,'fixed',0,'active','available',72),\n('Absolut Repair Molecular - Short','Hair Treatments','Absolut Repair Molecular for short hair.',2500.00,NULL,'fixed',0,'active','available',73),\n('Absolut Repair Molecular - Medium','Hair Treatments','Absolut Repair Molecular for medium hair.',3000.00,NULL,'fixed',0,'active','available',74),\n('Absolut Repair Molecular - Long','Hair Treatments','Absolut Repair Molecular for long hair.',3500.00,NULL,'fixed',0,'active','available',75),\n('Collagen - Short','Hair Treatments','Collagen treatment for short hair.',2000.00,NULL,'fixed',0,'active','available',76),\n('Collagen - Medium','Hair Treatments','Collagen treatment for medium hair.',2500.00,NULL,'fixed',0,'active','available',77),\n('Collagen - Long','Hair Treatments','Collagen treatment for long hair.',3000.00,NULL,'fixed',0,'active','available',78),\n('Wonder Smooth - Short','Hair Treatments','Wonder Smooth treatment for short hair.',2000.00,NULL,'fixed',0,'active','available',79),\n('Wonder Smooth - Medium','Hair Treatments','Wonder Smooth treatment for medium hair.',2500.00,NULL,'fixed',0,'active','available',80),\n('Wonder Smooth - Long','Hair Treatments','Wonder Smooth treatment for long hair.',3000.00,NULL,'fixed',0,'active','available',81),\n('Power Duo - Cysteine + Collagen','Hair Treatments','Price range shown in the salon menu.',1500.00,2000.00,'range',0,'active','available',82),\n('Power Duo - Wonder Smooth','Hair Treatments','Price range shown in the salon menu.',1500.00,2000.00,'range',0,'active','available',83),\n('Aquatic Head Spa','Head Spa','Head massage, bed massage, and hair spa.',999.00,NULL,'fixed',0,'active','available',84),\n('Korean Head Spa - Short','Head Spa','Korean Head Spa for short hair.',3500.00,NULL,'fixed',0,'active','available',85),\n('Korean Head Spa - Medium','Head Spa','Korean Head Spa for medium hair.',4000.00,NULL,'fixed',0,'active','available',86),\n('Korean Head Spa - Long','Head Spa','Korean Head Spa for long hair.',4500.00,NULL,'fixed',0,'active','available',87),\n('Korean Head Spa + Scalp Treatment','Head Spa','Price range shown on the salon affordable price list.',3700.00,4500.00,'range',0,'active','available',88);");

            $requiredTables = ['users','technicians','audit_logs','user_security','security_attempts','services','saved_designs','bookings','booking_items','booking_time_slots','booking_slot_inventory','booking_slots','payments','auth_identities','email_verification_tokens','password_reset_tokens','system_settings','login_attempts','payment_checkout_requests','payment_webhook_events'];
            $tableList = "'" . implode("','", $requiredTables) . "'";
            $check = $conn->query("SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (" . $tableList . ")");
            $count = (int)$check->fetch_assoc()['total'];
            if ($count !== count($requiredTables)) {
                throw new RuntimeException('The required tables could not be verified.');
            }

            $success = true;
            $message = 'Repair completed. Required tables are present. Missing default services were added; existing service records were left unchanged.';
        } catch (Throwable $e) {
            error_log('Render users-table repair failed: ' . $e->getMessage());
            http_response_code(500);
            $message = 'Repair failed. Check the Render logs for the database error.';
        }
    }
} elseif (strlen($repairToken) < 32) {
    http_response_code(503);
    $message = 'Repair is locked. Configure DB_REPAIR_TOKEN in Render before using this page.';
} else {
    $message = 'Enter the one-time repair token configured in Render. This repair creates missing tables and restores only missing default services.';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Database Repair</title>
</head>
<body>
<main>
<h1>Database Repair</h1>
<p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php if (!$success && $_SERVER['REQUEST_METHOD'] !== 'POST' && strlen($repairToken) >= 32): ?>
<form method="post">
<label for="repair_token">One-time repair token</label>
<input id="repair_token" name="repair_token" type="password" minlength="32" required autocomplete="off">
<button type="submit">Run safe repair</button>
</form>
<?php endif; ?>
</main>
</body>
</html>
