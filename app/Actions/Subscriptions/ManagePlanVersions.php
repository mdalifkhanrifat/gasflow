<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscriptions\FeatureCatalogEntry;
use App\Models\Subscriptions\PlanFeature;
use App\Models\Subscriptions\PlanVersion;
use App\Models\Subscriptions\SaasPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The versions of a SaaS plan (platform.catalogue.manage, D75-5): a new price
 * is a new version. Opening one ends the version it follows the day before
 * and starts a draft numbered above every version of the plan's interval,
 * with the features of the plan's template or of an earlier version. A draft
 * changes freely (moving its start moves the end of the version it follows);
 * discarding it gives that version its end back. A version moves draft ->
 * active -> retired; once offered its terms and features are fixed and its
 * subscribers keep their price (V7.36, V7.40). The database holds the same
 * rules; the checks here answer with field errors in the user's language.
 */
final class ManagePlanVersions
{
    /** @var array<string, string> the next status of a version */
    private const array NEXT_STATUS = ['draft' => 'active', 'active' => 'retired'];

    /**
     * @param  array{billing_interval: string, effective_from: string, copy_from?: string|int|null, price?: string|int|float|null, currency?: string|null, trial_days?: int|null}  $terms
     *
     * @throws ValidationException
     */
    public function open(SaasPlan $plan, array $terms): PlanVersion
    {
        if ($plan->status === 'retired') {
            throw ValidationException::withMessages(['plan' => __('subscriptions.plan_retired')]);
        }
        $interval = $terms['billing_interval'];
        if ($this->ofInterval($plan, $interval)->where('status', 'draft')->exists()) {
            throw ValidationException::withMessages(['billing_interval' => __('subscriptions.version_draft_open')]);
        }

        $source = $this->source($plan, $interval, $terms['copy_from'] ?? null);
        $price = $terms['price'] ?? $source->price
            ?? throw ValidationException::withMessages(['price' => __('subscriptions.version_price_needed')]);
        $from = Carbon::parse($terms['effective_from'])->startOfDay();

        $this->followFrom($plan, $interval, $from, except: null);

        $version = new PlanVersion;
        $version->forceFill([
            'saas_plan_id' => $plan->id,
            'version_no' => $this->nextNumber($plan, $interval),
            'billing_interval' => $interval,
            'price' => $price,
            'currency' => $terms['currency'] ?? $source->currency ?? 'BDT',
            'trial_days' => $terms['trial_days'] ?? $source->trial_days ?? 0,
            'effective_from' => $from->toDateString(),
        ])->save();

        $this->copyFeatures($plan, $source, $version);

        return $version;
    }

    /**
     * @param  array{price?: string|int|float, currency?: string, trial_days?: int, effective_from?: string, features?: list<array{feature: string, enabled: bool, limit?: int|null}>}  $changes
     *
     * @throws ValidationException
     */
    public function revise(PlanVersion $version, array $changes): PlanVersion
    {
        $this->requireDraft($version);
        $this->requireLimits($changes['features'] ?? []);

        $terms = array_intersect_key($changes, array_flip(['price', 'currency', 'trial_days']));
        $from = isset($changes['effective_from']) ? Carbon::parse($changes['effective_from'])->startOfDay() : null;
        if ($from !== null && ! $from->isSameDay($version->effective_from)) {
            $previous = $this->followed($version);
            $terms['effective_from'] = $from->toDateString();
            if ($from->lessThan($version->effective_from)) {
                // An earlier start shrinks the version it follows first.
                $this->followFrom($version->plan, $version->billing_interval, $from, $version);
                $version->forceFill($terms)->save();
            } else {
                // A later start moves the draft first, then extends the version it follows.
                $version->forceFill($terms)->save();
                $previous?->forceFill(['effective_to' => $from->copy()->subDay()->toDateString()])->save();
            }
        } elseif ($terms !== []) {
            $version->forceFill($terms)->save();
        }

        foreach ($changes['features'] ?? [] as $feature) {
            $row = $version->features()->where('feature_code', $feature['feature'])->first()
                ?? (new PlanFeature)->forceFill(['plan_version_id' => $version->id, 'feature_code' => $feature['feature']]);
            $row->forceFill(['enabled' => $feature['enabled'], 'limit_value' => $feature['limit'] ?? null])->save();
        }

        return $version;
    }

    /**
     * Discards a draft; the version it followed is open-ended again.
     *
     * @throws ValidationException
     */
    public function discard(PlanVersion $version): void
    {
        $this->requireDraft($version);
        $previous = $this->followed($version);

        $version->delete();
        $previous?->forceFill(['effective_to' => null])->save();
    }

