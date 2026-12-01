-- Demo account credentials for local development. Change these passwords before deployment.
START TRANSACTION;

UPDATE Users
SET password_hash = '$2y$12$KqGGNiZzx5cp6Ma1f0RaHO2n3Ti3GM.hdae4CA3gjQ/g74L4ChCsG',
    updated_at = CURRENT_TIMESTAMP
WHERE email = 'animalclinic@gmail.com' AND `role` = 'admin';

UPDATE Users
SET email = 'Maria@gmail.com',
    password_hash = '$2y$12$.cnmVDQ7b5NoOff/zxA2e.sLENHGYddi1yaQkOqPjiAYYINCVe9lm',
    updated_at = CURRENT_TIMESTAMP
WHERE email IN ('vet@animalclinic.com', 'Maria@gmail.com')
  AND full_name = 'Dr. Maria Santos'
  AND `role` = 'vet';

INSERT INTO PetOwners (full_name, email)
SELECT 'Atasha', 'Atasha@gmail.com'
WHERE NOT EXISTS (
    SELECT 1 FROM PetOwners WHERE email = 'Atasha@gmail.com'
);

INSERT INTO Users (full_name, email, password_hash, `role`, status, owner_id)
SELECT 'Atasha', 'Atasha@gmail.com',
       '$2y$12$V4F6PThptMqb5ccGCYMv6uS6R8jU3PcpXWEIMuppXbdSPyzNXw.IS',
       'client', 'active', p.owner_id
FROM PetOwners p
WHERE p.email = 'Atasha@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM Users WHERE email = 'Atasha@gmail.com'
  );

UPDATE Users u
JOIN PetOwners p ON p.email = 'Atasha@gmail.com'
SET u.full_name = 'Atasha',
    u.password_hash = '$2y$12$V4F6PThptMqb5ccGCYMv6uS6R8jU3PcpXWEIMuppXbdSPyzNXw.IS',
    u.`role` = 'client',
    u.status = 'active',
    u.owner_id = p.owner_id,
    u.updated_at = CURRENT_TIMESTAMP
WHERE u.email = 'Atasha@gmail.com';

INSERT INTO Staff (full_name, `role`)
SELECT 'Tristan', 'Groomer'
WHERE NOT EXISTS (
    SELECT 1 FROM Staff WHERE full_name = 'Tristan' AND `role` = 'Groomer'
);

INSERT INTO Users (full_name, email, password_hash, `role`, status, staff_id)
SELECT 'Tristan', 'Tristan@gmail.com',
       '$2y$12$WTGVmkqcfr1x0ZRcJcv8YOHGtIFXNCPoHS.THYhp.k3MG8zCDZDpa',
       'staff', 'active', s.staff_id
FROM Staff s
WHERE s.full_name = 'Tristan' AND s.`role` = 'Groomer'
  AND NOT EXISTS (
      SELECT 1 FROM Users WHERE email = 'Tristan@gmail.com'
  );

UPDATE Users u
JOIN Staff s ON s.full_name = 'Tristan' AND s.`role` = 'Groomer'
SET u.full_name = 'Tristan',
    u.password_hash = '$2y$12$WTGVmkqcfr1x0ZRcJcv8YOHGtIFXNCPoHS.THYhp.k3MG8zCDZDpa',
    u.`role` = 'staff',
    u.status = 'active',
    u.staff_id = s.staff_id,
    u.updated_at = CURRENT_TIMESTAMP
WHERE u.email = 'Tristan@gmail.com';

INSERT INTO Groomers (user_id, full_name)
SELECT u.user_id, 'Tristan'
FROM Users u
WHERE u.email = 'Tristan@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM Groomers WHERE user_id = u.user_id
  );

INSERT INTO Staff (full_name, `role`)
SELECT 'Rosie', 'Clinic Staff'
WHERE NOT EXISTS (
    SELECT 1 FROM Staff WHERE full_name = 'Rosie' AND `role` = 'Clinic Staff'
);

INSERT INTO Users (full_name, email, password_hash, `role`, status, staff_id)
SELECT 'Rosie', 'Rosie@gmail.com',
       '$2y$12$SpMfYArGsDoWV0ejEVAJZ.vfIwNygimwmqJ9XcRS7BWuGvA/L6ccK',
       'staff', 'active', s.staff_id
FROM Staff s
WHERE s.full_name = 'Rosie' AND s.`role` = 'Clinic Staff'
  AND NOT EXISTS (
      SELECT 1 FROM Users WHERE email = 'Rosie@gmail.com'
  );

UPDATE Users u
JOIN Staff s ON s.full_name = 'Rosie' AND s.`role` = 'Clinic Staff'
SET u.full_name = 'Rosie',
    u.password_hash = '$2y$12$SpMfYArGsDoWV0ejEVAJZ.vfIwNygimwmqJ9XcRS7BWuGvA/L6ccK',
    u.`role` = 'staff',
    u.status = 'active',
    u.staff_id = s.staff_id,
    u.updated_at = CURRENT_TIMESTAMP
WHERE u.email = 'Rosie@gmail.com';

COMMIT;
