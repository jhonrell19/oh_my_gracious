<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/../backend/db.php';

$expected = (string)(getenv('DB_REPAIR_TOKEN') ?: '');
if ($expected === '') { http_response_code(503); exit('DB_REPAIR_TOKEN is not configured.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = (string)($_POST['token'] ?? '');
    if (!hash_equals($expected, $provided)) { http_response_code(403); exit('Invalid token.'); }
    if (($_POST['confirm'] ?? '') !== 'RUN_SAFE_MIGRATION') { http_response_code(400); exit('Confirmation missing.'); }
    if ((string)$conn->query('SELECT DATABASE() db')->fetch_assoc()['db'] !== 'main') {
        http_response_code(500); exit('Stopped: connected database is not main.');
    }
    try {
        // Restore the two payment-support tables using additive DDL only.
        $conn->query("CREATE TABLE IF NOT EXISTS payment_checkout_requests (
            booking_id INT PRIMARY KEY,
            request_key VARCHAR(80) NOT NULL UNIQUE,
            request_json MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            session_id VARCHAR(120) NULL UNIQUE,
            checkout_url TEXT NULL,
            UNIQUE KEY uq_request_booking (booking_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("CREATE TABLE IF NOT EXISTS payment_webhook_events (
            event_key VARCHAR(190) PRIMARY KEY,
            booking_id INT NOT NULL,
            session_id VARCHAR(120) NOT NULL,
            payment_id VARCHAR(120) NOT NULL UNIQUE,
            amount_centavos BIGINT NOT NULL,
            received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $required = ['users','technicians','services','bookings','booking_items','booking_time_slots','booking_slot_inventory','booking_slots','payments','saved_designs','auth_identities','email_verification_tokens','password_reset_tokens','system_settings','audit_logs','payment_checkout_requests','payment_webhook_events','user_security','security_attempts'];
        $check = $conn->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()");
        $present=[]; while($row=$check->fetch_assoc()) $present[$row['table_name']]=true;
        $missing=array_values(array_diff($required,array_keys($present)));
        if ($missing) throw new RuntimeException('Missing required tables: '.implode(', ',$missing).'. No migration was run.');

        $addColumn = function(string $table,string $column,string $definition) use($conn): void {
            $s=$conn->prepare('SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
            $s->bind_param('ss',$table,$column); $s->execute();
            if ((int)$s->get_result()->fetch_assoc()['n']===0) $conn->query("ALTER TABLE `".$table."` ADD COLUMN `".$column."` ".$definition);
        };
        $addColumn('services','category',"VARCHAR(80) NOT NULL DEFAULT 'General'");
        $addColumn('services','booking_availability',"ENUM('available','unavailable') NOT NULL DEFAULT 'available'");
        $addColumn('services','unavailable_reason',"VARCHAR(255) NULL");
        $addColumn('services','price_max',"DECIMAL(10,2) NULL");
        $addColumn('services','pricing_type',"ENUM('fixed','per_nail','range') NOT NULL DEFAULT 'fixed'");
        $addColumn('bookings','phone_number',"VARCHAR(25) NULL");
        $addColumn('bookings','booking_source',"ENUM('customer','frontdesk','walk_in') NOT NULL DEFAULT 'customer'");
        $addColumn('bookings','total_duration_minutes',"SMALLINT UNSIGNED NOT NULL DEFAULT 0");
        $addColumn('bookings','amount_is_estimate',"TINYINT(1) NOT NULL DEFAULT 0");
        $addColumn('booking_items','quantity',"SMALLINT UNSIGNED NOT NULL DEFAULT 1");
        $addColumn('booking_items','line_total',"DECIMAL(10,2) NOT NULL DEFAULT 0");

        $conn->query("INSERT INTO booking_time_slots(slot_time,period,default_capacity,status,display_order) VALUES
        ('09:00:00','AM',5,'active',1),('10:00:00','AM',5,'active',2),('11:00:00','AM',5,'active',3),
        ('13:00:00','PM',5,'active',4),('14:00:00','PM',5,'active',5),('15:00:00','PM',5,'active',6),
        ('16:00:00','PM',5,'active',7),('17:00:00','PM',5,'active',8),('18:00:00','PM',5,'active',9),('19:00:00','PM',5,'active',10)
        ON DUPLICATE KEY UPDATE period=VALUES(period),display_order=VALUES(display_order)");
        $conn->query("INSERT IGNORE INTO system_settings(setting_key,setting_value) VALUES
        ('salon_name','Oh My Gracious'),('booking_days_ahead','90'),('default_slot_capacity','5'),('currency','PHP')");
        $conn->query(<<<'SQL'
INSERT IGNORE INTO services
(service_name,category,description,price,price_max,pricing_type,duration_minutes,status,booking_availability,display_order)
VALUES
('Ultimate Manicure','Nails','Nail care service from the salon menu.',199.00,NULL,'fixed',0,'active','available',1),
('Ultimate Pedicure','Nails','Foot and nail care service from the salon menu.',249.00,NULL,'fixed',0,'active','available',2),
('Gel Manicure','Nails','Gel manicure service.',599.00,NULL,'fixed',0,'active','available',3),
('Gel Pedicure','Nails','Gel pedicure service.',749.00,NULL,'fixed',0,'active','available',4),
('Soft Gel Manicure','Nails','Soft gel manicure service.',999.00,NULL,'fixed',0,'active','available',5),
('Soft Gel Pedicure','Nails','Soft gel pedicure service.',1249.00,NULL,'fixed',0,'active','available',6),
('Poly Gel Extension','Nails','Poly gel nail extension service.',1499.00,NULL,'fixed',0,'active','available',7),
('Hand Spa','Nails','Hand spa service.',349.00,NULL,'fixed',0,'active','available',8),
('Foot Spa','Nails','Foot spa service.',499.00,NULL,'fixed',0,'active','available',9),
('Paraffin Wax','Nails','Paraffin wax service.',299.00,NULL,'fixed',0,'active','available',10),
('Full Refill','Nails','Full nail refill.',499.00,NULL,'fixed',0,'active','available',11),
('Repair / Refill Per Nail','Nails','Repair or refill priced per nail.',100.00,NULL,'per_nail',0,'active','available',12),
('Gel Removal with Cleaning','Nail Removal','Gel removal with cleaning.',250.00,NULL,'fixed',0,'active','available',13),
('Gel Removal with Cleaning (OMG Work)','Nail Removal','Gel removal with cleaning for OMG work.',120.00,NULL,'fixed',0,'active','available',14),
('Nail Extension Removal with Cleaning','Nail Removal','Nail extension removal with cleaning.',450.00,NULL,'fixed',0,'active','available',15),
('Nail Extension Removal with Cleaning (OMG Work)','Nail Removal','Nail extension removal with cleaning for OMG work.',200.00,NULL,'fixed',0,'active','available',16),
('Full Chrome','Nail Art Add-ons','Nail art add-on priced per nail.',100.00,NULL,'per_nail',0,'active','available',17),
('Any Designs with Chrome','Nail Art Add-ons','Nail art add-on priced per nail.',100.00,NULL,'per_nail',0,'active','available',18),
('French Tip','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',19),
('Cat-eye Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',20),
('Emboss Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',21),
('Ombre Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',22),
('Marble Nail Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',23),
('Blooming Gel Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',24),
('Glitters Design','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',25),
('Hand Drawn Art','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',26),
('3D Design','Nail Art Add-ons','Nail art add-on priced per nail.',50.00,NULL,'per_nail',0,'active','available',27),
('Simple Line','Nail Art Add-ons','Nail art add-on priced per nail.',30.00,NULL,'per_nail',0,'active','available',28),
('Charms','Nail Art Add-ons','Nail art add-on priced per nail.',15.00,NULL,'per_nail',0,'active','available',29),
('Rhinestone','Nail Art Add-ons','Nail art add-on priced per nail.',10.00,NULL,'per_nail',0,'active','available',30),
('Sticker','Nail Art Add-ons','Nail art add-on priced per nail.',15.00,NULL,'per_nail',0,'active','available',31),
('Lash Lift','Lashes','Lash lift service.',400.00,NULL,'fixed',0,'active','available',32),
('Lash Lift with Tint','Lashes','Lash lift with tint.',600.00,NULL,'fixed',0,'active','available',33),
('Lash Extension - Classic','Lashes','Classic eyelash extension style.',599.00,NULL,'fixed',0,'active','available',34),
('Lash Extension - Hybrid','Lashes','Hybrid eyelash extension style.',649.00,NULL,'fixed',0,'active','available',35),
('Lash Extension - Cat-eye','Lashes','Cat-eye eyelash extension style.',649.00,NULL,'fixed',0,'active','available',36),
('Lash Extension - Wispy','Lashes','Wispy eyelash extension style.',649.00,NULL,'fixed',0,'active','available',37),
('Lash Extension - Volume','Lashes','Volume eyelash extension style.',699.00,NULL,'fixed',0,'active','available',38),
('Lash Extension - OMG Signature','Lashes','OMG Signature eyelash extension style.',749.00,NULL,'fixed',0,'active','available',39),
('Lash Refill','Lashes','Price varies based on the required refill.',150.00,299.00,'range',0,'active','available',40),
('Lash Removal','Lashes','Lash removal service.',150.00,NULL,'fixed',0,'active','available',41),
('Brow Laminate','Brows','Brow lamination service.',400.00,NULL,'fixed',0,'active','available',42),
('Brow Laminate with Tint','Brows','Brow lamination with tint.',650.00,NULL,'fixed',0,'active','available',43),
('Threading','Brows','Threading service.',199.00,NULL,'fixed',0,'active','available',44),
('Hair Cut','Hair','Hair cut service.',300.00,NULL,'fixed',0,'active','available',45),
('Shampoo & Blowdry','Hair','Shampoo and blow-dry service.',250.00,NULL,'fixed',0,'active','available',46),
('Roots','Hair','Roots service.',800.00,NULL,'fixed',0,'active','available',47),
('Brazilian','Hair','Brazilian hair service.',1500.00,NULL,'fixed',0,'active','available',48),
('Basic Hair Color','Hair','Basic hair color service.',1000.00,NULL,'fixed',0,'active','available',49),
('Highlights','Hair','Hair highlights service.',1500.00,NULL,'fixed',0,'active','available',50),
('Hair Rebond','Hair','Hair rebond service.',1500.00,NULL,'fixed',0,'active','available',51),
('Streaks','Hair','Hair streaks service.',800.00,NULL,'fixed',0,'active','available',52),
('Korean Perm','Hair','Korean perm service.',3500.00,NULL,'fixed',0,'active','available',53),
('Rebond L''Oréal','Hair','L''Oréal rebond service.',6000.00,NULL,'fixed',0,'active','available',54),
('Fashion Color - Short','Premium Hair Color','Premium fashion color for short hair.',1500.00,NULL,'fixed',0,'active','available',55),
('Fashion Color - Medium','Premium Hair Color','Premium fashion color for medium hair.',2000.00,NULL,'fixed',0,'active','available',56),
('Fashion Color - Long','Premium Hair Color','Premium fashion color for long hair.',2500.00,NULL,'fixed',0,'active','available',57),
('Zero Ammonia - Short','Premium Hair Color','Zero ammonia hair color for short hair.',2000.00,NULL,'fixed',0,'active','available',58),
('Zero Ammonia - Medium','Premium Hair Color','Zero ammonia hair color for medium hair.',2500.00,NULL,'fixed',0,'active','available',59),
('Zero Ammonia - Long','Premium Hair Color','Zero ammonia hair color for long hair.',3000.00,NULL,'fixed',0,'active','available',60),
('Rebonding Color - Short','Premium Hair Color','Rebonding color for short hair.',2000.00,NULL,'fixed',0,'active','available',61),
('Rebonding Color - Medium','Premium Hair Color','Rebonding color for medium hair.',2500.00,NULL,'fixed',0,'active','available',62),
('Rebonding Color - Long','Premium Hair Color','Rebonding color for long hair.',3000.00,NULL,'fixed',0,'active','available',63),
('Balayage - Short','Premium Hair Color','Balayage for short hair.',4000.00,NULL,'fixed',0,'active','available',64),
('Balayage - Medium','Premium Hair Color','Balayage for medium hair.',5000.00,NULL,'fixed',0,'active','available',65),
('Balayage - Long','Premium Hair Color','Balayage for long hair.',6000.00,NULL,'fixed',0,'active','available',66),
('Cysteine - Short','Hair Treatments','Cysteine treatment for short hair.',2500.00,NULL,'fixed',0,'active','available',67),
('Cysteine - Medium','Hair Treatments','Cysteine treatment for medium hair.',3000.00,NULL,'fixed',0,'active','available',68),
('Cysteine - Long','Hair Treatments','Cysteine treatment for long hair.',3500.00,NULL,'fixed',0,'active','available',69),
('Metal DX L''Oréal - Short','Hair Treatments','Metal DX L''Oréal treatment for short hair.',1500.00,NULL,'fixed',0,'active','available',70),
('Metal DX L''Oréal - Medium','Hair Treatments','Metal DX L''Oréal treatment for medium hair.',2000.00,NULL,'fixed',0,'active','available',71),
('Metal DX L''Oréal - Long','Hair Treatments','Metal DX L''Oréal treatment for long hair.',2500.00,NULL,'fixed',0,'active','available',72),
('Absolut Repair Molecular - Short','Hair Treatments','Absolut Repair Molecular for short hair.',2500.00,NULL,'fixed',0,'active','available',73),
('Absolut Repair Molecular - Medium','Hair Treatments','Absolut Repair Molecular for medium hair.',3000.00,NULL,'fixed',0,'active','available',74),
('Absolut Repair Molecular - Long','Hair Treatments','Absolut Repair Molecular for long hair.',3500.00,NULL,'fixed',0,'active','available',75),
('Collagen - Short','Hair Treatments','Collagen treatment for short hair.',2000.00,NULL,'fixed',0,'active','available',76),
('Collagen - Medium','Hair Treatments','Collagen treatment for medium hair.',2500.00,NULL,'fixed',0,'active','available',77),
('Collagen - Long','Hair Treatments','Collagen treatment for long hair.',3000.00,NULL,'fixed',0,'active','available',78),
('Wonder Smooth - Short','Hair Treatments','Wonder Smooth treatment for short hair.',2000.00,NULL,'fixed',0,'active','available',79),
('Wonder Smooth - Medium','Hair Treatments','Wonder Smooth treatment for medium hair.',2500.00,NULL,'fixed',0,'active','available',80),
('Wonder Smooth - Long','Hair Treatments','Wonder Smooth treatment for long hair.',3000.00,NULL,'fixed',0,'active','available',81),
('Power Duo - Cysteine + Collagen','Hair Treatments','Price range shown in the salon menu.',1500.00,2000.00,'range',0,'active','available',82),
('Power Duo - Wonder Smooth','Hair Treatments','Price range shown in the salon menu.',1500.00,2000.00,'range',0,'active','available',83),
('Aquatic Head Spa','Head Spa','Head massage, bed massage, and hair spa.',999.00,NULL,'fixed',0,'active','available',84),
('Korean Head Spa - Short','Head Spa','Korean Head Spa for short hair.',3500.00,NULL,'fixed',0,'active','available',85),
('Korean Head Spa - Medium','Head Spa','Korean Head Spa for medium hair.',4000.00,NULL,'fixed',0,'active','available',86),
('Korean Head Spa - Long','Head Spa','Korean Head Spa for long hair.',4500.00,NULL,'fixed',0,'active','available',87),
('Korean Head Spa + Scalp Treatment','Head Spa','Price range shown on the salon affordable price list.',3700.00,4500.00,'range',0,'active','available',88);
SQL
        );
        $count=(int)$conn->query("SELECT COUNT(*) n FROM services WHERE status='active'")->fetch_assoc()['n'];
        $slots=(int)$conn->query("SELECT COUNT(*) n FROM booking_time_slots WHERE status='active'")->fetch_assoc()['n'];
        echo '<h2>Safe migration completed</h2><p>Active services: '.htmlspecialchars((string)$count).'</p><p>Active booking time slots: '.htmlspecialchars((string)$slots).'</p><p>No existing users, bookings, payments, or history were deleted or overwritten.</p>';
        exit;
    } catch(Throwable $e) {
        error_log('Safe Render migration failed: '.$e->getMessage());
        http_response_code(500);
        echo 'Migration stopped. Check Render logs for: Safe Render migration failed.';
        exit;
    }
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Safe Render migration</title>
<body style="font-family:Arial;max-width:620px;margin:40px auto;padding:20px">
<h2>Oh My Gracious — safe database migration</h2>
<p>This adds missing schema columns, the salon service catalog, and booking time slots to the existing <code>main</code> database.</p>
<p>It does not delete or update existing users, bookings, payments, or history. Existing services with matching names are preserved.</p>
<form method="post">
<label>DB repair token<br><input type="password" name="token" required style="width:100%;padding:10px"></label>
<input type="hidden" name="confirm" value="RUN_SAFE_MIGRATION">
<p><button type="submit" style="padding:12px 18px">Run safe migration</button></p>
</form></body></html>
