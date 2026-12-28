<?php

return [
    'overdue_reminders' => env('BILLING_OVERDUE_REMINDERS', true),
    'trial_days' => max(1, (int) env('BILLING_TRIAL_DAYS', 14)),
    'allow_simulated_provider' => filter_var(env('BILLING_ALLOW_SIMULATED_PROVIDER', false), FILTER_VALIDATE_BOOLEAN),
];
