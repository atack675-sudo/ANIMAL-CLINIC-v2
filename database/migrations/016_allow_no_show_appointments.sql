ALTER TABLE Appointments
    DROP CONSTRAINT chk_appt_status,
    ADD CONSTRAINT chk_appt_status CHECK (
        status IN ('Pending','Scheduled','Waiting','Check-in','In Consultation','Complete','Cancelled','Rejected','No Show')
    );
