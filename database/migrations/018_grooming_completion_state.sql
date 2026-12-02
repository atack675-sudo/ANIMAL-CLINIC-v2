ALTER TABLE Appointments
    ADD COLUMN IF NOT EXISTS grooming_completed_at DATETIME NULL AFTER picked_up_at;
