<?php

namespace App\Http\Controllers\Notifications;

use App\Actions\Notifications\WordCustomerMessage;
use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\UpdateMessageTextRequest;
use App\Http\Resources\Notifications\MessageTextResource;
use App\Models\Notifications\NotificationTemplate;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The texts the request's organization sends its customers, one per event,
 * channel and language: read with organization.view, worded with
 * organization.update. Deleting its own brings the platform's back.
 */
class MessageTextController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly WordCustomerMessage $words) {}

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('organization.view');
        $organization = $this->tenant->organization() ?? throw new AuthorizationException;

        return MessageTextResource::collection(NotificationTemplate::toCustomers($organization->id));
    }

    public function update(UpdateMessageTextRequest $request, CustomerEvent $event, MessageChannel $channel, string $locale): MessageTextResource
    {
        $organization = $this->tenant->organization() ?? throw new AuthorizationException;
        // An unknown language has no platform text: 404.
        NotificationTemplate::forCustomer($event, $channel, $locale, $organization->id);
        /** @var array{subject?: string|null, body: string} $text */
        $text = $request->validated();

        $this->words->write($organization, $event, $channel, $locale, $text);

        return new MessageTextResource(NotificationTemplate::forCustomer($event, $channel, $locale, $organization->id));
    }

    public function destroy(CustomerEvent $event, MessageChannel $channel, string $locale): MessageTextResource
    {
        Gate::authorize('organization.update');
        $organization = $this->tenant->organization() ?? throw new AuthorizationException;
        $this->words->useThePlatforms($organization, $event, $channel, $locale);

        return new MessageTextResource(NotificationTemplate::forCustomer($event, $channel, $locale, $organization->id));
    }
}
