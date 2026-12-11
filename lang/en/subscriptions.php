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
    'subscription_building_unknown' => 'No such building.',
    'subscription_running' => 'This building already has a running subscription; change its plan instead.',
    'subscription_building_deleted' => 'This building is deleted and takes no new subscription.',
    'subscription_organization_not_working' => 'The building\'s organization is not active, so it takes no new subscription.',
    'subscription_version_not_offered' => 'Choose a version that is offered today.',
    'subscription_status_not_allowed' => 'A subscription cannot move to this status from its current one.',
    'subscription_grace_end_needed' => 'Give a grace end later than now.',
    'subscription_ended' => 'This subscription has ended and no longer changes.',
    'subscription_same_version' => 'The subscription is already on this version.',
    'invoice_subscription_unknown' => 'No such subscription.',
    'invoice_subscription_ended' => 'This subscription has ended and takes no new invoice.',
    'invoice_status_not_allowed' => 'An invoice cannot move to this status from its current one.',
    'invoice_void_paid' => 'Payments have been made on this invoice; refund them before voiding it.',
    'invoice_not_open' => 'This invoice takes no payment in its current status.',
    'payment_above_due' => 'The amount is more than the invoice still owes (:due).',
    'payment_status_not_allowed' => 'A payment cannot move to this status from its current one.',
    'feature_unavailable' => 'Your building\'s plan does not include this feature.',

];
