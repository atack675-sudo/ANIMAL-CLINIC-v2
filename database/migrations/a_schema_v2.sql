-- Animal Clinic Management System v2 schema
-- Target: MariaDB 10.4.32
-- Run only against the new animal_clinic_v2 database, never the live database.
-- Rollback note: this build script does not drop anything. To discard a test build,
-- first take a backup, then remove the v2 database only after explicit confirmation.

CREATE DATABASE IF NOT EXISTS animal_clinic_v2
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE animal_clinic_v2;
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pet_owners (
  owner_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(254) DEFAULT NULL,
  phone VARCHAR(20) DEFAULT NULL,
  address VARCHAR(150) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (owner_id),
  UNIQUE KEY uq_pet_owners_email (email),
  CONSTRAINT ck_pet_owners_name CHECK (TRIM(full_name) <> '')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  role VARCHAR(20) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  owner_id INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME DEFAULT NULL,
  archived_by_user_id INT UNSIGNED DEFAULT NULL,
  restored_at DATETIME DEFAULT NULL,
  restored_by_user_id INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_owner (owner_id),
  KEY idx_users_role_status (role, status),
  KEY idx_users_archived (archived_at, restored_at),
  KEY idx_users_archived_by (archived_by_user_id),
  KEY idx_users_restored_by (restored_by_user_id),
  CONSTRAINT ck_users_name CHECK (TRIM(full_name) <> ''),
  CONSTRAINT ck_users_must_change CHECK (must_change_password IN (0, 1)),
  CONSTRAINT ck_users_role CHECK (
    (role = 'admin' AND owner_id IS NULL)
    OR (role = 'client' AND owner_id IS NOT NULL)
    OR (role IN ('staff', 'vet') AND owner_id IS NULL)
  ),
  CONSTRAINT ck_users_status CHECK (status IN ('active', 'inactive')),
  CONSTRAINT fk_users_owner FOREIGN KEY (owner_id)
    REFERENCES pet_owners (owner_id),
  CONSTRAINT fk_users_archived_by FOREIGN KEY (archived_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_users_restored_by FOREIGN KEY (restored_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff (
  staff_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  position VARCHAR(50) NOT NULL DEFAULT 'Clinic Staff',
  contact_number VARCHAR(20) DEFAULT NULL,
  can_manage_vet_schedules TINYINT(1) NOT NULL DEFAULT 0,
  can_manage_groomer_schedules TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (staff_id),
  UNIQUE KEY uq_staff_user (user_id),
  CONSTRAINT fk_staff_user FOREIGN KEY (user_id)
    REFERENCES users (user_id),
  CONSTRAINT ck_staff_manage_vet CHECK (can_manage_vet_schedules IN (0, 1)),
  CONSTRAINT ck_staff_manage_groomer CHECK (can_manage_groomer_schedules IN (0, 1))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS veterinarians (
  vet_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED DEFAULT NULL,
  license_number VARCHAR(20) NOT NULL,
  contact_number VARCHAR(20) DEFAULT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  max_appointments_per_day SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (vet_id),
  UNIQUE KEY uq_veterinarians_user (user_id),
  UNIQUE KEY uq_veterinarians_license (license_number),
  CONSTRAINT fk_veterinarians_user FOREIGN KEY (user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT ck_veterinarians_available CHECK (is_available IN (0, 1)),
  CONSTRAINT ck_veterinarians_capacity CHECK (max_appointments_per_day > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS groomers (
  groomer_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  staff_id INT UNSIGNED NOT NULL,
  contact_number VARCHAR(20) DEFAULT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (groomer_id),
  UNIQUE KEY uq_groomers_staff (staff_id),
  CONSTRAINT ck_groomers_available CHECK (is_available IN (0, 1)),
  CONSTRAINT fk_groomers_staff FOREIGN KEY (staff_id)
    REFERENCES staff (staff_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS species (
  species_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  species_name VARCHAR(50) NOT NULL,
  PRIMARY KEY (species_id),
  UNIQUE KEY uq_species_name (species_name),
  CONSTRAINT ck_species_name CHECK (TRIM(species_name) <> '')
) ENGINE=InnoDB;

INSERT IGNORE INTO species (species_name) VALUES
  ('Cat'), ('Dog'), ('Other');

CREATE TABLE IF NOT EXISTS service_categories (
  category_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_name VARCHAR(100) NOT NULL,
  PRIMARY KEY (category_id),
  UNIQUE KEY uq_service_categories_name (category_name),
  CONSTRAINT ck_service_categories_name CHECK (TRIM(category_name) <> '')
) ENGINE=InnoDB;

INSERT IGNORE INTO service_categories (category_name) VALUES
  ('Preventive & Routine Care'),
  ('Vaccinations & Immunization'),
  ('Diagnostics & Laboratory Services'),
  ('Grooming & Hygiene'),
  ('Surgery & Minor Procedures'),
  ('Other');

CREATE TABLE IF NOT EXISTS services (
  service_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  service_name VARCHAR(100) NOT NULL,
  category_id SMALLINT UNSIGNED NOT NULL,
  base_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  description VARCHAR(255) DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (service_id),
  UNIQUE KEY uq_services_name (service_name),
  KEY idx_services_category (category_id),
  CONSTRAINT ck_services_price CHECK (base_price >= 0),
  CONSTRAINT ck_services_duration CHECK (duration_minutes > 0),
  CONSTRAINT ck_services_active CHECK (is_active IN (0, 1)),
  CONSTRAINT fk_services_category FOREIGN KEY (category_id)
    REFERENCES service_categories (category_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pets (
  pet_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_id INT UNSIGNED NOT NULL,
  pet_name VARCHAR(50) NOT NULL,
  species_id SMALLINT UNSIGNED NOT NULL,
  breed VARCHAR(50) DEFAULT NULL,
  birth_date DATE DEFAULT NULL,
  gender VARCHAR(10) DEFAULT NULL,
  photo_data MEDIUMBLOB DEFAULT NULL,
  photo_mime VARCHAR(30) DEFAULT NULL,
  photo_updated_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME DEFAULT NULL,
  archived_by_user_id INT UNSIGNED DEFAULT NULL,
  restored_at DATETIME DEFAULT NULL,
  restored_by_user_id INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (pet_id),
  KEY idx_pets_owner_name (owner_id, pet_name),
  KEY idx_pets_species (species_id),
  KEY idx_pets_archived (archived_at, restored_at),
  KEY idx_pets_archived_by (archived_by_user_id),
  KEY idx_pets_restored_by (restored_by_user_id),
  CONSTRAINT ck_pets_name CHECK (TRIM(pet_name) <> ''),
  CONSTRAINT ck_pets_gender CHECK (gender IS NULL OR gender IN ('Male', 'Female')),
  CONSTRAINT fk_pets_owner FOREIGN KEY (owner_id)
    REFERENCES pet_owners (owner_id),
  CONSTRAINT fk_pets_species FOREIGN KEY (species_id)
    REFERENCES species (species_id),
  CONSTRAINT fk_pets_archived_by FOREIGN KEY (archived_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_pets_restored_by FOREIGN KEY (restored_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointments (
  appointment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  pet_id INT UNSIGNED NOT NULL,
  vet_id INT UNSIGNED DEFAULT NULL,
  staff_id INT UNSIGNED DEFAULT NULL,
  appointment_date DATETIME NOT NULL,
  duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  status VARCHAR(30) NOT NULL DEFAULT 'Pending',
  client_notes VARCHAR(255) DEFAULT NULL,
  payment_timing_preference VARCHAR(24) DEFAULT NULL,
  preferred_payment_method VARCHAR(30) DEFAULT NULL,
  cancellation_reason VARCHAR(255) DEFAULT NULL,
  rejection_reason VARCHAR(255) DEFAULT NULL,
  approved_at DATETIME DEFAULT NULL,
  pickup_ready_at DATETIME DEFAULT NULL,
  picked_up_at DATETIME DEFAULT NULL,
  walk_in TINYINT(1) NOT NULL DEFAULT 0,
  is_reschedule_request TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME DEFAULT NULL,
  archived_by_user_id INT UNSIGNED DEFAULT NULL,
  restored_at DATETIME DEFAULT NULL,
  restored_by_user_id INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (appointment_id),
  KEY idx_appointments_vet_date (vet_id, appointment_date),
  KEY idx_appointments_pet_date (pet_id, appointment_date),
  KEY idx_appointments_status_date (status, appointment_date),
  KEY idx_appointments_staff (staff_id),
  KEY idx_appointments_archived (archived_at, restored_at),
  KEY idx_appointments_archived_by (archived_by_user_id),
  KEY idx_appointments_restored_by (restored_by_user_id),
  CONSTRAINT ck_appointments_duration CHECK (duration_minutes > 0),
  CONSTRAINT ck_appointments_status CHECK (
    status IN ('Pending', 'Scheduled', 'Waiting', 'Check-in',
               'In Consultation', 'Complete', 'Cancelled', 'Rejected')
  ),
  CONSTRAINT ck_appointments_payment_timing CHECK (
    payment_timing_preference IS NULL
    OR payment_timing_preference IN ('At clinic', 'Advance request')
  ),
  CONSTRAINT ck_appointments_preferred_payment CHECK (
    preferred_payment_method IS NULL
    OR preferred_payment_method IN
      ('Cash', 'Card', 'GCash', 'Maya', 'MariBank', 'Bank Transfer', 'Other / ask clinic')
  ),
  CONSTRAINT ck_appointments_walk_in CHECK (walk_in IN (0, 1)),
  CONSTRAINT ck_appointments_reschedule CHECK (is_reschedule_request IN (0, 1)),
  CONSTRAINT fk_appointments_pet FOREIGN KEY (pet_id)
    REFERENCES pets (pet_id),
  CONSTRAINT fk_appointments_vet FOREIGN KEY (vet_id)
    REFERENCES veterinarians (vet_id) ON DELETE SET NULL,
  CONSTRAINT fk_appointments_staff FOREIGN KEY (staff_id)
    REFERENCES staff (staff_id) ON DELETE SET NULL,
  CONSTRAINT fk_appointments_archived_by FOREIGN KEY (archived_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_appointments_restored_by FOREIGN KEY (restored_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointment_services (
  appointment_service_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  service_id INT UNSIGNED NOT NULL,
  groomer_id INT UNSIGNED DEFAULT NULL,
  charged_price DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (appointment_service_id),
  UNIQUE KEY uq_appointment_services_pair (appointment_id, service_id),
  KEY idx_appointment_services_service (service_id),
  KEY idx_appointment_services_groomer (groomer_id),
  CONSTRAINT ck_appointment_services_price CHECK (charged_price >= 0),
  CONSTRAINT fk_appointment_services_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE CASCADE,
  CONSTRAINT fk_appointment_services_service FOREIGN KEY (service_id)
    REFERENCES services (service_id),
  CONSTRAINT fk_appointment_services_groomer FOREIGN KEY (groomer_id)
    REFERENCES groomers (groomer_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vet_services (
  vet_id INT UNSIGNED NOT NULL,
  service_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (vet_id, service_id),
  KEY idx_vet_services_service (service_id),
  CONSTRAINT fk_vet_services_vet FOREIGN KEY (vet_id)
    REFERENCES veterinarians (vet_id) ON DELETE CASCADE,
  CONSTRAINT fk_vet_services_service FOREIGN KEY (service_id)
    REFERENCES services (service_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Keeps every source vet/service pair for audit without treating it as an
-- approved v2 qualification. Only vet_services is used for active assignments.
CREATE TABLE IF NOT EXISTS legacy_vet_service_assignments (
  legacy_vet_id INT UNSIGNED NOT NULL,
  legacy_service_id INT UNSIGNED NOT NULL,
  captured_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  disposition VARCHAR(100) NOT NULL DEFAULT 'Preserved from source; not an active qualification',
  PRIMARY KEY (legacy_vet_id, legacy_service_id),
  KEY idx_legacy_vet_service_service (legacy_service_id)
) ENGINE=InnoDB;

-- A common schedule model preserves vet/groomer schedules, leave, and request
-- workflows. provider_type is checked against the related role/profile by triggers
-- created in 03_objects_v2.sql.
CREATE TABLE IF NOT EXISTS staff_schedules (
  schedule_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_type VARCHAR(10) NOT NULL,
  provider_user_id INT UNSIGNED NOT NULL,
  day_of_week TINYINT UNSIGNED NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  PRIMARY KEY (schedule_id),
  UNIQUE KEY uq_staff_schedule_provider_day (provider_type, provider_user_id, day_of_week),
  KEY idx_staff_schedules_user (provider_user_id),
  CONSTRAINT ck_staff_schedules_provider CHECK (provider_type IN ('vet', 'groomer')),
  CONSTRAINT ck_staff_schedules_day CHECK (day_of_week BETWEEN 1 AND 7),
  CONSTRAINT ck_staff_schedules_time CHECK (end_time > start_time),
  CONSTRAINT fk_staff_schedules_user FOREIGN KEY (provider_user_id)
    REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_schedule_breaks (
  break_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_type VARCHAR(10) NOT NULL,
  provider_user_id INT UNSIGNED NOT NULL,
  day_of_week TINYINT UNSIGNED NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  PRIMARY KEY (break_id),
  KEY idx_staff_schedule_breaks_parent (provider_type, provider_user_id, day_of_week),
  CONSTRAINT ck_staff_schedule_breaks_provider CHECK (provider_type IN ('vet', 'groomer')),
  CONSTRAINT ck_staff_schedule_breaks_day CHECK (day_of_week BETWEEN 1 AND 7),
  CONSTRAINT ck_staff_schedule_breaks_time CHECK (end_time > start_time),
  CONSTRAINT fk_staff_schedule_breaks_schedule FOREIGN KEY
    (provider_type, provider_user_id, day_of_week)
    REFERENCES staff_schedules (provider_type, provider_user_id, day_of_week)
    ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_leaves (
  leave_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_type VARCHAR(10) NOT NULL,
  provider_user_id INT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  reason VARCHAR(150) DEFAULT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'Approved',
  submitted_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  review_note VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (leave_id),
  KEY idx_staff_leaves_provider_range (provider_type, provider_user_id, start_date, end_date),
  KEY idx_staff_leaves_submitter (submitted_by_user_id),
  KEY idx_staff_leaves_reviewer (reviewed_by_user_id),
  CONSTRAINT ck_staff_leaves_provider CHECK (provider_type IN ('vet', 'groomer')),
  CONSTRAINT ck_staff_leaves_dates CHECK (end_date >= start_date),
  CONSTRAINT ck_staff_leaves_status CHECK (status IN ('Pending', 'Approved', 'Rejected')),
  CONSTRAINT fk_staff_leaves_user FOREIGN KEY (provider_user_id)
    REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_staff_leaves_submitter FOREIGN KEY (submitted_by_user_id)
    REFERENCES users (user_id),
  CONSTRAINT fk_staff_leaves_reviewer FOREIGN KEY (reviewed_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_schedule_requests (
  request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_type VARCHAR(10) NOT NULL,
  provider_user_id INT UNSIGNED NOT NULL,
  submitted_by_user_id INT UNSIGNED NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'Pending',
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  review_note VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (request_id),
  KEY idx_staff_schedule_requests_provider_status
    (provider_type, provider_user_id, status, submitted_at),
  KEY idx_staff_schedule_requests_submitter (submitted_by_user_id),
  KEY idx_staff_schedule_requests_reviewer (reviewed_by_user_id),
  CONSTRAINT ck_staff_schedule_requests_provider CHECK (provider_type IN ('vet', 'groomer')),
  CONSTRAINT ck_staff_schedule_requests_status CHECK (status IN ('Pending', 'Approved', 'Rejected')),
  CONSTRAINT fk_staff_schedule_requests_provider FOREIGN KEY (provider_user_id)
    REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_staff_schedule_requests_submitter FOREIGN KEY (submitted_by_user_id)
    REFERENCES users (user_id),
  CONSTRAINT fk_staff_schedule_requests_reviewer FOREIGN KEY (reviewed_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_schedule_request_days (
  request_id BIGINT UNSIGNED NOT NULL,
  day_of_week TINYINT UNSIGNED NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  PRIMARY KEY (request_id, day_of_week),
  CONSTRAINT ck_staff_schedule_request_days_day CHECK (day_of_week BETWEEN 1 AND 7),
  CONSTRAINT ck_staff_schedule_request_days_time CHECK (end_time > start_time),
  CONSTRAINT fk_staff_schedule_request_days_request FOREIGN KEY (request_id)
    REFERENCES staff_schedule_requests (request_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_schedule_request_breaks (
  break_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id BIGINT UNSIGNED NOT NULL,
  day_of_week TINYINT UNSIGNED NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  PRIMARY KEY (break_id),
  KEY idx_staff_schedule_request_breaks_day (request_id, day_of_week),
  CONSTRAINT ck_staff_schedule_request_breaks_day CHECK (day_of_week BETWEEN 1 AND 7),
  CONSTRAINT ck_staff_schedule_request_breaks_time CHECK (end_time > start_time),
  CONSTRAINT fk_staff_schedule_request_breaks_day FOREIGN KEY (request_id, day_of_week)
    REFERENCES staff_schedule_request_days (request_id, day_of_week) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clinic_holidays (
  holiday_date DATE NOT NULL,
  holiday_name VARCHAR(100) NOT NULL,
  PRIMARY KEY (holiday_date),
  CONSTRAINT ck_clinic_holidays_name CHECK (TRIM(holiday_name) <> '')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointment_reschedules (
  reschedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  previous_vet_id INT UNSIGNED DEFAULT NULL,
  previous_date DATETIME NOT NULL,
  new_vet_id INT UNSIGNED DEFAULT NULL,
  new_date DATETIME NOT NULL,
  requested_by_user_id INT UNSIGNED DEFAULT NULL,
  reason VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (reschedule_id),
  KEY idx_appointment_reschedules_appointment (appointment_id),
  KEY idx_appointment_reschedules_previous_vet (previous_vet_id),
  KEY idx_appointment_reschedules_new_vet (new_vet_id),
  KEY idx_appointment_reschedules_user (requested_by_user_id),
  CONSTRAINT fk_appointment_reschedules_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE CASCADE,
  CONSTRAINT fk_appointment_reschedules_previous_vet FOREIGN KEY (previous_vet_id)
    REFERENCES veterinarians (vet_id) ON DELETE SET NULL,
  CONSTRAINT fk_appointment_reschedules_new_vet FOREIGN KEY (new_vet_id)
    REFERENCES veterinarians (vet_id) ON DELETE SET NULL,
  CONSTRAINT fk_appointment_reschedules_user FOREIGN KEY (requested_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointment_status_history (
  history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  previous_status VARCHAR(30) DEFAULT NULL,
  new_status VARCHAR(30) NOT NULL,
  changed_by_user_id INT UNSIGNED DEFAULT NULL,
  reason VARCHAR(255) DEFAULT NULL,
  changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_appointment_status_history_appointment (appointment_id, changed_at),
  KEY idx_appointment_status_history_user (changed_by_user_id),
  CONSTRAINT ck_appointment_history_new_status CHECK (
    new_status IN ('Pending', 'Scheduled', 'Waiting', 'Check-in',
                   'In Consultation', 'Complete', 'Cancelled', 'Rejected')
  ),
  CONSTRAINT ck_appointment_history_previous_status CHECK (
    previous_status IS NULL
    OR previous_status IN ('Pending', 'Scheduled', 'Waiting', 'Check-in',
                           'In Consultation', 'Complete', 'Cancelled', 'Rejected')
  ),
  CONSTRAINT fk_appointment_status_history_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE CASCADE,
  CONSTRAINT fk_appointment_status_history_user FOREIGN KEY (changed_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS medical_records (
  record_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  symptoms TEXT DEFAULT NULL,
  examination TEXT DEFAULT NULL,
  diagnosis TEXT NOT NULL,
  treatment TEXT DEFAULT NULL,
  recommendations TEXT DEFAULT NULL,
  follow_up_date DATE DEFAULT NULL,
  is_finalized TINYINT(1) NOT NULL DEFAULT 0,
  finalized_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (record_id),
  UNIQUE KEY uq_medical_records_appointment (appointment_id),
  KEY idx_medical_records_user (created_by_user_id),
  CONSTRAINT ck_medical_records_finalized CHECK (is_finalized IN (0, 1)),
  CONSTRAINT fk_medical_records_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE CASCADE,
  CONSTRAINT fk_medical_records_user FOREIGN KEY (created_by_user_id)
    REFERENCES users (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory (
  inventory_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_name VARCHAR(100) NOT NULL,
  category VARCHAR(50) NOT NULL,
  quantity INT NOT NULL DEFAULT 0,
  unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  minimum_stock INT UNSIGNED NOT NULL DEFAULT 5,
  expiration_date DATE DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (inventory_id),
  KEY idx_inventory_category (category),
  KEY idx_inventory_expiration (expiration_date),
  CONSTRAINT ck_inventory_name CHECK (TRIM(item_name) <> ''),
  CONSTRAINT ck_inventory_quantity CHECK (quantity >= 0),
  CONSTRAINT ck_inventory_price CHECK (unit_price >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS prescriptions (
  prescription_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  inventory_id INT UNSIGNED DEFAULT NULL,
  medication_name VARCHAR(100) DEFAULT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  instructions VARCHAR(255) DEFAULT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Draft',
  dispensed_by_user_id INT UNSIGNED DEFAULT NULL,
  dispensed_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (prescription_id),
  KEY idx_prescriptions_appointment (appointment_id),
  KEY idx_prescriptions_inventory (inventory_id),
  KEY idx_prescriptions_user (dispensed_by_user_id),
  CONSTRAINT ck_prescriptions_quantity CHECK (quantity > 0),
  CONSTRAINT ck_prescriptions_price CHECK (unit_price >= 0),
  CONSTRAINT ck_prescriptions_status CHECK (status IN ('Draft', 'Dispensed', 'Cancelled')),
  CONSTRAINT fk_prescriptions_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE CASCADE,
  CONSTRAINT fk_prescriptions_inventory FOREIGN KEY (inventory_id)
    REFERENCES inventory (inventory_id),
  CONSTRAINT fk_prescriptions_user FOREIGN KEY (dispensed_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_transactions (
  transaction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  inventory_id INT UNSIGNED NOT NULL,
  change_qty INT NOT NULL,
  reason VARCHAR(60) NOT NULL,
  appointment_id INT UNSIGNED DEFAULT NULL,
  prescription_id INT UNSIGNED DEFAULT NULL,
  created_by_user_id INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (transaction_id),
  KEY idx_inventory_transactions_inventory (inventory_id, created_at),
  KEY idx_inventory_transactions_appointment (appointment_id),
  KEY idx_inventory_transactions_prescription (prescription_id),
  KEY idx_inventory_transactions_user (created_by_user_id),
  CONSTRAINT ck_inventory_transactions_change CHECK (change_qty <> 0),
  CONSTRAINT fk_inventory_transactions_inventory FOREIGN KEY (inventory_id)
    REFERENCES inventory (inventory_id),
  CONSTRAINT fk_inventory_transactions_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE SET NULL,
  CONSTRAINT fk_inventory_transactions_prescription FOREIGN KEY (prescription_id)
    REFERENCES prescriptions (prescription_id) ON DELETE SET NULL,
  CONSTRAINT fk_inventory_transactions_user FOREIGN KEY (created_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS invoices (
  invoice_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  invoice_no VARCHAR(30) NOT NULL,
  invoice_status VARCHAR(20) NOT NULL DEFAULT 'Unpaid',
  generated_by_user_id INT UNSIGNED DEFAULT NULL,
  generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finalized_at DATETIME DEFAULT NULL,
  voided_at DATETIME DEFAULT NULL,
  void_reason VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (invoice_id),
  UNIQUE KEY uq_invoices_number (invoice_no),
  UNIQUE KEY uq_invoices_appointment (appointment_id),
  KEY idx_invoices_generated_by (generated_by_user_id),
  CONSTRAINT ck_invoices_status CHECK (
    invoice_status IN ('Unpaid', 'Partially Paid', 'Paid', 'Void')
  ),
  CONSTRAINT fk_invoices_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id),
  CONSTRAINT fk_invoices_generated_by FOREIGN KEY (generated_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS invoice_lines (
  line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_id BIGINT UNSIGNED NOT NULL,
  line_type VARCHAR(20) NOT NULL,
  service_id INT UNSIGNED DEFAULT NULL,
  prescription_id INT UNSIGNED DEFAULT NULL,
  description VARCHAR(255) NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  unit_price DECIMAL(10,2) NOT NULL,
  line_total DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (line_id),
  KEY idx_invoice_lines_invoice (invoice_id),
  KEY idx_invoice_lines_service (service_id),
  KEY idx_invoice_lines_prescription (prescription_id),
  CONSTRAINT ck_invoice_lines_type_source CHECK (
    (line_type = 'Service' AND service_id IS NOT NULL AND prescription_id IS NULL)
    OR (line_type = 'Prescription' AND prescription_id IS NOT NULL AND service_id IS NULL)
  ),
  CONSTRAINT ck_invoice_lines_quantity CHECK (quantity > 0),
  CONSTRAINT ck_invoice_lines_unit_price CHECK (unit_price >= 0),
  CONSTRAINT ck_invoice_lines_total CHECK (line_total >= 0 AND line_total = quantity * unit_price),
  CONSTRAINT fk_invoice_lines_invoice FOREIGN KEY (invoice_id)
    REFERENCES invoices (invoice_id) ON DELETE CASCADE,
  CONSTRAINT fk_invoice_lines_service FOREIGN KEY (service_id)
    REFERENCES services (service_id),
  CONSTRAINT fk_invoice_lines_prescription FOREIGN KEY (prescription_id)
    REFERENCES prescriptions (prescription_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
  payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_id BIGINT UNSIGNED NOT NULL,
  amount_paid DECIMAL(10,2) NOT NULL,
  payment_method VARCHAR(30) NOT NULL,
  verification_status VARCHAR(20) NOT NULL DEFAULT 'Verified',
  payment_status VARCHAR(20) NOT NULL DEFAULT 'Recorded',
  transaction_reference VARCHAR(100) DEFAULT NULL,
  payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  received_by_user_id INT UNSIGNED DEFAULT NULL,
  void_reason VARCHAR(255) DEFAULT NULL,
  corrected_at DATETIME DEFAULT NULL,
  PRIMARY KEY (payment_id),
  KEY idx_payments_invoice_date (invoice_id, payment_date),
  KEY idx_payments_received_by (received_by_user_id),
  CONSTRAINT ck_payments_amount CHECK (amount_paid > 0),
  CONSTRAINT ck_payments_method CHECK (
    payment_method IN ('Cash', 'Card', 'GCash', 'Maya', 'MariBank', 'Bank Transfer', 'Other')
  ),
  CONSTRAINT ck_payments_verification CHECK (
    verification_status IN ('Pending', 'Verified', 'Rejected')
  ),
  CONSTRAINT ck_payments_status CHECK (payment_status IN ('Recorded', 'Voided')),
  CONSTRAINT fk_payments_invoice FOREIGN KEY (invoice_id)
    REFERENCES invoices (invoice_id),
  CONSTRAINT fk_payments_received_by FOREIGN KEY (received_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payment_corrections (
  correction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_id BIGINT UNSIGNED NOT NULL,
  previous_amount DECIMAL(10,2) NOT NULL,
  new_amount DECIMAL(10,2) NOT NULL,
  previous_status VARCHAR(20) NOT NULL,
  new_status VARCHAR(20) NOT NULL,
  reason VARCHAR(255) NOT NULL,
  corrected_by_user_id INT UNSIGNED DEFAULT NULL,
  corrected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (correction_id),
  KEY idx_payment_corrections_payment (payment_id),
  KEY idx_payment_corrections_user (corrected_by_user_id),
  CONSTRAINT ck_payment_corrections_amounts CHECK (previous_amount > 0 AND new_amount >= 0),
  CONSTRAINT ck_payment_corrections_status CHECK (
    previous_status IN ('Recorded', 'Voided') AND new_status IN ('Recorded', 'Voided')
  ),
  CONSTRAINT fk_payment_corrections_payment FOREIGN KEY (payment_id)
    REFERENCES payments (payment_id),
  CONSTRAINT fk_payment_corrections_user FOREIGN KEY (corrected_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS receipts (
  receipt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_id BIGINT UNSIGNED NOT NULL,
  receipt_no VARCHAR(30) NOT NULL,
  issued_by_user_id INT UNSIGNED DEFAULT NULL,
  issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (receipt_id),
  UNIQUE KEY uq_receipts_number (receipt_no),
  UNIQUE KEY uq_receipts_payment (payment_id),
  KEY idx_receipts_issued_by (issued_by_user_id),
  CONSTRAINT fk_receipts_payment FOREIGN KEY (payment_id)
    REFERENCES payments (payment_id),
  CONSTRAINT fk_receipts_issued_by FOREIGN KEY (issued_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vaccinations (
  vaccination_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  pet_id INT UNSIGNED NOT NULL,
  appointment_id INT UNSIGNED DEFAULT NULL,
  administered_by_user_id INT UNSIGNED DEFAULT NULL,
  vaccination_name VARCHAR(100) NOT NULL,
  vaccination_date DATE NOT NULL,
  next_due_date DATE DEFAULT NULL,
  notes VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (vaccination_id),
  KEY idx_vaccinations_pet_date (pet_id, vaccination_date),
  KEY idx_vaccinations_due (next_due_date),
  KEY idx_vaccinations_appointment (appointment_id),
  KEY idx_vaccinations_user (administered_by_user_id),
  CONSTRAINT fk_vaccinations_pet FOREIGN KEY (pet_id)
    REFERENCES pets (pet_id) ON DELETE CASCADE,
  CONSTRAINT fk_vaccinations_appointment FOREIGN KEY (appointment_id)
    REFERENCES appointments (appointment_id) ON DELETE SET NULL,
  CONSTRAINT fk_vaccinations_user FOREIGN KEY (administered_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
  notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  category VARCHAR(30) NOT NULL,
  title VARCHAR(150) NOT NULL,
  message TEXT NOT NULL,
  link VARCHAR(255) DEFAULT NULL,
  event_key VARCHAR(150) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at DATETIME DEFAULT NULL,
  PRIMARY KEY (notification_id),
  UNIQUE KEY uq_notifications_user_event (user_id, event_key),
  KEY idx_notifications_user_read_date (user_id, is_read, created_at),
  CONSTRAINT ck_notifications_read CHECK (is_read IN (0, 1)),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id)
    REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_notification_reads (
  user_id INT UNSIGNED NOT NULL,
  notification_key VARCHAR(100) NOT NULL,
  read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, notification_key),
  KEY idx_admin_notification_reads_date (read_at),
  CONSTRAINT fk_admin_notification_reads_user FOREIGN KEY (user_id)
    REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_log (
  log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED DEFAULT NULL,
  action VARCHAR(100) NOT NULL,
  entity VARCHAR(100) NOT NULL,
  entity_id BIGINT UNSIGNED DEFAULT NULL,
  previous_status VARCHAR(30) DEFAULT NULL,
  new_status VARCHAR(30) DEFAULT NULL,
  details TEXT DEFAULT NULL,
  ip_address VARCHAR(45) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (log_id),
  KEY idx_activity_log_user_date (user_id, created_at),
  KEY idx_activity_log_entity (entity, entity_id),
  CONSTRAINT fk_activity_log_user FOREIGN KEY (user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS password_recovery_requests (
  request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_email VARCHAR(254) NOT NULL,
  user_id INT UNSIGNED DEFAULT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'Pending',
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  request_ip_address VARCHAR(45) DEFAULT NULL,
  reviewed_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  verification_method VARCHAR(32) DEFAULT NULL,
  verification_result VARCHAR(20) NOT NULL DEFAULT 'Not verified',
  verification_notes TEXT DEFAULT NULL,
  verified_by_user_id INT UNSIGNED DEFAULT NULL,
  verified_at DATETIME DEFAULT NULL,
  rejection_reason VARCHAR(500) DEFAULT NULL,
  completed_at DATETIME DEFAULT NULL,
  PRIMARY KEY (request_id),
  KEY idx_password_recovery_status_time (status, submitted_at),
  KEY idx_password_recovery_email_status (request_email, status),
  KEY idx_password_recovery_ip_time (request_ip_address, submitted_at),
  KEY idx_password_recovery_user (user_id),
  KEY idx_password_recovery_reviewer (reviewed_by_user_id),
  KEY idx_password_recovery_verification (status, verification_result),
  KEY idx_password_recovery_verifier (verified_by_user_id),
  CONSTRAINT ck_password_recovery_status CHECK (
    status IN ('Pending', 'Approved', 'Rejected', 'Completed')
  ),
  CONSTRAINT ck_password_recovery_result CHECK (
    verification_result IN ('Not verified', 'Verified', 'Failed')
  ),
  CONSTRAINT fk_password_recovery_user FOREIGN KEY (user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_password_recovery_reviewer FOREIGN KEY (reviewed_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_password_recovery_verifier FOREIGN KEY (verified_by_user_id)
    REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(3) NOT NULL,
  description VARCHAR(150) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'planned',
  planned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  applied_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (version),
  CONSTRAINT ck_schema_migrations_status CHECK (status IN ('planned', 'applied', 'failed')),
  CONSTRAINT ck_schema_migrations_applied_at CHECK (
    (status = 'applied' AND applied_at IS NOT NULL)
    OR (status IN ('planned', 'failed') AND applied_at IS NULL)
  )
) ENGINE=InnoDB;

-- These rows record that the v2 baseline includes the effects of migrations 001-014.
-- Their applied_at timestamps reflect the baseline build, not the original run dates.
INSERT IGNORE INTO schema_migrations (version, description, status, applied_at) VALUES
  ('001', 'Appointment payment preferences', 'applied', CURRENT_TIMESTAMP),
  ('002', 'Add booking services', 'applied', CURRENT_TIMESTAMP),
  ('003', 'Fix payment notification route', 'applied', CURRENT_TIMESTAMP),
  ('004', 'Veterinarian daily capacity', 'applied', CURRENT_TIMESTAMP),
  ('005', 'Controlled payment corrections', 'applied', CURRENT_TIMESTAMP),
  ('006', 'Veterinarian schedule requests', 'applied', CURRENT_TIMESTAMP),
  ('007', 'Backfill veterinarian service assignments', 'applied', CURRENT_TIMESTAMP),
  ('008', 'Pickup-ready services', 'applied', CURRENT_TIMESTAMP),
  ('009', 'Groomer schedules', 'applied', CURRENT_TIMESTAMP),
  ('010', 'Appointment pickup confirmation', 'applied', CURRENT_TIMESTAMP),
  ('011', 'Temporary password reset', 'applied', CURRENT_TIMESTAMP),
  ('012', 'Password recovery requests', 'applied', CURRENT_TIMESTAMP),
  ('013', 'Recovery verification and record archiving', 'applied', CURRENT_TIMESTAMP),
  ('014', 'Seed requested accounts', 'applied', CURRENT_TIMESTAMP);
