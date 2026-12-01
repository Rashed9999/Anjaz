<?php

return [
    // Enable only after finance signs off on reconciliation, actual cash
    // coverage, approved beneficiary, and the external payment runbook.
    'enabled' => env('AMIAL_PROFIT_DISTRIBUTION_ENABLED', false),
    'minimum_reserve' => env('AMIAL_PROFIT_MINIMUM_RESERVE'),
    'beneficiary_reference' => env('AMIAL_PROFIT_BENEFICIARY_REFERENCE'),
];
