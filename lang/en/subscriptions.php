<?php

/*
| SaaS plans, their versions and features (lang/bn/subscriptions.php).
*/

return [

    'plan_status_not_allowed' => 'A plan moves from draft to active, then to retired.',
    'plan_has_offered_versions' => 'Retire the plan\'s offered versions first.',
    'plan_retired' => 'A retired plan no longer changes.',
    'plan_not_offered' => 'Offer the plan first.',
    'version_draft_open' => 'This plan already has a draft version for this interval; edit or remove it first.',
    'version_starts_too_early' => 'A new version starts after :date, the start of the version it follows.',
    'version_overlaps' => 'Another version of this plan already covers these days.',
    'version_not_draft' => 'Only a draft version changes.',
    'version_status_not_allowed' => 'A version moves from draft to active, then to retired.',
    'version_needs_feature' => 'Switch on at least one feature first.',
    'version_price_needed' => 'Give the price: there is no earlier version to copy it from.',
    'version_unknown' => 'This plan has no such version.',
    'feature_has_no_limit' => 'This feature takes no limit.',

];
