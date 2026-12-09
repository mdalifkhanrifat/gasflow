<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscriptions\FeatureCatalogEntry;
use App\Models\Subscriptions\PlanFeatureTemplate;
use App\Models\Subscriptions\SaasPlan;
use Illuminate\Validation\ValidationException;

/**
 * Creates and edits SaaS plans (platform.catalogue.manage, D73-2, D75): a
 * new plan starts as a draft with a default feature template for every
 * catalogue feature; names and descriptions change in every language; a plan
 * moves draft -> active -> retired; its default features switch on and off
 * until it retires. The database holds the same rules (permission, enforced
 * transitions, frozen templates of a retired plan, fixed code); the checks
 * here answer with field errors in the user's language.
 */
final class ManagePlans
{
    /** @var array<string, string> the next status of a plan */
    private const array NEXT_STATUS = ['draft' => 'active', 'active' => 'retired'];

    /**
     * @param  array{code: string, name: array<string, string|null>, description?: array<string, string|null>, features?: list<string>}  $plan
     */
    public function create(array $plan): SaasPlan
    {
        $created = new SaasPlan;
        $created->forceFill(['code' => $plan['code'], 'status' => 'draft'])
            ->setTranslated('name', $plan['name'])
            ->setTranslated('description', $plan['description'] ?? [])
            ->save();

        $enabled = $plan['features'] ?? [];
        foreach (FeatureCatalogEntry::query()->live()->pluck('feature_code') as $feature) {
            (new PlanFeatureTemplate)->forceFill([
                'saas_plan_id' => $created->id,
                'feature_code' => $feature,
                'enabled' => in_array($feature, $enabled, true),
            ])->save();
        }

        return $created;
    }

    /**
     * @param  array{name: array<string, string|null>, description?: array<string, string|null>}  $texts
     */
    public function describe(SaasPlan $plan, array $texts): SaasPlan
    {
        $plan->setTranslated('name', $texts['name'])
            ->setTranslated('description', $texts['description'] ?? [])
            ->save();

        return $plan;
    }

    /**
     * @throws ValidationException
     */
    public function moveTo(SaasPlan $plan, string $status): SaasPlan
    {
        if ((self::NEXT_STATUS[$plan->status] ?? null) !== $status) {
            throw ValidationException::withMessages(['status' => __('subscriptions.plan_status_not_allowed')]);
        }
        if ($status === 'retired' && $plan->versions()->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['status' => __('subscriptions.plan_has_offered_versions')]);
        }

        return $plan->transitionTo($status);
    }

    /**
     * Switches default features on and off; a feature without a template
     * (added to the catalogue later) gets one.
     *
     * @param  array<string, bool>  $features  enabled by feature code
     *
     * @throws ValidationException
     */
    public function setDefaultFeatures(SaasPlan $plan, array $features): SaasPlan
    {
        if ($plan->status === 'retired') {
            throw ValidationException::withMessages(['features' => __('subscriptions.plan_retired')]);
        }

        foreach ($features as $feature => $enabled) {
            $template = PlanFeatureTemplate::query()
                ->where('saas_plan_id', $plan->id)
                ->where('feature_code', $feature)
                ->first() ?? (new PlanFeatureTemplate)->forceFill(['saas_plan_id' => $plan->id, 'feature_code' => $feature]);
            $template->forceFill(['enabled' => $enabled])->save();
        }

        return $plan;
    }
}
