-- Animal Clinic v2 database objects
-- Target: MariaDB 10.4.32
-- Run only against animal_clinic_v2 after 01_schema_v2.sql.
-- The application sets @current_user_id for each PDO connection. Direct SQL
-- changes are still recorded, with changed_by_user_id left NULL.

USE animal_clinic_v2;
DELIMITER //

DROP TRIGGER IF EXISTS trg_appointments_status_history_au//
CREATE TRIGGER trg_appointments_status_history_au
AFTER UPDATE ON appointments
FOR EACH ROW
BEGIN
  IF NOT (NEW.status <=> OLD.status) THEN
    INSERT INTO appointment_status_history (
      appointment_id,
      previous_status,
      new_status,
      changed_by_user_id,
      reason
    ) VALUES (
      NEW.appointment_id,
      OLD.status,
      NEW.status,
      @current_user_id,
      CASE
        WHEN NEW.status = 'Cancelled' THEN NEW.cancellation_reason
        WHEN NEW.status = 'Rejected' THEN NEW.rejection_reason
        ELSE NULL
      END
    );
  END IF;
END//

DELIMITER ;