    /**
     * @throws ValidationException
     */
    public function moveTo(PlanVersion $version, string $status): PlanVersion
    {
        if ((self::NEXT_STATUS[$version->status] ?? null) !== $status) {
            throw ValidationException::withMessages(['status' => __('subscriptions.version_status_not_allowed')]);
        }
        if ($status === 'active' && $version->plan->status !== 'active') {
            throw ValidationException::withMessages(['status' => __('subscriptions.plan_not_offered')]);
        }
        if ($status === 'active' && ! $version->features()->where('enabled', true)->exists()) {
            throw ValidationException::withMessages(['status' => __('subscriptions.version_needs_feature')]);
        }

        return $version->transitionTo($status);
    }

    /**
     * The plan's live versions of one billing interval.
     *
     * @return Builder<PlanVersion>
     */
    private function ofInterval(SaasPlan $plan, string $interval): Builder
    {
        return PlanVersion::query()->where('saas_plan_id', $plan->id)->where('billing_interval', $interval);
    }

    /**
     * What a new version copies: the given version of the plan, the plan's
     * template ('template', null returned), or by default the latest
     * version of the interval, else the template.
     *
     * @throws ValidationException
     */
    private function source(SaasPlan $plan, string $interval, string|int|null $copyFrom): ?PlanVersion
    {
        if ($copyFrom === 'template') {
            return null;
        }
        if ($copyFrom === null) {
            return $this->ofInterval($plan, $interval)->orderByDesc('version_no')->first();
        }

        return PlanVersion::query()->where('saas_plan_id', $plan->id)->whereKey((int) $copyFrom)->first()
            ?? throw ValidationException::withMessages(['copy_from' => __('subscriptions.version_unknown')]);
    }

    /**
     * Makes room for a version of the interval starting on $from: the
     * offered version running then ends the day before. No other version
     * may cover that day or start later.
     *
     * @throws ValidationException
     */
    private function followFrom(SaasPlan $plan, string $interval, Carbon $from, ?PlanVersion $except): void
    {
        $covering = $this->ofInterval($plan, $interval)
            ->where('status', '<>', 'draft')
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->where(fn (Builder $query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from->toDateString()))
            ->get();

        foreach ($covering as $version) {
            if ($version->status !== 'active') {
                throw ValidationException::withMessages(['effective_from' => __('subscriptions.version_overlaps')]);
            }
            if (! $version->effective_from->lessThan($from)) {
                throw ValidationException::withMessages(['effective_from' => __('subscriptions.version_starts_too_early', [
                    'date' => $version->effective_from->toDateString(),
                ])]);
            }
            $version->forceFill(['effective_to' => $from->copy()->subDay()->toDateString()])->save();
        }
    }

    /**
     * The offered version a draft follows: the one that ends the day before it starts.
     */
    private function followed(PlanVersion $draft): ?PlanVersion
    {
        return $this->ofInterval($draft->plan, $draft->billing_interval)
            ->where('status', 'active')
            ->whereDate('effective_to', $draft->effective_from->copy()->subDay()->toDateString())
            ->first();
    }

    /**
     * Numbered above every version of the plan's interval, hidden ones too
     * (the database keeps numbers increasing, V7.40).
     */
    private function nextNumber(SaasPlan $plan, string $interval): int
    {
        return (int) $this->ofInterval($plan, $interval)->withTrashed()->max('version_no') + 1;
    }

    private function copyFeatures(SaasPlan $plan, ?PlanVersion $source, PlanVersion $version): void
    {
        $features = $source !== null
            ? $source->features()->get(['feature_code', 'enabled', 'limit_value', 'configuration'])->toArray()
            : $plan->templates()->get(['feature_code', 'enabled', 'configuration'])->toArray();

        foreach ($features as $feature) {
            (new PlanFeature)->forceFill([
                'plan_version_id' => $version->id,
                'feature_code' => $feature['feature_code'],
                'enabled' => $feature['enabled'],
                'limit_value' => $feature['limit_value'] ?? null,
                'configuration' => $feature['configuration'],
            ])->save();
        }
    }

    /**
     * @throws ValidationException
     */
    private function requireDraft(PlanVersion $version): void
    {
        if ($version->status !== 'draft') {
            throw ValidationException::withMessages(['version' => __('subscriptions.version_not_draft')]);
        }
    }

    /**
     * @param  list<array{feature: string, enabled: bool, limit?: int|null}>  $features
     *
     * @throws ValidationException
     */
    private function requireLimits(array $features): void
    {
        $limitable = FeatureCatalogEntry::query()->where('is_limitable', true)->pluck('feature_code')->all();
        foreach ($features as $index => $feature) {
            if (($feature['limit'] ?? null) !== null && ! in_array($feature['feature'], $limitable, true)) {
                throw ValidationException::withMessages(["features.{$index}.limit" => __('subscriptions.feature_has_no_limit')]);
            }
        }
    }
}
