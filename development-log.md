# Animal Clinic v2 Development Log

## 2026-11-30

- Created an isolated project copy at `C:\xampp\htdocs\ANIMAL-CLINIC-v2-dev`.
- Copied 110 files (11.44 MB) from the current project snapshot; `.git` was excluded so the development copy cannot alter the original repository metadata.
- Source project remains on branch `main`; existing source worktree changes were not altered.
- No SQL has been executed against `animal_clinic_copy`, `animal_clinic_v2`, or any other database.
- No migration or PHP database switch has been performed.
- Roadmap approved. Database-changing SQL requires separate review and approval before execution.
- Schema review found that groomer leave requests carry submitter/reviewer metadata absent from the first shared-table draft. Added those nullable audit fields and foreign keys to the development-copy `staff_leaves` table so veterinarian leave rows can also be represented without inventing actors.
- Inspected PHP repositories/services and found legacy direct references to `Users.staff_id`, `Users.vet_id`, and `Payments.appointment_id`; these are planned integration updates, not yet changed.
- Added the v2 appointment status-history trigger in `database\03_objects_v2.sql`. It logs each actual status transition, records cancellation/rejection reasons, and uses `@current_user_id` for the actor.
- Updated the isolated copy's shared PDO connection to initialize `@current_user_id` from the authenticated PHP session using a bound parameter. No SQL was executed and no database was changed.
- Verified `includes\database.php` with XAMPP PHP CLI (`php -l`): no syntax errors. The trigger has not been installed or runtime-tested because SQL execution requires separate approval.
