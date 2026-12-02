<?php

function appointment_priority_case(string $alias = 'a'): string
{
    if (!preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $alias)) {
        throw new InvalidArgumentException('Invalid appointment query alias.');
    }

    return "CASE
        WHEN {$alias}.appointment_date >= CURRENT_DATE
         AND {$alias}.appointment_date < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)
         AND {$alias}.status IN ('Scheduled', 'Waiting', 'Check-in', 'In Consultation') THEN 1
        WHEN {$alias}.status = 'Pending' AND {$alias}.is_reschedule_request = 1 THEN 2
        WHEN {$alias}.status NOT IN ('Complete', 'No Show', 'Cancelled', 'Rejected') THEN 3
        WHEN {$alias}.status = 'Complete' THEN 4
        WHEN {$alias}.status = 'No Show' THEN 5
        WHEN {$alias}.status IN ('Cancelled', 'Rejected') THEN 6
        ELSE 7
    END";
}
