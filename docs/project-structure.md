# Project structure

This guide says where every kind of file lives and why. GasFlow is a long-lived
product that will keep changing, so the structure follows three rules:

1. **Laravel's default layout.** Files go in Laravel's own folders (`app/Models`,
   `app/Http/Controllers`, `app/Policies`, `database/migrations`, `routes`, ...).
   Any Laravel developer finds things without a tour, and the docs, the `make:*`
   generators, auto-discovery and IDE tools all work unchanged.
2. **A domain subfolder inside each Laravel folder.** Code for one business
   area uses the same subfolder name everywhere: `Models/Billing`,
   `Http/Controllers/Billing`, `Policies/Billing`, `Actions/Billing`. One folder
   kind never appears twice.
3. **No layer without a reason.** Services, queries and data objects are added
   where they solve a real problem, not by default (see
   [When to add a layer](#when-to-add-a-layer)).

Update this file in the same commit that adds a new folder or convention.

## Top level

```text
gasflow/
├── app/                       see "Inside app/"
├── bootstrap/
│   ├── app.php                routing, middleware groups, exception mapping
│   └── providers.php          every service provider, listed by hand
├── config/                    one file per concern; env() is read only here
├── database/
│   ├── migrations/            all migrations, in dependency order (see "Database")
│   ├── factories/<Domain>/    model factories (found automatically)
│   └── seeders/
├── docker/                    images and service config (php, nginx, postgres; server only: caddy, backup, nginx/prod)
├── docs/                      developer documentation (this file)
├── frontend/                  independently built Vue application
├── resources/
│   └── licensing/             trusted license public keys (part of the build)
├── routes/
│   ├── web.php                server-only web routes
│   ├── console.php            scheduled tasks
│   └── api.php                /api/v1 JSON for Vue, PWA and future Flutter
├── storage/                   runtime files (license, GeoIP database, logs); git-ignored
├── tests/                     see "Tests"
├── compose.yaml, Makefile     Docker stack and shortcuts (README)
├── compose.prod.yaml          the stack of a server (docs/server.md)
└── .github/workflows/         CI on the same Docker stack
```

## Inside app/

```text
app/
├── Actions/<Domain>/            one business operation per class: Billing/IssueInvoice
├── Console/Commands/<Domain>/   artisan commands (found automatically)
├── Enums/<Domain>/              statuses and fixed lists: Billing/InvoiceStatus
├── Events/<Domain>/, Listeners/<Domain>/
├── Exceptions/<Domain>/
├── Http/
│   ├── Controllers/<Domain>/    thin: authorize, validate, call an Action, respond
│   ├── Middleware/              all HTTP middleware, in one place
│   ├── Requests/<Domain>/       form requests (validation); Requests/Concerns for shared rules (translations, plan version terms)
│   ├── Resources/<Domain>/      API resources for /api/v1
│   └── Responses/<Domain>/      responses that replace a package's own (Fortify)
├── Jobs/<Domain>/               queued work; Jobs/Middleware for job middleware
├── Logging/                     log channel taps and processors (redaction)
├── Mail/, Notifications/
├── Models/<Domain>/             Eloquent models; Models/Concerns for model traits (HasLifecycle, HasPublicId, IsReadOnly, HasTranslations)
├── Policies/<Domain>/           one per model (found automatically)
├── Providers/                   AppServiceProvider + one provider per domain that needs one
├── Queries/<Domain>/            read-only queries too big for a model scope
└── Services/<Domain>/           domain classes that are not a Laravel kind
```

Create a folder only when it gets its first file; an empty folder is never
committed. `App\Models\User` stays directly in `app/Models`, because Laravel
and packages expect it there.

### What is in use now

| Domain           | Files                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `Identity`       | `Services/Identity` (row-level security user provider, the access session kept in the Laravel session, who must use two-factor), `Models/Identity` (access session, user device), `Actions/Identity` (start and end an access session, register a device, reset a password; Fortify's two-factor steps: new secret, confirmation with its limit, turning off, a used recovery code; the super admin's two-factor reset), `Policies/UserPolicy`, `Policies/Identity` (who sees the organization's active sessions), `Console/Commands/Identity` (the console two-factor reset, the idle session sweep), `Http/Controllers/Identity` + `Requests/Identity` + `Resources/Identity` (`GET /api/v1/me`, `PUT /api/v1/devices/{uuid}`, the two-factor challenge request), `Http/Responses/Identity` (Fortify responses), `Listeners/Identity` (database user and access session on sign-in and sign-out; second factor, remember token and audit entries of two-factor), `Http/Middleware/TrackAccessSession`, `RequireRecentPassword`, `RequireTwoFactorEnrolment`, `Providers/FortifyServiceProvider` (sign-in rules: JSON routes under `/api/v1/auth`, active users only, two-factor limits and bindings) |
| `Tenancy`        | `Services/Tenancy` (the request's organization and building, the choice kept in the Laravel session, the signed invitation link), `Models/Tenancy` (organization membership), `Policies/Tenancy`, `Actions/Tenancy` (choose an organization or building, platform staff switch in and out, invite a member, open and accept an invitation), `Notifications/Tenancy` (the invitation email), `Console/Commands/Tenancy` (access to a building that has ended becomes expired, every hour: the database task `expire_building_access_grants()`), `Http/Middleware/ResolveOrganizationContext` + `SetPostgresTenantContext` + `ResolveBuildingContext`, `Http/Controllers/Tenancy` + `Requests/Tenancy` + `Resources/Tenancy` (`/api/v1/tenancy/...`)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `Authorization`  | `Services/Authorization/Permissions` (the request user's permission codes from the database lookup), `Models/Authorization` (role, read-only), `Http/Controllers/Authorization` + `Resources/Authorization` (`GET /api/v1/roles`), the Gate for every code (`Providers/AppServiceProvider`), `Policies/<Domain>/` (organization, membership, building)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `Organizations`  | `Models/Organizations` (organization; the platform directory's read-only `OrganizationDirectoryEntry` and `OrganizationDirectoryBuilding` over its lookups), `Actions/Organizations` (create with the first admin, edit the profile), `Http/Controllers/Organizations` + `Requests/Organizations` + `Resources/Organizations` (`/api/v1/organizations`, `/api/v1/platform/organizations`, `/api/v1/tenancy/settings`), `Policies/Organizations`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `Subscriptions`  | `Models/Subscriptions` (plan, version, feature, default feature template keyed by plan and feature, feature catalogue, building subscription, SaaS invoice and payment), `Actions/Subscriptions` (`ManagePlans`, `ManagePlanVersions`, `ManageSubscriptions`, `ManageSaasInvoices`), `Services/Subscriptions/Entitlements` (the context's plan features within the license), `Http/Middleware/RequireFeature` (`feature:<code>`), `Http/Controllers/Subscriptions` + `Requests/Subscriptions` + `Resources/Subscriptions` (`/api/v1/plans`, `/api/v1/features`, `/api/v1/…subscriptions`, `/api/v1/…saas-invoices`), `lang/*/subscriptions.php`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `Payments` | `Models/Payments` (the payment method catalogue, `Payment` = money a gas vendor received, `PaymentAllocation` = what it settles of a bill, or of an installment that no bill takes, `Refund`; `Payment::readableIn()` = every vendor's for the building's owner, its own for a vendor, `collectedBy()` = those it may change), `Actions/Payments/ManagePayments` (receives: numbered, on the bills asked for or the oldest first, the rest an advance; with `agreement_id` on the installments of that agreement that no bill takes; takes back as a whole, puts an advance on bills) and `ManageRefunds` (asked for, approved or rejected, given), `Services/Payments/PaymentAllocations` (puts money on bills and takes it off; the next bills take advances when `MoveBills` issues them, a credit note on a paid bill leaves one), `Services/Billing/InvoiceSettlement` (the status a bill and the installments on it get from payments and credit notes), `Services/Payments/CustomerAccount` (what a customer was billed, credited and paid in a building refunded and written off, with the balance after each; `/customers/{customer}/account`), `Http/Controllers/Payments` + `Requests/Payments` + `Resources/Payments` (`GET /api/v1/payment-methods`, `/api/v1/buildings/{building}/payments`, `/{payment}`, `/{payment}/status`, `/{payment}/allocations`, `/{payment}/refunds`, `/api/v1/buildings/{building}/refunds`), messages in `lang/*/billing.php`; authorization: `BuildingPolicy::viewBilling()`, `recordPayments()`. Overdue is not written but worked out by the day: `Invoice::shownStatus()`. Pages: `frontend/src/pages/billing/payments` (list, receipt, `payments.ts` = the form shared by the list, a bill and the account) `billing/refunds` and `billing/accounts`. Online payment accounts (V7.82): `GatewayProvider` = the providers GasFlow works with and their secrets, `IntegrationProvider` = the platform's catalogue, `PaymentGateway` = an organization's account, saved by `SetUpGateway`; `tenancy/payment-gateways`, `pages/settings/PaymentGateways.vue` |
| `Attachments`    | `Models/Attachments` (a private file, written once), `Actions/Attachments/StoreAttachment` (writes the file and its row with what it proves, and removes the file when that fails), `Services/Attachments/PhotoConverter` (the JPEG kept of an uploaded photo), `config/attachments.php` (disk and photo limits); no routes of its own: each file is reached through what it proves |
| `Metering`       | `Models/Metering` (the meter type catalogue; `RETAINED` = the codes migration `000161` keeps; `Meter`, `MeterAssignment`, `MeterEvent`, `MeterHandover` = whom a placed meter is billed to), `Actions/Metering/ManageMeterTypes` and `ManageMeters` (keeps `Meter::MEASURING` fixed once a meter is in use), `PlaceMeters` (place, end, remove, replace: each one transaction, the event before the status), `ManageReadingPeriods` (opens the periods of a building one after another and moves them; `StatusRegistry::permissionFor()` = the permission of a move), `ReadingPeriod::placements()` (the meters to read on its last day, `MeterAssignment::withReadingOf()`), `SubmitReadings` (submit, submit again, correct: works out previous reading, consumption, placement and handover) and `ReviewReadings` (approve, reject, send back), `MeterReading` with `ReadingApproval` and `MeterReadingRevision`, `config/metering.php` (the days around the last day on which meters are read), `HandOverMeters` (handover with one reading, closing and cancelling it; `PlaceMeters` and `Buildings/ManageOccupancies` end the handover through it before the placement or occupancy), `Http/Controllers/Metering` + `Requests/Metering` + `Resources/Metering` (`/api/v1/meter-types`, `/api/v1/buildings/{building}/meters`, `…/reading-periods`, `…/reading-periods/{period}/readings`), `Requests/Concerns/DescribesMeter` (the details of a meter), `Requests/Concerns/WorksOnMeter` (shared by the requests on one meter), `Requests/Concerns/TakesReadings` (reading and closing-reading rules), `Requests/Concerns/WorksOnReadings` (shared by the requests on the readings of a period), `AttachReadingPhoto` (the photo of a reading, `…/readings/{reading}/photo`), `lang/*/metering.php`; gas supply and the offline draft follow in 7G–7H |
| `Reconciliation` | `Models/Reconciliation/MeterReconciliation`, `Services/Reconciliation/PeriodBalance` (what the main meter measured in a period against all others, or the blocker that stops it; the tolerance of `config/metering.php`; what was used before a tenant or meter changed counts too, from the database function `reading_period_unread_use()`), `Actions/Reconciliation/ReconcileMeters` (makes and decides one), `Http/Controllers/Reconciliation` + `Requests/Reconciliation` + `Resources/Reconciliation` (`…/reading-periods/{period}/reconciliation` and `…/decision`); messages in `lang/*/metering.php` |
| `Supply` | `Models/Supply/GasSupplyReceipt`, `Actions/Supply/ManageSupplyReceipts` (enters, changes and moves a receipt of the gas vendor; nobody verifies their own), `Services/Supply/SuppliedGas` (what the organization supplied in a reading period, for the reconciliation), `Http/Controllers/Supply` + `Requests/Supply` + `Resources/Supply` (`/api/v1/buildings/{building}/gas-supply-receipts` and `…/{receipt}/status`; what was paid only with `gas_supply.record`); `Models/Supply/SupplyChange` + `SupplyChangeReading` and `Actions/Supply/ManageSupplyChanges` (other gas from a day on: recorded by the building's own organization, with another vendor assigned and let in at once, then verified or cancelled; `…/supply-changes` and `…/{change}/status`); messages in `lang/*/supply.php`; the gas company named on a change (`gas_suppliers_between()`) is kept on the bill's gas lines |
| `Tariffs` | `Models/Tariffs` (`TariffVersion` = a gas vendor's rate from a day on, one code `GAS` for everyone; `ChargeRule` = what is added to its bills; `readableIn()` = every vendor's for the building's owner, its own for a vendor), `Actions/Tariffs` (`ManageTariffs`, `ManageChargeRules`: draft, approve, withdraw; approving ends the one before it the day before; `TryTariff` = what approving a draft would change on issued bills), `Http/Controllers/Tariffs` + `Requests/Tariffs` + `Resources/Tariffs` (`/api/v1/buildings/{building}/tariffs` and `/charge-rules`), `lang/*/tariffs.php`; authorization: `BuildingPolicy::viewTariffs()`, `manageTariffs()`, `decideTariffs()` |
| `Billing` | `Models/Billing` (`BillingSetting` = how often a building is billed from a day on, `BillingCycle`, `Invoice`, `InvoiceLine`, `CreditNote`, `BillingDispute`, `PriceAdjustment` = what was decided about a price difference; `Invoice::readableIn()` = every vendor's for the building's owner, its own for a vendor, `billedBy()` = those it may change), `Services/Billing/MonthlyBills` (what a month bills and which meters get no bill and why, worked out by PostgreSQL without writing; `Bill` = one of them) `PriceDifferences` (what a back-dated rate changes on issued bills, and what settling would do) and `BillingSteps` (whether a record may take a step, by `status_transitions`), `Actions/Billing` (`ManageBillingSettings`; `CalculateBills` = writes what `MonthlyBills` gives as drafts, and again only what changed; `MoveBills` = approves, issues, locks, sends back or cancels a cycle with its invoices, and voids one; `ManageCreditNotes`, `ManageDisputes` = corrections of an issued invoice; `SettlePriceDifferences` = applies or waives what a back-dated rate changed), `Http/Controllers/Billing` + `Requests/Billing` + `Resources/Billing` (`/api/v1/buildings/{building}/billing-settings`, `/billing-cycles`, `/invoices/{invoice}`, `/reading-periods/{period}/bill-preview`, `/credit-notes`, `/billing-disputes`, `/price-differences`), `lang/*/billing.php`; authorization: `BuildingPolicy::viewBilling()`, `manageBilling()` |
| `Portal` | `Models/Portal/GuestLink` (the link that opens one bill without signing in, V7.78), `Actions/Portal` (`ManageGuestLinks` = one active link a bill, made and revoked by who bills it; `OpenGuestLink` = reads the bill of a token as nobody in the organization that collects it, for the length of a callback), `Controllers/Portal` (`GuestLinkController` for the vendor, `GuestInvoiceController` for the visitor, with the token in a header), `Resources/Portal/GuestInvoiceResource` (only what a stranger may see) |
| `Installations` | `Models/Installations` (`InstallationAgreement` = what a customer pays a gas vendor for the installation in a flat, `Installment` = one monthly part; `Installment::owedDirectly()` = those no bill takes, as the customer left or the vendor no longer supplies: the PostgreSQL function `installment_owed_directly()`), `Actions/Installations/ManageInstallationAgreements` (drafts, starts with its parts, stops, cancels, waives), `Http/Controllers/Installations` + `Requests/Installations` + `Resources/Installations` (`/api/v1/buildings/{building}/installation-agreements`, `/{agreement}/status`, `/{agreement}/installments/{installment}/status`); the parts reach the bills through `MonthlyBills` and `MoveBills`, or are paid without one through `ManagePayments`, messages are in `lang/*/billing.php`; authorization: as the bills, `BuildingPolicy::viewBilling()`, `manageBilling()` |
| `Ledger` | `Services/Ledger/Books` (accounts of a month, months, the next one to close, gaps), `Actions/Ledger/CloseMonth`, `Models/Ledger/PostedLine` (read-only view `ledger_posted_lines`; `sources()` = what each was written for), three controllers, all with `ledger.close`; pages `frontend/src/pages/ledger`. The rules are in the database (V7.75, V7.76): `ledger_chart()` = the ready-made accounts, opened by `open_ledger_accounts()`; `ledger_entry(source_type, source_id)` = what a bill, credit note, payment, allocation, refund or write-off is in the books, and the only thing a journal may say; `ledger_day()` = the day it is written on; `ledger_closings` = closed months (`ledger.close`). Posting needs no code: triggers on the sources call `settle_ledger()` at COMMIT, which posts what stands and reverses what no longer does; `ledger_gaps()` lists what is missing and keeps a month open. A new kind of source goes in `ledger_entry()`, `ledger_gaps()` and gets its trigger. |
| `Reports` | `Services/Reports/MoneyReports` (cash book = one money account of the ledger with the balance after each entry; arrears = unpaid bills by age; `buildings()` = where the user holds `billing.view`), `DashboardOverview` (places, money by month, bills by status, what waits by building; the platform's own counts), three controllers, one request |
| `Buildings`      | `Models/Buildings` (building, flat, ownership, vendor assignment, occupancy, pipeline zone, setup task and its area catalogue; `readableIn()` = the list a user may read, `Building::allowing('manageFlats', $id)` = the building of a nested route or a 404), `Actions/Buildings/Manage*`, `Http/Controllers/Buildings` + `Requests/Buildings` + `Resources/Buildings` (`/api/v1/buildings`), `Policies/Buildings`, `lang/*/buildings.php`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `Customers`      | `Models/Customers` (customer; `ofOrganization()`, `inContext()` = the context organization's one or a 404), `Actions/Customers/ManageCustomers`, `Http/Controllers/Customers` + `Requests/Customers` + `Resources/Customers` (`/api/v1/customers`), `Policies/Customers` (a role in any building counts), `lang/*/customers.php`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `Notifications` | `Models/Notifications` (`UserNotification` = a user's own message, `NotificationTemplate` = its text), `Enums/Notifications` (`PushEvent` = what a user is told, the permission it needs and the page it opens; `PushOutcome`), `Actions/Notifications` (`SubscribeDevice` = push on and off for an own device; `AnnounceReadings` = who is told about readings, called by the metering actions; `DeliverPush` = sends as the recipient, once per event), `Jobs/Notifications/SendPush` (queued after commit; ids and dates only), `Services/Notifications` (`PushGateway` = the push services, known hosts only; `PushSubscription`), `Exceptions/Notifications`, `Console/Commands/Notifications` (`push:keys`), `config/push.php`, `Http/Controllers/Notifications` + `Requests/Notifications` (`GET /api/v1/push-key`, `PUT|DELETE /api/v1/devices/{uuid}/push`), `lang/*/notifications.php`. A new push: a `PushEvent` case, its templates by migration, and who is told; tests use `Tests\Support\PushService`. To customers (V7.79): `CustomerMessage` = an SMS or email about a bill or payment, `CustomerEvent` and `MessageChannel`, `TellCustomers` (queues after the commit what the vendor switched on in `organizations.customer_messages`), `DeliverCustomerMessage` (writes and sends one, as who issued or recorded it), `Services/Notifications/SmsSender` (bound to `LoggedSms` until Phase 10D), `Notifications/Customers/CustomerEmail`. `MessageTextController` (`tenancy/message-texts`, V7.80): an organization's own texts, written as the next version by `WordCustomerMessage`; `SampleMessage` = the placeholders of an event with made-up values. Reminders (V7.81): `notifications:remind-customers`, daily at 10:00 in Dhaka, queues what `customer_reminders_due()` gives for every organization |
| `Audit`          | `Models/Audit` (audit log), `Actions/Audit` (record an entry within its organization)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `Sessions`       | `Services/Sessions` (`SharedSessionStore`: requests of one page at the same time write only what each changed; bound in `AppServiceProvider`) |
| `Licensing`      | `Services/Licensing` (verifier, state, license, `LicenseLimits`: call `ensureRoomFor()` where one is added, `Issuing/` signer and key file), `Enums/Licensing`, `Exceptions/Licensing`, `Console/Commands/Licensing`, `Http/Middleware/EnsureLicensed`, `Jobs/Middleware/LicensedJob`, `Actions/Licensing/InstallLicense`, `Http/{Controllers,Requests,Resources}/Licensing` (`/api/v1/platform/license`), `Providers/LicensingServiceProvider`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `Lifecycle`      | `Services/Lifecycle` (schema helper, status registry, database context, `RecycleBin/`, `History/`), `Http/Controllers/Lifecycle` (status catalogue; recycle bin API `GET /recycle-bin`, `GET /recycle-bin/{entity}`, `POST /recycle-bin/{entity}/{recordKey}/restore` — `recycle_bin.view`/`.restore`, reason required, platform tables only with `platform.catalogue.manage`, device and place with `audit.view`, D78; record history `GET /history/{type}/{record}`, that of the organization `GET /history`), `Models/Concerns/HasLifecycle`, `Models/Concerns/HasTranslations` + `Http/Requests/Concerns/ValidatesTranslations` (catalogue text in every language), `Enums/Lifecycle`, `Exceptions/Lifecycle`, `Console/Commands/Lifecycle` (partitions, maintenance override), `Http/Middleware/LifecycleContext`, `Providers/LifecycleServiceProvider`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `RequestContext` | `Services/RequestContext` (device detection, IP city lookup), `Console/Commands/RequestContext`, `Http/Middleware/RequestContext`, `Providers/RequestContextServiceProvider`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |

`Lifecycle` and `RequestContext` are used by every domain: the status / is_active
/ is_deleted standard and the who / when / device / place trail.

### Domains

Each business area uses one subfolder name everywhere. Planned names:

| Domain           | Owns                                                    | Phase |
| ---------------- | ------------------------------------------------------- | ----- |
| `Identity`       | users, login, sessions, MFA, devices                    | 4     |
| `Tenancy`        | organization and building context, grants               | 4     |
| `Organizations`  | organization profiles                                   | 4     |
| `Subscriptions`  | SaaS plans, features, building subscriptions            | 5     |
| `Buildings`      | buildings, flats, ownership, vendor assignments, occupancies, pipeline zones, setup tasks | 6     |
| `Customers`      | customers, occupancy                                    | 6     |
| `SystemSetup`    | setup areas, pipeline zones, setup tasks                | 6     |
| `Metering`       | meters, readings, approvals, handovers                  | 7     |
| `Supply`         | gas supply receipts                                     | 7     |
| `Tariffs`        | vendor tariff versions, charge rules, tariff resolution | 8     |
| `Billing`        | billing cycles, invoices, credit notes, disputes        | 8     |
| `Installations`  | installation agreements, EMI                            | 8     |
| `Ledger`         | double-entry journals, financial transactions           | 9     |
| `Payments`       | payments, allocations, refunds                          | 9     |
| `Integrations`   | gateway and SMS drivers, webhooks, outbox               | 10    |
| `CustomerPortal` | guest links, OTP                                        | 10    |
| `Notifications`  | templates, delivery                                     | 10    |
| `Reporting`      | statements, cashbook, trial balance                     | 11    |
| `Audit`          | audit trail screens                                     | 11    |

### Auto-discovery

Laravel finds these by name, so no registration code is needed:

- policies: `App\Models\Billing\Invoice` → `App\Policies\Billing\InvoicePolicy`
- factories: `App\Models\Billing\Invoice` → `Database\Factories\Billing\InvoiceFactory`
- commands: every command in `app/Console/Commands`, including subfolders

Generators accept the subfolder: `php artisan make:model Billing/Invoice`,
`make:policy Billing/InvoicePolicy --model=Billing/Invoice`,
`make:controller Billing/InvoiceController`.

## Where does it go?

| I am adding...                            | Put it in                                                                                                                                                     |
| ----------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| a table                                   | `database/migrations/`, ending with `LifecycleSchema::attach()`                                                                                               |
| a model                                   | `app/Models/<Domain>/` with `HasLifecycle` (+ `HasPublicId` if the table has `public_id`)                                                                     |
| a business operation (create, approve)    | `app/Actions/<Domain>/<Verb><Noun>.php`                                                                                                                       |
| a page or endpoint                        | controller + form request under `<Domain>/`, route in `routes/web/<domain>.php`                                                                               |
| a list endpoint (search, filter, sort)    | a form request extending `App\Http\Requests\TableRequest` that allow-lists its columns                                                                        |
| a list over a database lookup             | a read-only model (`IsReadOnly`) whose query is `fromRaw('lookup() as <its $table>')`                                                                         |
| a permission check                        | the model's policy in `app/Policies/<Domain>/`                                                                                                                |
| background work                           | a job in `app/Jobs/<Domain>/`                                                                                                                                 |
| a scheduled task                          | `routes/console.php`, inside the licensed group unless it protects data                                                                                       |
| an artisan command                        | `app/Console/Commands/<Domain>/`                                                                                                                              |
| HTTP middleware                           | `app/Http/Middleware/`, registered in `bootstrap/app.php`                                                                                                     |
| an event listener                         | `app/Listeners/<Domain>/` (found automatically by its `handle()` type hint)                                                                                   |
| a status                                  | an enum case in `app/Enums/<Domain>/` and a row in `status_definitions` (its migration)                                                                       |
| a permission or system role               | a row in a migration (every environment needs it); demo data in `DemoSeeder` (local only)                                                                     |
| a setting                                 | a `config/` file; secrets only through `.env`                                                                                                                 |
| a UI translation                          | the same key in `frontend/src/locales/bn.json` and `en.json` (checked by `npm run check`)                                                                     |
| a server message (API, validation, email) | the same key in `lang/en/*.php` and `lang/bn/*.php` (checked by `ServerMessagesTest`); an English sentence used with `__()` gets its Bangla in `lang/bn.json` |
| a test                                    | `tests/Feature/<Domain>/` or `tests/Unit/<Domain>/`                                                                                                           |

## Request flow

```text
Route → middleware → Controller → FormRequest → Policy → Action → Model(s) → PostgreSQL
```

- API controllers, jobs and commands use the same domain actions.
- An action is a plain class with a `handle()` method. It owns the transaction
  and receives validated input (the form request's data, or a data object).
- PostgreSQL enforces the hard rules as well: lifecycle triggers, constraints,
  row-level security. The app maps its refusals to clear errors (422).
- One domain does not reach into another domain's internals. It calls the
  other domain's actions or reacts to its events.

Every request first passes `AssignRequestId` (global): one UUID per request in
the `X-Request-Id` response header, in Laravel's `Context` (so in every log line
and queued job) and in `data_change_logs.request_id`. The web middleware group
then runs, in order: Laravel's defaults,
`SetLocale`, `EnsureLicensed`,
`RequestContext`, `TrackAccessSession`, `LifecycleContext` (one database
transaction per request), then inside that transaction
`ResolveOrganizationContext`, `SetPostgresTenantContext` and
`ResolveBuildingContext`.

Each signed-in request works in one organization (design 01 §12.4, V7.29):
the one the user chose with `PUT /api/v1/tenancy/organization` (kept in the
Laravel session, `Services/Tenancy/TenantChoice`) while they hold an active,
switched-on membership of it and it is available; otherwise their only such
organization; otherwise none (row-level security then shows no tenant rows).
A client never names its organization per request, and every request checks
the choice again, so a revoked membership ends it at once. A member of
several organizations who has chosen none and opens a page that needs a
permission is asked to choose (`/choose-workspace`, then on to the page)
instead of a 403 (D71-4).
`SetPostgresTenantContext` sets `app.organization_id` and moves the access
session into the organization. A building chosen with
`PUT /api/v1/tenancy/building` stays only while the organization may access it
(its own, or an active grant in force today) and the user holds a permission
there (an organization role, or a building role in that building;
`BuildingPolicy`); without one the request covers all of the organization's
buildings. `GET /api/v1/tenancy/buildings` lists the buildings the user may
choose (the topbar), and `GET /api/v1/tenancy/context` shows both
(`Services/Tenancy/TenantContext`, the request's checked context).

Organizations (`/api/v1/organizations`): the list shows the organizations a
user created (the platform super admin's own) or is invited to or works in
(`Organization::listedFor()`), never another tenant's. The super admin creates
an organization and invites its first admin in one request
(`Actions/Organizations/CreateOrganization`, `admin_email`; the database lends
the invitation codes only while the organization has no admin, D65-2). Its
profile is edited only as the request's organization (`organization.update`).

People join an organization by invitation (D64-1, D65):
`POST /api/v1/tenancy/memberships` (email, optional name, organization role
codes; `membership.invite`, and `membership.assign_role` for roles) makes an
unknown email an invited user with an unusable password, adds an invited
membership (its inviter from the request) and emails a signed link
(`Services/Tenancy/InvitationLink`, seven days, relative signature) to the Vue
page `/invitations/{membership}?user=…&expires=…&signature=…`. The page asks
`GET /api/v1/invitations/{membership}` with the same query (read as the
invited user before sign-in) and accepts with `PUT`: a new user sends a name
and a password (the link proves the email) and is signed in; an existing user
signs in first. Accepting is the invitee's own step (`invited` → `active`).
The Vue page is `pages/auth/AcceptInvitation.vue` (a public route).
Inviting again while invited sends a new link
(`POST /api/v1/tenancy/memberships/{membership}/invitation` too); a removed
member is invited again on the same membership (`revoked` → `invited`,
V7.33); an active or suspended member is not invited.

The members of the request's organization (Users & Roles):
`GET /api/v1/tenancy/memberships` (`membership.view`; searched by name and
email, filtered by status) with their roles, `PUT …/memberships/{id}`
`{status}` (`membership.update`; the database allows only the membership
transitions) and `PUT …/memberships/{id}/roles` `{roles}`
(`membership.assign_role`, organization roles), never one's own membership
(`Actions/Tenancy/ManageMembership`). `GET /api/v1/roles?scope=` lists the
role catalogue (`role.view`, `Models/Authorization/Role`, read-only).

Building access (Tenancy & Building Access, V7.34): the grants an
organization gave (its buildings) or received,
`GET /api/v1/tenancy/access-grants` (`building_access.view`; the other side
named by the database lookup `access_grant_partner()`, D67), a new grant of an
own building to the organization of a public id
(`POST`, `building_access.grant`; `organization_id_for_public_id()`; an
overlapping running grant, an unknown or the own organization answer on the
fields) and revoking it (`PUT …/access-grants/{grant}` `{status: revoked}`,
`building_access.revoke`, owner only, final: a new grant is a new row)
(`Actions/Tenancy/ManageBuildingAccess`, `Models/Tenancy/BuildingAccessGrant`).
Where the organization's own people work: `GET /api/v1/tenancy/building-memberships`
(`building_membership.view`; in the chosen building, or all of them),
`POST` places an active member in a building the organization may access with
building roles (`building_membership.assign` in that building; an ended
placement is reused), `PUT …/{id}` `{roles}` changes the roles and `DELETE …/{id}`
ends it (`revoked`, until now; also after the member left)
(`Actions/Tenancy/ManageBuildingMembership`, `Models/Tenancy/BuildingMembership`).
The place dialog picks from `GET /api/v1/tenancy/placement-candidates`
(`building_membership.assign` in the context: the organization's active
members by name and email only) and the building roles of `GET /api/v1/roles?scope=building`
(`role.view`, or `building_membership.assign`), so a building manager
places people without `membership.view` (D71-3). When a grant is revoked or
expires, the database ends the grantee's placements in that building unless
another running grant covers it (V7.35, D71-2): a new grant never brings old
building roles back.
Another organization's people are out of reach, in the database too (D68-1).
`GET /api/v1/tenancy/buildings` says `owned` for the organization's own buildings.

Platform staff holding `platform.organization_switch` switch into one
organization with `PUT /api/v1/tenancy/platform-switch` and leave with
`DELETE`: the database lookup `platform_switch_organization_id()` allows it, entering and
leaving are written to that organization's `audit_logs` (with IP and user
agent), and every request checks the switch again; a switch the lookup no
longer allows ends and is forgotten. Choosing an own organization ends a
switch. Still one organization at a time, never a cross-tenant read, and
inside staff only read (only view codes and the platform's own count).

Platform staff holding `platform.organization_directory` find every
organization without switching (D73-4, V7.39): `GET
/api/v1/platform/organizations` (search by name and code, filter by type and
status, sort by name, code, creation, members, buildings; `summary` beside the
page: organizations by status, working members and owned buildings of the
whole directory) and `GET /api/v1/platform/organizations/{public id}/buildings`
(an organization's own buildings with the running subscription and plan; an
organization outside the directory is 404; any public id, not only a ULID).
Both read the integrity lookups `platform_organization_directory()` and
`platform_organization_buildings()` through the read-only models
`OrganizationDirectoryEntry::listing()` and `OrganizationDirectoryBuilding::of()`
(`Models/Concerns/IsReadOnly`: save and delete throw), so no tenant row is
opened; the request's `authorize()` asks the Gate for the code, and the
directory stays open while switched in (`platform.*` is kept there).

The plan catalogue (Phase 5D-1, D75): `GET /api/v1/plans` and
`/plans/{code}` give plans with their versions (by interval, newest first) and
features to any signed-in user; drafts and the default feature templates only
with `platform.catalogue.manage`, each version's and plan's
`running_subscriptions` only with `platform.subscription.view`
(`SaasPlan::catalogueFor($user)`, the same rule as row-level security, V7.40).
`GET /api/v1/features` lists the feature catalogue. Writes need
`platform.catalogue.manage`: `POST /plans` (a draft with a template row per
feature), `PUT /plans/{code}` (names), `/status` (draft → active → retired;
retiring waits for the offered versions), `/templates` (until retired).
`POST /plans/{code}/versions` opens a draft (D75-5): the offered version of the
interval ends the day before, the number is above every version of the
interval (hidden ones too), and features come from the template, a given
version or by default the latest one. `PUT …/versions/{id}` changes a draft
(price, currency, trial days, start — moving the followed version's end —
features), `DELETE` discards it (the followed version runs on), `/status` offers
or retires it (subscribers keep their price). Every version answer is the whole
plan. The checks in `Actions/Subscriptions` answer in the user's language
(`lang/*/subscriptions.php`); the database rules of V7.36/V7.40 stay the
second layer. Catalogue text is `{"en": …, "bn": …}` on both sides
(`HasTranslations::translated()` / `setTranslated()`, `ValidatesTranslations`).

Building subscriptions (Phase 5D-3, D77): the platform sees no building row
outside an organization context, so `BuildingSubscription::forPlatform()` joins
the subscriptions (under their own row-level security) to the integrity lookup
`platform_subscription_buildings()` (V7.41), which names each building and its
owner for `platform.subscription.view`/`.manage` only;
`BuildingSubscription::ofOrganization($id)` joins the organization's own
buildings (never granted ones). `GET /api/v1/platform/subscriptions` (no
context; `summary.statuses` counts the whole platform; one building's history
is `filter[building]=<public id>`) and `GET /api/v1/subscriptions` (the context
organization, `subscription.view`) share `BuildingSubscriptionResource`; the
owner is only in the platform's answer. `Policies/Subscriptions/BuildingSubscriptionPolicy`:
`viewAny` (owner, in context), `viewPlatform` and `manage`. Writes
(`platform.subscription.manage`, `Actions/Subscriptions/ManageSubscriptions`;
the building comes from the read-only `Models/Subscriptions/SubscriptionBuilding`
over the lookup): `POST /platform/subscriptions` {building, plan_version_id,
skip_trial} starts a trial for the version's trial days or one active period;
`PUT …/{id}/status` moves by hand along the catalogue's transitions (D75-2: a
trial becoming active starts its period, grace needs `grace_ends_at`, back to
active drops it; cancel/end times are the database's); `PUT …/{id}/renewal`
{cancel_at_period_end}; `POST …/{id}/plan-change` {plan_version_id} cancels and
starts the new version active now in one transaction (D75-3). Dates are moved
on the building's calendar and written back in the app's timezone (timestamps
are written without their offset). Every answer is the platform listing's row.

SaaS invoices (Phase 5E, V7.37): `SaasInvoice::forPlatform()` and
`::ofOrganization($id)` join the invoice to its subscription, building (the
lookup for the platform, the own `buildings` for an owner), plan and
`cross join lateral saas_invoice_balance(saas_invoices.id)`, so a listing
gives, searches and sorts `paid` and `due` (a void invoice owes nothing).
`GET /api/v1/platform/saas-invoices`
(`platform.subscription.view`, no context) and `GET /api/v1/saas-invoices`
(context organization, `subscription.view`) answer with `summary`
{statuses, outstanding per currency of the open invoices} over all the
reader may see; `GET …/{invoice}` adds the payments (404 otherwise). Reading
uses `BuildingSubscriptionPolicy` (the same permissions read invoices).
Writes (`platform.subscription.manage`, `Actions/Subscriptions/ManageSaasInvoices`):
`POST /platform/saas-invoices` {subscription_id, subtotal, tax_total, due_on}
numbers `SAAS-<year>-<0001>` under an advisory transaction lock, in the plan's
currency, due at the end of the day on the building's calendar; `PUT …/{invoice}/status`
{void with a reason (nothing paid; pending payments fail first) | overdue (something
owed)}; `POST …/{invoice}/payments` {amount ≤ due, method, status succeeded|pending,
provider_reference, paid_at}; `PUT …/{invoice}/payments/{payment}/status`
{succeeded | failed | refunded with a reason}. Every payment change moves the
invoice to the status its balance gives in the same transaction (`settle()`:
paid when nothing is due, overdue stays overdue, else partially paid or
issued); the answer is always the invoice with its payments. No drafts: an
issued invoice is fixed, so a wrong one is voided and issued again.

Authorization (design 01 §12.2, V7.30, D62): `permissions.code` is the
capability key and `role_permissions` (seeded by migration, read-only at
runtime) maps roles to codes. A user holds the union of their roles: active
platform roles, roles in the context organization and, in a building, their
building roles there (no inheritance). `Services/Authorization/Permissions`
reads these codes once per request from `app_current_user_permissions()`, the
lookup the database's permission rule asks too, so both agree. A permission
may name a bootstrap code (`permissions.bootstrap_permission_code`): while no
invited or active member of the context organization holds it, a holder of
the bootstrap code holds it there too. So the platform super admin
(`organization.create`) invites the first admin of an organization without one,
and holds nothing there once an admin is invited (V7.32, D65). Every code (two parts or more,
`platform.catalogue.manage`) is a Gate ability (`$user->can('membership.invite')`,
`$user->can('building_membership.assign', $building)`), answered for the
request's user only. A policy per model adds the record check: the record
belongs to the request's organization, so another organization's record is out
of reach whatever the user holds there. `GET /api/v1/me` gives the user, the
organizations they may work in, their platform roles, the codes of the
request's context, the plan features of that context (`features`) and that
context, for the app shell's navigation; the server checks every action again.

A module's routes also need its feature: `->middleware('feature:module.billing')`
(several codes, comma separated, all needed). `Services/Subscriptions/Entitlements`
answers it from `building_features()`, the lookup the database's
`requireFeature()` rule asks: the context building's features, or without a
building those of any building the user works in (an organization role, or a
building role there); outside an organization none. A license that names
features allows only those switched on; one that names none leaves the plan to
decide. Refused: 403 `{message, reason: "feature_unavailable", feature}`. The
database rule still checks every write against its row's building. Every API route is listed with its access in
`tests/Feature/Security/CrossTenantAccessTest.php`; a new route is added there
once reviewed.

Each sign-in is an access session (`access_sessions`): started by the Login
event with the device, IP place and consented GPS fix, its id kept in the
Laravel session, set as `app.session_id` on every request of that sign-in (the
change stamps and trail point at it), `last_seen_at` touched at most once a
minute, ended by sign-out. A sign-in from the remember-me cookie is a new
session with the login method `token`. A session that is no longer open
(revoked, ended by a two-factor reset) signs its next request out
(`TrackAccessSession`, before `auth` in the middleware priority). The Profile
page lists the user's own open sessions (`GET /api/v1/me/sessions`, this one
first) and devices (`GET /api/v1/me/devices`) and signs out elsewhere
(`DELETE …/sessions/{id}`, `DELETE …/devices/{uuid}` revokes the device and
its sessions; `Actions/Identity/RevokeAccess`), renewing the remember-me
token; the current session and device are left to sign-out. A password is
changed with the current one (`PUT /api/v1/auth/user/password`, Fortify,
`UpdateUserPassword`), which signs every other session out; a reset by email
signs them all out (`RevokeAccess::otherSessions()`, D71-1). Only its user writes a session; the
organization's sessions are visible to a holder of `membership.view` there
(V7.32, D65). An ended session is final (V7.38: `active → ended / expired /
revoked`, end and reason written once, matching the status). Idle sessions
expire: `identity:expire-idle-sessions` runs every five minutes (also when
the license is locked) through `Services/Identity/IdleSessions`, the one
place that reads the idle time (`config/identity.php`,
`identity.idle_session_minutes`, default the session lifetime, at least 15),
and the database task `expire_idle_access_sessions(idle)`; the next request
of an ended session signs out only its own device (`logoutCurrentDevice()`,
D74). The Active users page reads `GET /api/v1/tenancy/active-sessions`
(`ActiveSessionTableRequest`: search by name, email, city; filter by client
and device kind; sort by name, last seen, sign-in) and
`/tenancy/active-session-counts` (`AccessSessionPolicy::viewAny`,
`membership.view` in the context organization; online = seen within
`AccessSession::ONLINE_MINUTES`).

The app registers each install once with `PUT /api/v1/devices/{uuid}` (the
UUID it keeps and sends as `X-Device-Id`): one `user_devices` row per user and
device, kind / OS / browser from the user agent, a revoked device never comes
back (the app starts over with a new UUID). A sign-in that names a registered device
in `X-Device-Id`, or registers one right after signing in, belongs to it
(`access_sessions.user_device_id`), and every request of that sign-in sets
`app.device_id`.

A forgotten password goes through Fortify's JSON routes
`/api/v1/auth/forgot-password` and `reset-password`: the answer is the same for
every email, the link always opens the Vue page `/reset-password/{token}` on
`APP_URL` (never the request's host; production also refuses a request for
another host; pages `pages/auth/ForgotPassword.vue` and `ResetPassword.vue`), and the new password and remember token are written as the user
(`ResetUserPassword`, `FinishPasswordReset`). Both routes work while the
license is locked.

A signed-in user asks for the verification email with
`POST /api/v1/auth/email/verification-notification` (also while locked); its
signed link (`/api/v1/auth/email/verify/{id}/{hash}`) is opened in a browser,
so it redirects: to `/?verified=1`, or a guest to the sign-in page `/login`.
Nothing requires a verified email yet; the `verified` middleware would need
`User` to implement `MustVerifyEmail`.

Two-factor sign-in (D63, V7.31) is Fortify's TOTP with recovery codes. A user
turns it on with a recent password confirmation
(`POST /api/v1/auth/user/confirm-password`; without it the settings answer 423
with the reason `password_confirmation_required`, `RequireRecentPassword`):
`POST user/two-factor-authentication` makes the secret and eight recovery
codes, `GET user/two-factor-qr-code` / `user/two-factor-secret-key` show it,
and `POST user/confirmed-two-factor-authentication` with a first code switches
it on (five wrong codes a minute, `ConfirmTwoFactorEnrolment`). A new secret
on request (`force`) waits for its own first code. Signing in with two-factor
answers `{"two_factor": true}` after the password and the user sends
`POST /api/v1/auth/two-factor-challenge` with a `code` or a `recovery_code`
(five a minute per pending sign-in). Between the two steps nobody is signed
in, so the challenge reads its pending user through the row-level security
provider (`TwoFactorChallengeRequest`) and removes a used recovery code as the
user (`UseRecoveryCode`): it never works again and the count stays true. The
access session records the second factor (`mfa_method`); switching two-factor
on or off renews the remember-me token; its events (on, off, new recovery
codes, a recovery code used, a failed challenge) are audit entries of the user
without an organization (`RecordTwoFactorAudit`; a wrong code is answered,
not thrown, so the entry is kept). Roles marked `roles.requires_mfa` (platform
super admin, organization admin) require it (`Services/Identity/TwoFactorRequirement`
asks `app_current_user_requires_mfa()`): until it is on, such a user reaches
only the routes in `RequireTwoFactorEnrolment::OPEN_ROUTES` (setup, current
user, sign-out, language, statuses, device, email verification) and every
other API route answers 403 with the reason `two_factor_required`; such a user
cannot turn it off. `GET /api/v1/me` says `mfa_enabled`, `mfa_required` and
`recovery_codes_left`. The challenge, password confirmation and enrolment work
while the license is locked. A test acting over HTTP as an admin uses
`User::factory()->withTwoFactor()`.

A user who lost the authenticator and every recovery code is reset by the
platform super admin (`platform.two_factor_reset`, D64-3, D65-5):
`POST /api/v1/users/{public_id}/two-factor-reset` with a recent password and
a written reason, for a user they created or a member of the organization
they are switched into (`UserPolicy`; anyone else gets the answer of an
unknown user). `Actions/Identity/ResetTwoFactor` writes as that user (an
account changes only by its own user): two-factor cleared, remember-me token
renewed, every open access session revoked; the audit entry `mfa.reset` keeps
the reason. A locked-out super admin is reset on an operator machine with
`php artisan identity:reset-two-factor {email} --reason=...`, which hands the
same statements to the logged maintenance override (`gasflow:maintenance`,
preview and typed confirmation).

The first platform super admin of a new installation is made on an operator
machine with `php artisan identity:create-super-admin {email} --name=...`
(D70, `Actions/Identity/CreateFirstSuperAdmin`): as the owner, only while no
active super admin exists; within one transaction `users` and
`platform_user_roles` lose FORCE for the write and get it back; the audit
entry is the new user's own; a password reset link replaces a password. Every
other platform user comes from that super admin.

### Logging

- Every log channel has the `RedactSensitiveData` tap (`app/Logging`). Values
  under keys such as password, token, secret, api key, authorization, OTP, PIN
  or card number become `[redacted]`, at any depth. Never put a secret into the
  message text itself. A test fails when a channel lacks the tap.
- Development writes `storage/logs/laravel.log` (`LOG_STACK=single`). Production
  on Docker uses `LOG_STACK=json`: one JSON object per line on stderr.
- Laravel's `Context` adds `request_id` to every line, and queued jobs carry it.

### Health check

`GET /up` is Laravel's own health route (for load balancers and uptime
monitors). `app/Listeners/Health/CheckServices` adds PostgreSQL and Redis to it:
200 `up` only when both answer, otherwise 500 `down`, without showing the
error. A new must-have service gets its check in that listener. A locked
license does not count as unhealthy.

## When to add a layer

| Layer                      | Add it when                                                                                                |
| -------------------------- | ---------------------------------------------------------------------------------------------------------- |
| `Services/<Domain>` class  | logic is shared by several actions or is complex enough to test alone (tariff resolution, journal posting) |
| `Queries/<Domain>` class   | a read is too big for a model scope, or is reused (report, paginated list with filters)                    |
| data object                | an action has many inputs or is called from several entry points (web, API, job)                           |
| interface + implementation | there really are several implementations (payment gateways, SMS drivers, GeoIP locator)                    |

Plain Eloquent through models and scopes is the default. There is no
repository per model: it doubles the files and hides Laravel features without
adding safety, because PostgreSQL already enforces the rules.

## Database

Tables that are referred to from outside (users, organizations, buildings,
customers, invoices, payments, financial transactions, licenses) have a BIGINT
`id` for joins and foreign keys and a ULID `public_id` (`CHAR(26)`). Their models
use `HasPublicId`: URLs, API responses, exports and links show only `public_id`,
and it never changes once saved.

- All migrations live in `database/migrations/`, in the dependency order of the
  design (foundation and lifecycle first, row-level security last).
- They run as the owner role (`make migrate`); the app runs as `gasflow_app`.
- Infrastructure SQL (functions, triggers, partitions, RLS) is written in the
  migration with `DB::unprepared()`. Plain tables use the schema builder.
- Every domain table ends with `LifecycleSchema::attach()`.
- Functions and views are created with `CREATE OR REPLACE`: `migrate:fresh`
  keeps functions, so a plain `CREATE FUNCTION` fails on the next rebuild
  (`tests/Architecture/MigrationsTest.php`).
- Status codes (with Bangla labels) and redacted columns are inserted by the
  same migration that creates the table, because rows cannot be written
  without them.
- Timestamps keep microseconds (`Schema::defaultTimePrecision(null)` in
  `AppServiceProvider`), matching the design's `TIMESTAMPTZ`.
- Migration groups so far: 1 lifecycle foundation (`2026_11_13_*`), 2 identity
  (`2026_11_14_000001`: users, sessions, password reset tokens, Sanctum tokens;
  it replaces Laravel's default users migration), 3 organizations and access
  (`2026_11_14_000002` supported locales and `users.locale`, `000003`
  organizations, memberships, roles, permissions and the role-scope triggers,
  `000004` user devices, access sessions and the live user count views), 4
  buildings (`000005` buildings, ownership history and gas vendor
  assignments, `000006` building access grants, building memberships and
  their roles, with the triggers that refuse a wrong-scope role or a member
  without tenant or grant), 5 catalogues (`000007` features, meter types,
  payment methods and integration providers, seeded with Bangla names), 6
  subscriptions (`000008` SaaS packages, versions, features and the default
  feature set of each package, `000009` building subscriptions, SaaS invoices
  and SaaS payments, `000010` SaaS invoice total check and frozen amounts), 7
  flats and customers (`000011` flats, customers and flat occupancies,
  `000012` attachments and the ownership evidence FK), 8 metering (`000013`
  meters, meter assignments, billed occupancy per meter and meter events,
  `000014` reading periods, meter readings, revisions and approvals, with
  their enforced status transitions), then fixes from the owner's review of
  groups 7 and 8 (`000015` the shared building access check, `000016`
  occupants only from organizations with access to the building, `000017`
  every attachment has an owner organization or building, `000018` meter
  assignments and readings carry their building, checked by composite keys,
  `000019` the closed-parent guard, `000020` readings frozen once their
  period is approved, locked or cancelled), 9 tariffs and reconciliation (`000021` tariff
  versions and building charge rules, `000022` meter reconciliations, `000023`
  the frozen-columns guard, `000024` approved tariffs frozen and started inside
  their vendor assignment, `000025` reconciliation checks, review transitions and
  freeze, `000026` percentage charges at most 100,
  `000027` ended gas vendor assignments also in the overlap check, `000028`
  the tariff timeline functions, `000029` the gas supply change register, `000030` charge quantities with six
  decimals, `000031` splitting a charge by meter readings), 10 billing
  (`2026_11_15_000032` billing cycles and invoices, tied to their building's
  reading period, cycle and flat, `000033` invoice totals and frozen billed
  fields after draft, `000034` invoice lines: one gas line per rate segment
  with its tariff, days and split method, frozen with their invoice, `000035`
  credit notes and billing disputes, `000036` retroactive rate differences
  per issued gas line and tariff version), then the owner's group 10
  decisions (V7.19, D46): `000037` the generic parent and children status
  rules, `000038` billing cycle rules: calculate only from an approved
  period, no new invoices once approved, cancel only with void invoices,
  `000039` an invoice's billing mode is its cycle's and its customer is the
  billed occupant or of an organization with access to the building,
  `000040` an invoice leaves draft only when its amounts are the sums of its
  lines (`invoice_line_totals()`), `000041` a line's rate is approved and
  covers its days, a gas line stays inside its cycle, and a retro line
  corrects an issued gas line of the same flat and vendor, `000042` credit
  notes only on issued invoices, frozen once decided, never more than the
  invoice total, `000043` retro adjustments tied to an issued gas line of
  their building and to their settlement, frozen once decided, `000044` a
  dispute is raised by the invoice's own customer. 11 payments
  (`2026_11_16_000045` payments, by a method of the catalogue, with an
  (id, building) key for the rows that must stay in their building, and
  payment attempts, unique per idempotency key and per provider transaction),
  `000046` payment allocations, tied to the payment's and the invoice's
  building by composite keys, and refunds with their enforced transitions),
  then the owner's group 11 decisions (V7.20, D47): `000047` columns frozen
  from the first write, `000048` who collects a payment: its billing mode
  and collector (a gas vendor of the building for authorized billing, the
  building's owner for its internal cost allocation), and a customer of an
  organization with access to the building, `000049` an allocation keeps
  the customer, billing mode, collector (`invoice_payee_organization_id()`)
  and currency of its payment and invoice, is frozen once written and is
  undone only by reversing it, `000050` the generic status rules: active
  allocations need an issued (or partially paid, overdue) invoice and a
  succeeded payment, refunds a succeeded payment, no new attempt once the
  payment is decided, and a payment is reversed or refunded only after its
  allocations are reversed, `000051` `payment_balance()` and
  `invoice_balance()`: a payment never gives more than it has, an invoice is
  never settled beyond its total, an invoice's status says what its balance
  says (checked again at COMMIT), a payment is refunded only when all of it
  was given back, and a paid invoice may go back after a reversal, `000052`
  payment attempts for their payment's amount and currency, with enforced
  transitions, and frozen once decided, `000053` a received payment and a
  decided refund keep their facts (a received payment has its receive time,
  a completed refund its processing time). 12 ledger (`000054` each
  organization's accounts and its double-entry journals and lines: one side
  per line, the journal's organization and currency, balanced at COMMIT,
  immutable once posted, reversed by a new journal, `000055` the financial
  transaction register (one per posted journal, never changed) and the
  `ledger_posted_lines` view, the only source for accounting reports), then
  the owner's group 12 decisions (V7.21, D49): `000056` books only in
  buildings the organization may access, posting time required, accounts
  frozen once written, a hidden journal never keeps a visible transaction,
  `000057` a transaction is in the books of whoever collects its payment or
  invoice, has their customer, and names the records its type needs,
  `000058` a reversal journal (source `journal_reversal`) reverses one posted
  journal of its organization and mirrors its lines; its transaction names
  the reversed one. Then the billing schedule (V7.22, D48):
  `2026_11_19_000059` building billing settings, one timeline per building
  and stream, with `billing_period_bounds()`, `000060` billing cycles follow
  their setting exactly and never overlap within a stream, and the timeline
  never changes under existing cycles, `000061` reading periods never overlap
  and close their cycle. 13 installations, portal, gateways, setup, gas
  supply and licensing (`000062` installation agreements and their
  installments, `000063` portal access policies and guest invoice links,
  `000064` payment and SMS gateway configurations and the gateway of a
  payment attempt, `000065` setup areas, pipeline zones and building setup
  tasks, `000066` gas supply receipts, `000067` installation statuses left to
  the status registry, `000068` license signing keys, licenses, activations,
  check-ins and the installation's own license), then the owner's group 13
  decisions (V7.23, D50): `000069` the generic rule that freezes chosen child
  columns once the parent is closed, `000070` installations inside their
  building, `000071` installment schedules and statuses in step with their
  agreement, `000072` guest links only for issued invoices and only while
  active, `000073` attempts only through the collector's active gateway of
  the right provider kind, `000074` setup tasks for the building's own people
  (`user_can_access_building()`), `000075` gas supply receipts true to what
  was bought, `000076` licenses used only as they were signed. 14
  notifications, audit and provider events (`000077` notification templates,
  notifications, audit logs and idempotency keys, `000078` webhook inbox,
  integration outbox and delivery attempts), then the owner's group 14
  decisions (V7.24, D51): `000079` the generic write-once rule, `000080` the
  audit log append-only and inside its tenant, `000081` notifications to
  their recipients, templates and statuses, `000082` idempotency keys true to
  their first request and response, `000083` webhook events kept as received
  and processed only when verified, `000084` outbox events and delivery
  attempts kept as they happened. 15 row-level security (V7.25, D52):
  `000085` integrity checks run as `gasflow_integrity`, `000086` the
  design's 52 policies, `000087` policies for the building tables the design
  left open, memberships and their roles, and user devices. 16 seed data
  (V7.26, D53): `000088` the permissions the status transitions name and a
  foreign key to them, `000089` the actor roles, `000090` one Bangla label
  per status code. Identity under row-level security (V7.27, D59):
  `000091` emails in lower case, `000092` the integrity lookups for sign-in
  and platform staff, `000093` policies on users, organizations and platform
  roles, `000094` rows without an organization belong to their user (V7.28,
  D60). Tenancy (V7.29, D61): `000095` an access session only in an
  organization its user works in, `000096` the generic done-by rule,
  `000097` audit actors from the request, `000098` the staff switch lookup,
  `000099` organizations visible to invited and active members only,
  `000100` the free-text membership role dropped. Role-based access (V7.30,
  D62): `000101` the RBAC catalogue read-only at runtime, `000102` the Phase 4
  permissions and the role matrix, `000103` the permission lookup and the
  generic permission rule, `000104` permissions for membership and building
  access writes. Two-factor (V7.31, D63): `000105`–`000108`. Phase 4E
  (V7.32, D65): `000109` users changed only by themselves (generic
  `ownRowOnly()`), `000110` access sessions written by their user, `000111`
  the invitee's own step (generic `ownTransition()`, membership transitions),
  `000112` the super admin's first-admin bootstrap
  (`permissions.bootstrap_permission_code`), `000113` the two-factor reset
  permission and inviters from the request; (V7.33, D66) `000114` the
  grantee lookup `organization_id_for_public_id()`, the super admin's
  `membership.view` and re-invitation of a removed member; (V7.34, D67–D69)
  `000115` the grant partner lookup `access_grant_partner()`, `000116`
  building memberships and their roles only in their membership's
  organization, `000117` a grant fixed once given (transitions, frozen
  columns, no overlap), `000118` grantors from the request and no grant to
  oneself, `000119` ending a placement after its member left. Phase 4F
  (V7.35, D71–D72): `000120` a write made inside another trigger is left to
  the rule that made it, `000121` a grant that ends ends its grantee's
  placements in that building. Phase 5A (V7.36, D73): `000122` the
  `platform.catalogue.manage` permission, `000123` the status catalogue
  read-only at runtime, `000124` hiding a row checked as the caller's delete,
  `000125` the catalogues guarded by their permission (codes frozen;
  features and providers only reworded or switched off), `000126` the
  generic `requireChildren()`, `000127` plans and versions fixed once
  offered. Phase 5B (V7.37, D73): `000128` the subscription permissions,
  `000129` SaaS records read by the building owner and the platform, written
  by the platform only, `000130` one running subscription per building on an
  offered plan, `000131` SaaS invoices for a running subscription in its
  plan's currency, `000132` SaaS payments that settle their invoice
  (`saas_invoice_balance()`, status checked at COMMIT), `000133` the
  entitlement lookup `building_features()` / `building_has_feature()` and the
  generic `requireFeature()`. Phase 5C (V7.38, D73-5, D74): `000134` ended
  access sessions stay ended, `000135` the integrity task
  `adopt_integrity_task()` and the idle sweep
  `expire_idle_access_sessions(idle)`. Phase 5D-0 (V7.40, D75): `000138` the
  generic `stampWhenStatus()`, `000139` subscription dates match the status
  (trial within the version's trial days, period = the plan's interval on the
  building's calendar, cancel/end times stamped and written once), `000140`
  plan versions numbered upwards and never ended before a subscriber's start,
  `000141` new subscriptions only for active organizations, `000142` a
  retired plan's templates frozen, `000143` the plan catalogue under
  row-level security (not-draft plans and versions for any signed-in user,
  drafts and templates for `platform.catalogue.manage`; listed in
  `Tests\Support\RowLevelSecurity::CATALOGUE_POLICIES`, outside the
  two-tenant checks). Phase 6A (V7.44, D81): `000147` the building, flat,
  customer, occupancy, ownership and setup permissions with their matrix,
  `000148` a permission that counts from any building, `000149` the generic
  `requireBuildingAccess()`, `000150` these rules, the fixed parents and
  `module.system_setup` on the eight tables. Tests that write them as the
  runtime role need a user with the role; on the operator's connection use
  `operatorBuilding()`.
- Data every environment needs (statuses, catalogues, permissions, system
  roles) is seeded by a migration. Laravel seeders are for development and
  demo data only, and they write tenant rows in each organization's context
  (no bypass): `database/seeders/DemoSeeder.php` (refused outside local and
  testing; `make demo` = fresh database + seed) makes its super admin with
  `CreateFirstSuperAdmin` and writes the rest as the real users with the
  application's actions (owner and vendor organizations, joined staff,
  buildings, a grant, placements; as the super admin the four packages
  offered monthly and yearly at `DemoSeeder::PLAN_PRICES` from the month's
  first day, Padma Tower A on Supply + Billing, Tower B on a Billing Only
  trial); every demo account uses
  `DemoSeeder::PASSWORD`, the two-factor ones `DemoSeeder::TWO_FACTOR_SECRET`. A transition that names a `permission_code` needs that
  permission in `permissions`; a new status gets the Bangla label its code
  already has on other tables (a test checks one label per code).
- On a lifecycle table a DELETE becomes a soft delete, so the `down()` of a
  migration that seeds such a table switches the guard off
  (`ALTER TABLE ... DISABLE TRIGGER trg_00_lifecycle_guard`), deletes its
  rows and switches it on again. Otherwise the codes stay taken and the next
  migrate fails.
- A migration that enforces status transitions inserts its
  `status_transitions` rows next to its statuses, and its `down()` deletes the
  transitions before the statuses.
- Whether an organization may work in a building is answered by one SQL
  function, `organization_can_access_building(organization, building)`: it owns
  the building or holds an active grant in force today. Triggers call it
  instead of repeating the rule.
- A row that must stay inside one building carries `building_id` and composite
  foreign keys to its parents' `(id, building_id)` unique keys, so a parent of
  another building is refused by the database (and row-level security can
  check the building directly). The column is `NOT NULL`, because a null would
  skip the composite check.
- Rows that must stop changing once their parent is closed (readings of a
  locked reading period, later invoices of a closed billing cycle) get one
  call after the parent's statuses exist:
  `LifecycleSchema::freezeWhenParentClosed('meter_readings', parent: 'reading_periods', foreignKey: 'reading_period_id', closedStatuses: [...])`.
  It creates the generic trigger `trg_<table>_closed_parent`; only the
  maintenance override may still correct such a row.
- Columns that must stop changing once a row leaves its editable statuses (an
  approved tariff's rate, a reviewed reconciliation's numbers, an issued
  invoice's amounts) get one call after the table's statuses exist:
  `LifecycleSchema::freezeColumns('tariff_versions', [...], editableStatuses: ['draft'])`.
  It creates `trg_<table>_freeze_<name>`; a correction is a new record, or the
  maintenance override. With `editableStatuses: []` the columns are frozen
  from the first write (a payment allocation is reversed, never changed).
- Columns that start empty and, once filled, never change (a stored response,
  a signature time) get
  `LifecycleSchema::writeOnce('idempotency_keys', ['response_code', 'response_body'])`.
  It creates `trg_<table>_write_once_<name>`; only the maintenance override
  may still correct them (V7.24).
- A time a row gets when it reaches a status (a subscription's
  `cancelled_at`, `ended_at`) gets
  `LifecycleSchema::stampWhenStatus('building_subscriptions', 'ended_at', ['cancelled', 'expired'])`:
  on INSERT or a status change into one of them, an empty column gets
  `now()`; a value the caller gives is kept. Pair it with `writeOnce()`. It
  creates `trg_<table>_stamp_<column>` (V7.40). The person beside it (a
  setup task's `completed_by`) gets
  `LifecycleSchema::stampActorWhenStatus('building_setup_tasks', 'completed_by', ['completed'])`:
  the context user, and nobody else, when the row reaches the status (V7.50).
  Tables with the shared statuses take it too: `reading_approvals`'
  `reviewer_user_id` on `['active']` (V7.56).
- A column a row does not keep in a status gets
  `LifecycleSchema::clearWhenStatus('user_devices', ['push_provider', 'push_token_encrypted'], ['revoked'], name: 'push')`:
  every write that leaves the row in the status empties it (V7.59).
- A notification to a user is seen and written only as that user (row-level
  security, V7.59): a job that sends one runs in the context of its recipient
  (`DatabaseContext::temporarily()`). `dedupe_key` names what it is about, so
  a job that runs twice sends one. Templates are read only until Phase 10;
  the platform's come from migrations.
- What a meter measured comes from the SQL function `meter_consumption(previous,
  current, factor, rollover max)`; `trg_meter_readings_values` refuses a reading
  with another consumption, factor, day or placement (V7.56).
- `trg_meter_reconciliations_values` (`meter_reconciliation_guard_values()`)
  refuses totals that are not those of the period's approved readings: the main
  meter's, and every other meter's but main meters' (V7.58).
- `gas_supply_receipts` are seen and written only while the context
  organization is their vendor (row-level security, V7.58): code run for the
  building's owner finds none, so a rule about them belongs in the database.
- Prices are written by the organization that collects the stream
  (`organization_collects_billing()`, V7.61): `guard_billing_collector()`
  checks the `organization_id` a row names, or the context organization on a
  table without one. Give a new table with a building and a billing mode the
  same trigger.
- "Done by" columns (an audit actor, later an approver or the person who
  invited or granted) come from the request:
  `LifecycleSchema::actorFromContext('audit_logs', 'actor_user_id')`. Left
  empty on insert the column gets `app.user_id`; a value naming anyone else,
  or any value without a user context, is refused; clearing it stays possible.
  It creates `trg_<table>_actor_<column>`; only the maintenance override may
  name another user (V7.29).
- Writes that need a permission (who may change who works where; later
  approvals and postings) get one call per code:
  `LifecycleSchema::requirePermission('membership_roles', 'membership.assign_role', ['INSERT', 'UPDATE', 'DELETE'])`,
  with `buildingColumn` (and `parentTable` when the building is on the parent
  row) for a permission in the row's building. The write is refused unless the
  context user holds the code (`app_current_user_permissions()`); only the
  maintenance override passes, and like row-level security it binds neither
  the table owner nor BYPASSRLS roles. A write made inside another trigger
  (`pg_trigger_depth() > 1`) is left to the rule that made it: the statement
  that set it off was checked (V7.35, D72). Hiding or restoring a row (a
  change of `is_deleted`, which is how the lifecycle guard carries out a
  DELETE) is always checked as the caller's delete, and a rule named for
  DELETE only also fires on it (V7.36). It creates `trg_<table>_perm_<code>` and
  refuses a name longer than PostgreSQL's 63 characters (V7.30). A table
  without a building (customers) passes `LifecycleSchema::ANY_BUILDING` as the
  building column: a role in any building counts (V7.44).
- Records of a building also get
  `LifecycleSchema::requireBuildingAccess('flats', ['INSERT', 'UPDATE'], ['building_manager'])`:
  only the building's owner writes them, or an organization whose grant in
  force has one of the named access roles (none named: the owner only). The
  permission alone is not enough, since an organization role counts in every
  building its organization can reach. Freeze the building column next to it
  (`freezeColumns($table, ['building_id'], editableStatuses: [], name: 'parent')`):
  the row's new building is the one checked. It creates
  `trg_<table>_building_access` (V7.44).
- A parent that must not be deleted while something hangs on it gets
  `LifecycleSchema::refuseHidingWithChildren('buildings', child: 'flats', foreignKey: 'building_id')`,
  with `childStatuses` when only some statuses block (a grant pending or
  active). It creates `trg_<parent>_hide_<name>` (V7.46); the action checks the
  same first, to answer in the user's language.
  A dated child (an occupancy) blocks only while current or coming:
  `refuseHidingWithCurrentChildren('flats', child: 'flat_occupancies', foreignKey: 'flat_id', untilColumn: 'valid_to')`.
  Children that name the parent by another key than `id` (meters by a meter
  type's code) add `parentKey: 'code'` (`trg_<parent>_used_by_<name>`, V7.53).
- Rows the system names in code (the meter type `main`) get
  `LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: ['main'], name: 'main')`:
  never switched off, deleted or given another key; only their texts change
  (`trg_<table>_retain_<name>`, after the permission rule, V7.53).
- A dated row that belongs inside the days of its parent (a handover inside its
  occupancy and its placement) gets `LifecycleSchema::requireDatesWithinParent()`:
  checked from both sides, so an action ends the children before the parent.
  `parentOpenStatuses` names the statuses in which the parent's last day is only
  planned (`trg_<table>_within_<name>`, `trg_<parent>_covers_<table>`, V7.55).
- A row that must not appear or come back under a deleted parent gets
  `LifecycleSchema::refuseChildrenOfHiddenParent('flats', parent: 'buildings', foreignKey: 'building_id')`
  (`trg_<table>_hidden_parent`, V7.47).
- A function's signature never changes in a migration: `migrate:fresh` keeps
  functions, so a second signature makes the calls of earlier migrations
  ambiguous. Extend by a value of an existing argument or a new function.
- Writes of a module's tables that need the building's subscription get
  `LifecycleSchema::requireFeature('gas_supply_receipts', 'module.gas_supply', ['INSERT', 'UPDATE'], 'building_id')`
  (or a column pointing to a parent table with `building_id`). The write is
  refused unless the plan of the building's running subscription enables the
  feature (`building_features()`, an integrity lookup also told to a grantee
  and to the platform). It binds whom the permission rule binds, leaves a
  nested write to its rule, and creates `trg_<table>_feature_<code>` (V7.37).
  Each module adds it to its tables in its own phase; tests then need a
  subscription for the building.
- SaaS records (building subscriptions, SaaS invoices, SaaS payments) are the
  platform's: written only with `platform.subscription.manage`, read by the
  platform in any organization and by the building's owner with
  `subscription.view`. Tests make them with
  `TestRecords::buildingSubscription(['status' => ...])`,
  `TestRecords::saasInvoice(['status' => ...])` (paid ones with their
  payment) and `TestRecords::saasPayment()`; a succeeded payment needs its
  invoice moved in the same transaction (checked at COMMIT: in a test run
  `SET CONSTRAINTS ALL IMMEDIATE` to see it).
- Rows that only their own user may change (a user account) get
  `LifecycleSchema::ownRowOnly('users', 'id', ['UPDATE', 'DELETE'])`: the
  write is refused unless the column names the context user before and after
  the change. Only the maintenance override passes, and it binds whom
  row-level security binds. It creates `trg_<table>_own_row`; calling it
  again replaces the rule. A change made for a user by a flow of theirs
  (password reset, recovery code) runs as that user (V7.32, D65). A new user
  needs `membership.invite`.
- A status step that is the row's own user's consent (accepting an
  invitation) gets
  `LifecycleSchema::ownTransition('organization_memberships', 'user_id', from: 'invited', to: 'active', columns: ['joined_at'])`.
  Only that user takes the step, the table's permission rules do not apply to
  it, it changes only the status and the listed columns, and nobody inserts a
  row already in `to`. The step is recorded in `status_transitions`
  (`own_user_column`, `own_columns`), so the transition must exist there; it
  creates `trg_<table>_own_transition`, and calling it again replaces the
  step (V7.32, D65). Memberships follow their transitions: `invited` →
  `active` / `revoked`, `active` ⇄ `suspended`, either → `revoked`; tests make
  one in a status with `TestRecords::membership($organization, $user, 'invited')`.
- Migrations run as the owner: `make migrate` (`--database=pgsql_migrations`).
  As another role a `REVOKE` or `GRANT` only warns and does nothing.
- Catalogues that name code are read-only at runtime (changed only by a
  migration): roles, permissions and the role matrix (V7.30), statuses and
  workflow steps (V7.36). Features and integration providers are only
  reworded or switched off at runtime. The editable catalogues (plans,
  versions, features, default feature sets, meter types, payment methods)
  need `platform.catalogue.manage`, and their codes are frozen
  (`freezeColumns(..., [])`). A new catalogue entry that code depends on is a
  migration.
- Status rules between a parent and its children are declared, not
  hand-written, with one call each (calling it again with the same name
  replaces the rule, so a later migration can change the statuses):
    - `LifecycleSchema::refuseNewChildrenWhenParentClosed('invoices', parent: 'billing_cycles', foreignKey: 'billing_cycle_id', closedStatuses: [...])`:
      no new child (or move in) while the parent is closed; existing children
      may still change (`trg_<table>_closed_parent_insert`)
    - `LifecycleSchema::requireParentStatus('billing_cycles', parent: 'reading_periods', foreignKey: 'reading_period_id', parentStatuses: [...], whenStatuses: [...])`:
      a row in those statuses (all when none are given) needs its parent in
      the required ones (`trg_<table>_parent_<name>`)
    - `LifecycleSchema::requireChildrenStatus('billing_cycles', child: 'invoices', foreignKey: 'billing_cycle_id', whenStatuses: ['cancelled'], childStatuses: ['void'])`:
      the parent enters those statuses only when every visible child is in an
      allowed one (`trg_<parent>_children_<name>`)
    - `LifecycleSchema::requireChildren('plan_versions', child: 'plan_features', foreignKey: 'plan_version_id', whenStatuses: ['active'], childFlag: 'enabled')`:
      the parent enters those statuses (created in them or moved into them)
      only with a visible child, or one whose boolean flag is true; checked on
      entering only, so freeze the children afterwards where it matters
      (`trg_<parent>_needs_<name>`, V7.36)
    - `LifecycleSchema::freezeColumnsWithParent('installation_installments', parent: 'installation_agreements', foreignKey: 'installation_agreement_id', columns: [...], closedStatuses: [...])`:
      the listed columns of a child stop changing once its parent has one of
      the statuses; its other columns (status, paid amount) still change
      (`trg_<table>_parent_freeze_<name>`, V7.23)

    All of them let the maintenance override through, like the freeze guards.

- A trigger function that reads another table (directly, or through a helper
  such as `organization_can_access_building()` or `invoice_balance()`) is an
  integrity check and runs as `gasflow_integrity`: after creating it, call
  `SELECT adopt_integrity_check('validate_x()')` in the same migration (owner
  `gasflow_integrity`, `SECURITY DEFINER`, `search_path = public, pg_temp`).
  Under row-level security it would otherwise see only the caller's rows and
  accept another tenant's id. `CREATE OR REPLACE` of an adopted function
  resets it, so adopt it again. A check only reads and refuses (the one
  owner-approved writer: `end_placements_after_grant()`, which may change
  `building_memberships.status` and `valid_to`, V7.35; a new one is added to
  `INTEGRITY_WRITERS` in `IntegrityChecksTest` with its column grant); if it locks
  rows (`FOR SHARE` / `FOR UPDATE`), grant the lock with
  `SELECT lifecycle_allow_integrity_lock('table')` (the generic parent and
  children rules do it themselves). The helpers stay `SECURITY INVOKER`, so
  the app calling them sees only its own rows.
  `tests/Feature/Database/IntegrityChecksTest.php` finds every such function
  in `pg_proc` and fails until it is adopted (V7.25, D52).
- A function that must answer one question across row-level security (which
  user has this email, is the context user a platform super admin, later which
  organization owns this webhook gateway) is an integrity lookup: declare it
  `STABLE` (PostgreSQL then refuses any write in it), return only the answer,
  grant `EXECUTE` to `gasflow_app`, and call
  `SELECT adopt_integrity_lookup('lookup_x(text)')` in the same migration
  (V7.27, D59). `IntegrityChecksTest` lists the lookups.
- A function that must write across row-level security for a scheduled job
  (expire idle access sessions; later expire access grants) is an integrity
  task: a `VOLATILE` function, `EXECUTE` for `gasflow_app` only, adopted with
  `SELECT adopt_integrity_task('task_x(interval)')`, and a column grant for
  exactly what it writes (`GRANT UPDATE (status, …) ON t TO
  gasflow_integrity`). Take any tunable value (a time, a limit) as a
  parameter from the application's one setting and refuse an unsafe one in
  the function (V7.38, D74). Add it to `INTEGRITY_WRITERS` and the task list
  in `IntegrityChecksTest`.

- Row-level security (group 15, V7.25, D52). Every tenant table has one
  policy for all commands, with ENABLE and FORCE (the owner is filtered too):
  organization scope (`organization_id = app_current_organization_id()`),
  building scope (`tenant_scope_<table>`: the row's building is visible) or
  parent scope (the row's parent is visible). A new tenant table gets its
  policy in its own migration, joins `Tests\Support\RowLevelSecurity` and
  gets a row in `Tests\Support\TenantWorld`; the suite fails until it does.
  Catalogues, plans and licensing are platform tables without a policy.
  `users`, `organizations` and `platform_user_roles` (V7.27, D59) show a user
  their own row, the members of the context organization and what they
  created; only a platform super admin creates organizations and grants
  platform roles. Laravel loads users through the `rls` user provider
  (`Services/Identity/RowLevelSecurityUserProvider`), which reads and writes
  a user as that user before anyone is signed in; `LifecycleContext` takes the
  user id from the session. Tests that create organizations or users on the
  operator's connection call `actAsPlatformAdmin()` (a committed fixture
  super admin). Without an organization context the app sees nothing
  (fail-closed). A policy never compares a nullable `organization_id` with
  `IS NOT DISTINCT FROM`: without a context both sides are NULL. A row without
  an organization belongs to its user (`access_sessions`: own sessions; the
  trails: their actor or a platform super admin; V7.28, D60).
- Work without a request context never bypasses row-level security (D52-4).
  `gasflow_app` has no `BYPASSRLS`, and no code path switches roles:
    - A scheduled or queued job that touches tenant data runs once per
      organization, in that organization's context (the job carries the
      organization id and sets `app.organization_id` / `app.user_id` before
      its first query, like the web middleware). A job for "all
      organizations" dispatches one job per organization.
    - A webhook names its gateway in the URL (the gateway's public id). A
      `SECURITY DEFINER` lookup owned by `gasflow_integrity` returns only that
      gateway's organization (and building), and the request then runs in
      that context; the signature is checked with that gateway's credentials
      (Phase 10).
    - Platform staff do not read across tenants: they switch into one
      organization (validated on the server through
      `platform_switch_organization_id()`, audited) and work in its context
      (V7.29).
    - The operator's maintenance override works inside an organization too.

- Gas is priced only through the tariff timeline: `tariff_rate_segments()`
  says which vendor and rate applied on which days (several changes a month,
  customer category with the general rate as fallback, gaps shown), and
  `tariff_charge_segments()` splits a consumption over those days by the daily
  average and prices each part. Billing, retro adjustments and reports call
  these functions instead of looking up a rate themselves.
- When the gas supply changes (another company's gas, another price), the
  change and the meter readings at that moment go into `supply_changes` /
  `supply_change_readings`. `metered_charge_segments(..., meter, split)` then
  splits a consumption by the flat's own readings (`own_meter`), the main
  meter's usage (`main_meter`), the daily average (`days`) or the best one
  available (`auto`), and says which method it used.
- An invoice's amounts are added up from its lines by one SQL function,
  `invoice_line_totals(invoice)` (discount and credit lines are negative;
  previous-balance lines are shown, never billed again). The billing action
  fills a draft from it, and the database refuses to approve an invoice whose
  amounts differ.
- An invoice's total is always subtotal plus tax minus discount and credit
  (a SaaS invoice: subtotal plus tax), and once it leaves draft what it
  bills is frozen: a mistake is fixed by voiding it and issuing a new
  one. Only the maintenance override may correct it in place.
- Money is collected in two streams that never mix, named by the billing
  mode: `authorized_meter_billing` (the gas vendor bills and collects from the
  customers it supplies) and `internal_cost_allocation` (the building's owner
  shares the gas cost among its own tenants and may collect in its own way).
  A payment records its `billing_mode` and its collector
  (`payee_organization_id`), and settles only invoices of the same stream and
  collector.
- What a payment has left and what an invoice still owes come from two SQL
  functions, `payment_balance(payment)` and `invoice_balance(invoice)`. The
  database uses them to refuse over-allocation and wrong statuses; the
  payment actions and reports read the same numbers. A payment action moves
  the invoice to the status its balance gives in the same transaction (the
  check runs again at COMMIT).
- Catalogue tables keep English in their base columns and other languages in
  `translations` (`{"bn": {"name": ...}}`); every seeded row has a Bangla text.
  Tests for tables shared by several domains live in `tests/Feature/Catalogs`.
- A model uses Laravel's `SoftDeletes` exactly when its table's
  `soft_delete_policy` is `allowed` (master and configuration tables). Money,
  history and log tables never do. A test checks every model in `app/Models`
  against the registry (`tests/Feature/Database/LifecycleModelsTest.php`).

## Frontend

```text
frontend/
├── index.html, package.json, vite.config.ts
└── src/
    ├── main.ts, App.vue
    ├── router/      Vue Router route definitions
    ├── api/         shared JSON client for Laravel /api/v1
    ├── pages/       domain/feature folders for views and page-specific files
    ├── components/  shared primitives and application UI
    ├── composables/ theme and locale preferences
    ├── layouts/     app shell and auth layout when needed
    ├── locales/     frontend translation dictionaries
    ├── assets/      bundled files Vite fingerprints, such as fonts
    ├── styles/      semantic tokens and Tailwind mappings
    └── lib/         shared formatters and helpers
```

Group route pages by domain, such as `pages/billing/invoices/Index.vue` and
`pages/billing/invoices/Show.vue`. Keep invoice columns and page-specific
components next to those pages. Put cross-domain tables, forms, dialogs, and
states in shared components. Create folders when they get their first file.

Dashboards with distinct workflows have separate pages, starting with
`pages/dashboards/platform/Index.vue`. Each page orders its own panels and uses
the shared dashboard components. A workspace with dedicated navigation can
use a dedicated layout built from those same primitives.

`frontend/src/styles/tokens.css` owns semantic colors, density and component design
values. Keep workspace palette overrides at the document root. The shared
`useTheme` composable exposes the system, light and dark preference. All
pages use the same component styles and responsive behavior. Density has two
tokens: `--density-row-height` is the minimum table row height and
`--density-control-height` the form control height (list toolbar controls
follow it). The `density-compact` class makes everything inside it denser;
touch screens keep 44 px targets either way.

Use `components/ui/UiInput.vue` for text, number, search and date inputs
(a `type="number"` model arrives as a number once typed in, so read it with
`String()`), `UiTextarea.vue` for multi-line text, and `NativeSelect.vue`
for both single and multiple selection. Use
`ui-button`, `ui-button-primary` and `ui-button-icon` for actions, links
and downloads. The shared styles in `styles/app.css` own the control borders,
spacing, focus, disabled state and touch sizing. Module pages select an
existing variant and own their data, validation, labels and layout.

Icons come from `@lucide/vue`, imported by name where they are used.
Navigation icons live in `config/navigation.ts`. Never use text glyphs as
icons. Every icon takes its size and stroke from `--icon-size` and
`--icon-stroke`; a component that needs another size sets `--icon-size` on
itself, as `.table-action` and `.data-table-sort` do. Icons are decorative
(`aria-hidden`), so the button or link around them carries the accessible name.

Modal forms use `components/app/forms/FormDialog.vue`, a native `<dialog>`
opened with `showModal()`: the browser moves focus inside, keeps the page
behind it inert, closes on Escape and returns focus to the trigger. Menus and
panels that do not block the page use the native `popover` attribute. After an
action succeeds, call `notify()` from `composables/useToast.ts`; the single
`ToastRegion` in `App.vue` announces it politely and pauses while hovered or
focused. Errors that block a form stay inside the form.
A `RecordCreateDefinition` field with `search` instead of `options` is a
`components/app/forms/SearchSelect.vue`: for a list too long to send whole,
such as the customers, what the user types asks `search(text)` for the
matching options.

Fonts are self-hosted, never loaded from a CDN. Each font has its own folder
under `src/assets/fonts/` with the file, its licence and a `SOURCE.md` that
says where it came from and how to rebuild it; `src/styles/fonts.css` holds the
`@font-face` rules. Bengali uses Noto Sans Bengali (weights 400–800, Bengali
characters only); Latin text uses the system font.

Record statuses come from the database. `GET /api/v1/statuses`
(`Http/Controllers/Lifecycle/StatusCatalogueController`) returns every
entity's statuses from `StatusRegistry` in display order, each with its tone
and a label per supported language. `composables/useStatusCatalogue.ts` loads
it once at start-up. Show a record status with
`<StatusBadge entity="invoices" :value="row.status" />`: pages keep only the
status code, never a label or color. A new status or a changed tone is a
`status_definitions` row; `config/status.ts` maps each tone to its colors.
Beside the statuses the same answer gives `transitions`, the moves the
database enforces (`{ entity: { from: [to, ...] } }`,
`StatusRegistry::transitionsToArray()`): a status dialog offers
`useStatusCatalogue().nextStatuses(entity, from)` and never keeps its own
copy of the rules.
`components/ui/UiBadge.vue` is the plain colored badge for anything that is
not a record status, such as a count.

Every list uses one query: `?search=&filter[status]=paid,overdue&sort=-due_date&page=2&per_page=25`.
On the server, a list endpoint's form request extends
`App\Http\Requests\TableRequest`, declares `$sortable`, `$filterable`,
`$searchable` and `$defaultSort`, and answers with
`XResource::collection($request->paginate($query))` (Laravel's `data`, `links`
and `meta`). Anything not allow-listed is a 422. In the UI, a page declares its
columns once with `TableColumn` (`components/app/tables/columns.ts`: key,
label, value, type `text | number | money | date | month | status`,
`sortable`, `includeYear` for dates) and gives `ModuleListing` a source from `lib/tableQuery.ts`:
`serverTableSource('/api/v1/…', mapRow)` for real data (the Organizations
page is the first) or
`usePreviewTableSource()` for preview rows; a list the API sends whole (no
paging) uses `useWholeListSource(url, columns, meta)`, read once and again on
`refresh()` after a write. All run through
`useTableQuery`, so search, filters, sorting, paging, selection and CSV behave
the same. The table parts (`DataTable`, `TableFilters`, `TablePagination`,
`RecordActions`, `RecordDialog`) are shared; on phones the rows become cards
with one labelled line per column, and the headings stay for screen readers.
Keep `pageSizes` and `maxSearchLength` in `lib/tableQuery.ts` equal to
`TableRequest::PAGE_SIZES` and `MAX_SEARCH_LENGTH`.

Signing in lives in `composables/useAuth.ts`: the current user from
`GET /api/v1/me` (loaded once by the first navigation), `signIn()` (the
password step; it answers `two-factor` when a code is needed),
`passTwoFactorChallenge()` (a code or a recovery code), `signOut()`, and the
device: each installation keeps a UUID in `localStorage`, sends it as
`X-Device-Id` and registers it after every sign-in (a revoked device starts
over with a new one). Routes are private unless their `meta.public` says
otherwise; `router/index.ts` sends a guest to `sign-in` with
`?redirect=<the page>` and back afterwards (only paths inside the app), and a
signed-in user past `meta.guestOnly` pages. `api/client.ts` gives every
failure to `onApiFailure()` listeners and `ApiError.reason` tells answers
with the same status apart; the router's listener sends an ended sign-in
(401) to the sign-in page and shows a locked license (423 without a reason)
once. A 419 (CSRF token of an ended session) gets one fresh token and one
retry. The organization and building the user works in come from the server
(`composables/useWorkspace.ts`): `/me`'s organizations and context,
`GET /api/v1/tenancy/buildings` for the buildings, and a choice is a
`PUT /api/v1/tenancy/organization|building` followed by `/me` again; platform
staff switched into an organization see it and may leave. One
`WorkspaceSwitcher.vue` sits in the topbar from 70rem and in the sidebar (the
phone drawer) below. `App.vue` keys the page by the context, so a new
organization or building loads the page again with its data.

What the user may do in the request's context comes from `/me`'s permission
codes through `composables/useCan.ts` (`can('membership.invite')`, a list
means any one): a navigation item (`config/navigation.ts`, `permission`) and
a route (`meta.permission`, else the access-denied page) use the same codes.
The plan features of the context come from `/me`'s `features` the same way
(`hasFeature('module.billing')`; `canOpen({permission, feature})` for both): a
navigation group or item with `feature` is left out without it (an item
without its own takes its group's; the sidebar search follows), and a route
with `meta.feature` sends a user who may otherwise open it to
`/feature-unavailable` ("not in your plan"); a 403 `feature_unavailable` from
the API becomes a toast. A new module page needs only `feature` on its route
and navigation item. A page that lists one organization's records (Users,
Active users) takes `needsOrganization` on its navigation item: platform staff
hold its permission without an organization, so it is listed only while they
work in one, and `ModuleListing` then says to choose an organization first.
It only shapes the interface; the server checks every action again. A user whose role requires two-factor and has not turned it on
reaches only `/two-factor/setup` (the guard, and the listener for a 403
`two_factor_required`), then goes on to the page asked for. Turning it on is
`components/app/auth/TwoFactorEnrolment.vue` with
`composables/useTwoFactorSetup.ts`: the password when it is not recent (423
`password_confirmation_required`), the QR code and key, the first code, then
the recovery codes to copy or download (`downloadText()`).

The Profile page (`pages/profile/`) is the user's own account: password,
two-step sign-in (on with `TwoFactorEnrolment`, a new secret, off where the
role allows; a setting that answers 423 `password_confirmation_required`
asks for the password and runs again), and where they are signed in.

The Active users page (`pages/active-users/`) is read-only: `StatCard`
figures in `ModuleListing`'s `#intro` slot, the open sessions as a server
list, status badges in `#row-actions`, refreshed every minute (interval
cleared on unmount). Relative times ("3 minutes ago") come from
`formatRelativeTime()` in `lib/format.ts`; amounts from `formatMoney(value,
locale, currency)` (taka unless the record names another currency).

The Organizations page (`pages/organizations/`) has two lists, like Access:
the user's own organizations (`OrganizationsListing.vue`) and, for
`platform.organization_directory`, every organization
(`DirectoryListing.vue`, `?view=directory`; tabs in `OrganizationViews.vue`
only for someone who may open both). The directory's own table source reads
the page and its `summary` (the `StatCard` figures) in one request;
`DirectoryBuildingsSheet.vue` (a `FormDialog` sheet) lists an organization's
buildings with their running subscription (with `platform.subscription.view`,
each building's `BuildingSubscriptionPanel.vue`: the running one and its
history, and for `.manage` its actions), and the read-only switch
(`useWorkspace().switchInto()`) runs from the row or the sheet. Organization
types and their labels come from `organizationTypes.ts`, the directory's
shapes from `directory.ts`.

The Buildings page (`pages/buildings/`, Phase 6B) lists the organization's own
and granted buildings. One set of fields (`buildingFields()`) serves the new
building (`ModuleListing`'s `createRecord`) and the edit. A row opens the
building's flats (`Flats.vue`, `/buildings/:building/flats`, Phase 6C); whether
the user writes them comes with the building (`meta.manages_flats`). After a write
`useWorkspace().reloadBuildings()` refreshes the topbar's choices.
Its ownership page (`Ownership.vue`, `/buildings/:building/ownership`,
Phase 6D) shows the owners (`OwnersListing.vue`) or, with `?view=vendors`,
the gas vendors (`VendorsListing.vue`), with `OwnershipViews.vue` as tabs;
`meta.manages` of each list allows the writes. The menu's `/ownership` opens
it for the building chosen in the topbar, else the Buildings page.
A building's row and the menu open its meters (`pages/meters/`,
`/buildings/:building/meters`): `Index.vue` lists, adds, edits and deletes;
`MeterSheet.vue` shows one meter's history and offers the work on it;
`handoverForms.ts` holds the forms that bill it to an occupant and cancel that;
`meterForms.ts` holds the form of each piece of work and saves it to its
endpoint. `serverTableSource(url, mapRow, meta)` hands the page the list's
extra `meta` (such as `manages`), and `RecordCreateDialog` shows a server
message that belongs to none of its fields above its buttons.

The menu's `/readings` and `/buildings/:building/readings` open the readings of
a building (`pages/readings/`, Phase 7G): `Index.vue` picks a reading period,
counts it, opens and moves it (`meta.manages`) and lists its meters;
`ReadingSheet.vue` shows one reading with its photo and decisions, approves it
and sends the photo; `readingForms.ts` holds the other forms, `readings.ts` the
types. `useCan()` decides which work is offered. A page gives `ModuleListing`
more `filters` beside the status filter, and calls its `restart()` when the
source now reads something else. `writeJson()` sends `FormData` (a file) as it
is.

`/read` (`pages/reading-round/`, Phase 7H) takes the readings on a phone:
`Index.vue` asks for the building, lists its meters in the collecting period
(what was sent back first) and goes from one to the next; `MeterForm.vue` writes
one reading down with its photo; `UnsentList.vue` shows what the server does not
have yet; `round.ts` holds the calls. Its menu entry shows for whoever submits
readings in any building (`takes_readings` of `/me`). Whoever does nothing else
(`only_takes_readings`) starts there: the router sends them on from the dashboard.

It works without a connection. `lib/phoneStore.ts` is the IndexedDB and
`lib/phoneWork.ts` what is in it, only for whoever takes readings: who is signed
in, the meters of the building as last seen (both until signing out or the last
reading day; no names of residents, no bills), and the readings not sent yet.
`composables/useUnsent.ts` sends those one after another (the reading, then its
photo) with the key they were written down with: after saving, when the
connection returns, when the app opens and every minute. One the server refuses
stays with the reason until the user changes or deletes it; signing out warns
and keeps them for their own user. A start without the server takes the user
from the phone (`fromPhone` of `useAuth()`): the router then opens `/read` and
says of any other page that it needs a connection (`ConnectionError` of
`api/client.ts`). `serverTime()` corrects a wrong phone clock.
What is being written at a meter is kept too (`Draft`) and comes back for an
hour when the page was cut off. The tabs of a phone tell each other what changed
(`BroadcastChannel`), and a lock on each reading keeps one tab from sending what
another changes. A reading changed after an answer was lost is compared with the
server first (`earlier`), and nothing is sent when another user signed in since.
`lib/shrinkPhoto.ts` makes a photo as small as the server keeps it, and the
class `touch-page` gives controls the size of a thumb.

Notices on the phone (Phase 7I): `components/app/NoticeSwitch.vue` on `/read`
offers them and on the profile page also turns them off or says why they cannot
be on. `composables/useNotices.ts` is the state for this user on this device,
`lib/pushSubscription.ts` the browser's subscription, and
`public/push-worker.js` (loaded by the service worker) shows a notice and opens
its page. The permission is asked for only on a tap. The subscription belongs to
the browser, not to the user: `useAuth()` ends it at sign-out and when somebody
else signs in.

`/reconciliation` and `/buildings/:building/reconciliation`
(`pages/reconciliation/`, Phase 7G) show one approved period of a building: the
main meter against all others, the meters whose use that lacks, and the
decision (`meta.manages`). `reconciliation.ts` holds the types; `periodName()`
of `readings/readings.ts` names a period on both pages.

`/gas-supply` and `/buildings/:building/gas-supply` (`pages/supply/`, Phase 7G)
list the gas supply receipts of the organization for a building: `Index.vue`
enters one (`meta.manages`) and shows what was paid only with
`meta.shows_costs`; `ReceiptSheet.vue` records and verifies one, and
`supplyForms.ts` holds the forms.

`/tariffs` and `/buildings/:building/{tariffs,charges,billing-schedule}`
(`pages/tariffs/`, Phase 8A) keep what a building's gas costs: `Rates.vue` and
`Charges.vue` share `PriceList.vue` (draft, approve, withdraw),
`BillingSchedule.vue` lists how often it is billed. `PriceIntro.vue` is the
tabs on top, `PriceSheet.vue` the details with their buttons, `tariffForms.ts`
the forms and `tariffs.ts` the types.

`/billing/cycles`, `/billing/invoices` and
`/buildings/:building/{billing-cycles,invoices}` (`pages/billing/`, Phase 8B)
make a building's bills: `cycles/Create.vue` shows what a reading period would
be billed and makes the bills, `cycles/Show.vue` is one month with its steps
(`meta.manages` calculates, `meta.decides` approves, issues, locks, sends back
and cancels), `invoices/Show.vue` is one bill as it is printed
(`invoices/InvoiceSheet.vue`, `.invoice-sheet`), and `invoices/GuestLink.vue` on
it makes, copies and ends the customer's link (`meta.links`).
`pages/public/Bill.vue` (`/bill#token`, Phase 10B) shows the same sheet to
whoever has the link, without signing in. `UnbilledMeters.vue` names the meters without a bill and
why, `BillingIntro.vue` is the tabs on top and `billing.ts` holds the types.
`invoices/Corrections.vue` (Phase 8C) is what happened to an issued bill:
credit notes and disputes with their steps, never printed; `corrections.ts`
holds its forms. `credit-notes/` and `disputes/` list them for a building
(`/buildings/:building/{credit-notes,billing-disputes}`, menu
`/billing/disputes`), each row opening its bill. `price-differences/` is what
back-dated rates change on issued bills, applied or waived there;
`priceDifferences.ts` holds its calls, and `pages/tariffs/Rates.vue` asks the
same before a rate is approved. `installations/` (Phase 8E,
`/buildings/:building/installation-agreements`, menu `/billing/installations`)
lists what customers pay in installments; `AgreementSheet.vue` shows one with
its parts and starts it, `installations.ts` holds the calls and the forms.

`pages/public/MyBills.vue` (`/my-bills`, V7.84) asks a customer for the meter
number and their mobile number (`POST guest/bills`, `Actions/Portal/FindCustomerBills`)
and `CustomerBills.vue` shows their bills, payments and rates.

An issued bill also prints three times on one A4 page, for the owner, the
customer and the collector: `invoices/InvoiceCopies.vue` (on paper only);
`cycles/Print.vue` prints every issued bill of a month so, one page a bill. What
the sheet and the copies say comes from `invoices/invoiceText.ts`.

The messages to customers (Phase 10C-2): `pages/billing/messages/Index.vue`
(`/buildings/:building/customer-messages`) lists what was sent, and
`pages/settings/CustomerMessages.vue` (`/settings/customer-messages`) switches
them by event and channel and words them (`MessageTextDialog.vue`,
`MessagePreview.vue`; placeholders and the count of SMS in `messages.ts`).

`pages/supply/Changes.vue` (Phase 8D, `/buildings/:building/supply-changes`,
menu `/supply-changes`) lists when a building got other gas; `ChangeSheet.vue`
shows one and verifies it, `changes.ts` holds the calls and the two forms.

A flat's row opens its occupancy (`Occupancy.vue`,
`/buildings/:building/flats/:flat/occupancy`, Phase 6E): who lived there,
newest first, with the days it stood empty (`meta.vacancies`) above the list;
`meta.manages` allows placing a customer and ending or cancelling a stay. The
menu's `/occupancy` opens the Flats page of the building chosen in the topbar,
else the Buildings page.

Every list with its own writes puts `RecordChangeButtons` in the `row-actions`
slot and one `RecordChanges` beside the listing: its `edit()` (PUT, empty
fields cleared), `changeStatus()` (PUT …/status) and `remove()` (DELETE after
a confirmation) hold the dialogs, toasts and server messages. The Customers
page (`pages/customers/`, Phase 6C) is such a list.

The Plans page (`pages/plans/`, Phase 5D-2) shows the plan catalogue to
every signed-in user: `PlanCard.vue` per plan (today's price per interval
and the features it sells), `PlanSheet.vue` (a `FormDialog` sheet) with the
versions by interval (`PlanVersionItem.vue`) and the default features. A
holder of `platform.catalogue.manage` also gets `PlanDialog.vue` (new plan,
names), offer and retire, the defaults as checkboxes, and
`VersionDialog.vue`: a new draft version, which the dialog keeps open for
its features and limits, then offer, discard and retire. Every plan write
answers with the whole plan; `planOf()` / `plansOf()` in `plans.ts` read
each answer (what the reader may not see comes as an empty list), and
`usePlanWrites` runs the writes without a form (a refusal shows the server's
reason through `ApiValidationError.firstMessage`). Catalogue text arrives in
every language and `textIn()` picks the user's.

Building subscriptions (`pages/subscriptions/`, Phase 5D-3) have one list,
`/subscriptions` (`Index.vue`, a tab beside the plans through
`pages/plans/PlanViews.vue`): platform staff read
`/api/v1/platform/subscriptions` with status tiles from its `summary`, an
owner organization reads `/api/v1/subscriptions` (its own buildings, no
actions). The writes (`platform.subscription.manage`) live in two dialogs
used from the list's rows and from the directory sheet:
`SubscribeDialog.vue` (`subscribe(building)`: a plan and interval with a
version on sale today, `versionOnSale()`, and its trial unless skipped;
`changePlan(subscription)`: the same choice, the running one cancelled
today) and `SubscriptionStatusDialog.vue` (the allowed next statuses, a
grace end date). `useSubscriptionWrites` runs every write (a toast, or the
field errors back to a form); `subscriptions.ts` holds the shape and the
wording of terms and dates.

SaaS invoices (`pages/saas-invoices/`, Phase 5E) are one list,
`/saas-invoices` (sidebar "SaaS invoices", route meta
`platform.subscription.view`/`subscription.view`): tiles from the answer's
`summary` (outstanding per currency, overdue, paid) and the row's details
button opening `InvoiceSheet.vue` (amounts, dates, payments) through
`ModuleListing`'s `viewRecord`. With `platform.subscription.manage`:
`IssueInvoiceDialog.vue` (a running subscription, the amount from its
version's price, due in a week), `PaymentDialog.vue` (methods from
`paymentMethods()`, read once) and `StatusMoveDialog.vue`, one dialog for
any status move with reasons: the caller offers the moves (`invoiceMoves()`
for void/overdue, the payment's decide/refund), the status catalogue narrows
them to the allowed ones. An owner reads its own buildings' invoices and
payments, without actions or the organization column. Every write runs
through the generic `composables/useRecordWrite.ts` (a parser of the answer,
a toast, or the field errors back to a form), as do the subscription writes.

The recycle bin (`pages/recycle-bin/Index.vue`, Phase 5F) is `/recycle-bin`
(sidebar "Recycle bin" under Insights, route meta `recycle_bin.view`): the
tables holding hidden rows the user may see, as buttons with their count
(`?table=` keeps the choice; names from `recycle_bin.entity.<table>`), and
the chosen table's rows in `ModuleListing` (title, who, when, why; the place
only with `audit.view`). Restoring (`recycle_bin.restore`) opens
`components/app/forms/ReasonDialog.vue`, the generic dialog for any action
that needs a written reason: the caller gives title, subject, button, toast
and endpoint (`open({...})`), the dialog sends `{ reason }` and emits `done`;
a refusal (`errors.lifecycle`) shows under the field.

Settings (`pages/settings/Index.vue`, Phase 5F) is `/settings` (sidebar
"Settings & security", route meta `organization.view`), over
`GET|PUT /api/v1/tenancy/settings` (`OrganizationSettingsController`): the
defaults of the request's organization (`default_locale`,
`location_tracking_policy`), changed with `organization.update` through the
same `UpdateOrganization` action as the profile, and the security rules,
which are only shown (the idle time from `IdleSessions`, the roles with
`requires_mfa`). Platform staff outside an organization see only the rules.
Both defaults are stored choices that no code reads yet: the language for
messages and bills, the location policy for the GPS request of the apps. A
new default is a column with a rule in `UpdateOrganizationSettingsRequest`, a
line in `OrganizationSettingsResource` and a field on the page.

The history of a record (`GET /api/v1/history/{type}/{record}`, Phase 5F) is
one generic list from both trails (`Services/Lifecycle/History/RecordHistory`),
oldest first: `operation` (insert / update / hide / restore), `changes` (old →
new per column; empty for an insert), `actor` (user / platform / system),
`changed_by`, `reason`, and the device and place with `audit.view`. A record
type joins with a line in `RecordHistoryRequest::TYPES` and a `view` in its
policy; a record the user may not read is 404. The trails keep their own
row-level security: an entry written without an organization (the platform's
work) is read only by its actor and the super admin (D60). What the platform
changed in an organization's own subscriptions and SaaS invoices reaches that
organization through the integrity lookup `platform_written_changes()` (V7.43,
D79): what, when and why, with the actor `platform`, never the person, device
or place. Another table the platform writes for tenants is a branch there.

`components/app/detail/RecordHistory.vue` (`type`, `record`) shows it, folded
until opened, over `composables/useRecordHistory.ts`, as a `RecordTimeline`;
a record replaced after a write reads an open history again. A new type needs
its table in `historyEntities` and its columns as `history.column.<name>`.
`ModuleListing`'s `record-details` slot adds such details to the generic
record dialog.

The history of the organization (`GET /api/v1/history`, page `/history`, Phase
11D, V7.87) is for who holds `audit.view`: `OrganizationHistory` reads
`data_change_logs` of the context organization, the latest first, 50 at a time
with a cursor, by subject (`AREAS`), person and days. `RecordNames` says what
people call each record. A new table is a line in `AREAS`, one in
`RecordNames::QUERIES` and a word `history.entity.<table>`; the tests ask for
all three. Not in it: what the system keeps for itself (ledger lines, devices,
links), sign-ins, and what the platform wrote. `composables/useHistoryText.ts`
has the words for both histories; the page shows what one action did to many
records of a kind as one entry.

An action that is hard to undo (suspend, remove) asks first with
`components/app/forms/ConfirmDialog.vue` (`await confirm.ask({...})`). Role
names come from `lib/roles.ts` (`roleLabel()`, the code when unknown). Roles
of a member (organization roles on Users & Roles, building roles of a
placement) are chosen in `components/app/forms/RolesDialog.vue`, which takes
the role codes and the endpoint (`url(id)`, body `{ roles }`).

A page that needs a chosen organization sends a member of several without a
choice to `pages/workspace/ChooseOrganization.vue` (the router guard keeps
the target in `redirect`); a 403 is left for a missing permission.

A page with two lists (Tenancy & Building Access, `pages/access/`) renders one
`ModuleListing` at a time, chosen by the URL (`?view=people`), and puts link
tabs (`detail-tabs`, `aria-current="page"`) in the listing's `intro` slot,
below the heading.

A list page with a server save gives `ModuleListing` a `createRecord` whose
`save` is async (a 422 shows on the fields it names, `optional` fields left
empty are not sent, `description` replaces the preview note), puts its own
row buttons in the `row-actions` slot (inside `RecordActions`) and calls the
listing's `reload()` after its own changes.

Forms build each field with `components/app/forms/FormField.vue`: it renders
the label, hint and error and hands the control its `id`, `aria-invalid` and
`aria-describedby` through the slot (`v-slot="{ control }"`, then
`v-bind="control"` on the input). `api/client.ts` throws `ApiValidationError`
for Laravel's 422 and `ApiError` for other failures; `useFormErrors().fromApi()`
turns the 422 into one message per field and `focusFirstError()` moves focus
to the first invalid control. Long forms open `FormDialog` with
`layout="sheet"`. A panel with nothing to show uses
`components/app/feedback/StatePanel.vue` (`empty`, `loading`, `error`,
`forbidden`). A record page uses `components/app/detail/DetailLayout.vue`:
actions, reka-ui tabs whose active tab is in the URL (`?tab=history`), one slot
per tab key and an optional summary; its History tab shows `RecordTimeline`.
reka-ui is used only where native HTML lacks the keyboard behavior, such as
tabs; dialogs and popovers stay native.

`npm run check` (in `make check` and CI) also runs
`frontend/scripts/check-ui-rules.mjs`: no hex color in `.vue` or `.ts` files
and no static `style="…"` in components (a `:style` binding for data-driven
sizes is fine); `bn.json` and `en.json` have the same keys and `{placeholders}`,
no empty text, and every key is used in `src` (keys built at run time count
through their prefix, such as `` `preferences.theme.${theme}` ``).

The app installs as a PWA. `frontend/public/manifest.webmanifest` and
`public/icons/` (192, 512 and a maskable 512 drawn from `favicon.svg`) are
static; their colors match `--surface` and `--background`. `vite-plugin-pwa`
builds `sw.js` in production builds only: it precaches the built files and
answers page loads with `index.html`, while `/api`, `/sanctum` and `/up` always
go to the network, so no invoice or balance is stored on the device. Add a
runtime cache only for data the design allows offline (`/read` keeps its work in
IndexedDB, not in the service worker). nginx serves `sw.js` and the
manifest with `no-cache`. `composables/useServiceWorker.ts` registers it; a new
version waits for the user's "Reload" toast. `useOnlineStatus` drives the
offline banner, and `useInstallPrompt` with `InstallAppButton` offers the
browser's install dialog or, on iPhone and iPad, the Share-menu steps. Test the
PWA on the nginx build (http://localhost:8047); the Vite dev server has no
service worker.

Change shared font families and sizes in the Typography section of
`frontend/src/styles/tokens.css`. Use `PageHeading` for the title, eyebrow
and supporting copy. Module and dashboard tables share `DataTable` for cell
typography and padding. The table record-count footer, dashboard sample note
and sidebar footer note use `--footer-text-size`. Form labels and read-only
field values have their own tokens next to the input and button sizes.

## Tests

```text
tests/
├── Feature/<Domain>/       through Laravel and PostgreSQL (RefreshPostgresDatabase)
├── Unit/<Domain>/          plain PHP, no application
├── Architecture/          rules about the code itself (Pest arch tests)
├── Support/                helpers shared by tests (TestLicense, TestRecords, ...)
├── Fixtures/               test-only models, enums and tables (tests/Fixtures/migrations)
└── Concerns/               test case traits
```

- Every test uses Arrange / Act / Assert comments, one behaviour per test,
  grouped with `describe()`.
- Feature tests run inside a rolled-back transaction, with an active license
  signed by a throw-away key (`Tests\TestCase`). They log in as `gasflow_test`:
  the privileges of `gasflow_app` without row-level security, so a test can
  arrange rows of several organizations without a context. Its only grants of
  its own let it arrange the catalogues the runtime role only reads (fixture
  `9999_12_31_000010`, pinned by `DatabaseRolesTest`), so a test that checks
  such a refusal runs under `useAppRole()`. A test of a policy
  or of the runtime role calls `useAppRole()` (`SET LOCAL ROLE gasflow_app`) and
  sets the context with `setDatabaseContext()`; the operator connection
  (`pgsql_maintenance`) works inside an organization too
  (`operatorOrganization()`).
- `tests/Feature/Security` holds the row-level security suite: which tables
  have which policy (`Tests\Support\RowLevelSecurity`), and what each role sees
  and may write with and without an organization context; and the
  cross-tenant sweep of the API (under row-level security and by the
  application alone) with the list of reviewed routes.
- Who reads the trail (V7.85, `000193`): `audit_logs`, `data_change_logs` and
  `status_change_logs` of an organization need `audit.view` there; without it a
  member gets only their own entries, and no error, so a page on them checks the
  permission itself. The five licence tables are read by the platform and written
  by nobody yet (`RowLevelSecurity::LICENCE_POLICIES`).
- A package action that saves the user before anyone is signed in (Fortify's
  recovery code, password reset) runs as that user, else row-level security
  silently changes no row; check in the test that the row really changed.
- Laravel runs rate-limit middleware ahead of the web group's own (middleware
  priority), so anything a limit's answer needs (the language) is set before
  it (`prependToPriorityList()` in `bootstrap/app.php`). Tests share one
  application across requests: reset such state (`app()->setLocale('en')`,
  `nextRequest()`) before the request under test.
- `tests/Feature/Authorization` holds the RBAC matrix (each role × each policy
  check) and the IDOR cases. The runtime cannot write roles: tests take the
  seeded ones (`TestRecords::roleId('organization.admin')`, `membershipRole()`,
  `buildingRole()`) or the permission-free test role of a scope
  (`TestRecords::role('platform')`, fixture `9999_12_31_000006`). A write to
  memberships, their roles or access grants under `useAppRole()` needs a
  context user holding the permission.
- An API test of the plan catalogue signs in through
  `Tests\Support\PlanCatalogueReaders` (platform staff, an organization
  admin, both layers as a dataset). The default language is Bangla: assert
  messages with `__('subscriptions.…')`, and after a refused request read the
  result through the API (the database context of the request is gone).
  Global helper functions of test files share one namespace: give each a name
  of its own.
- The whole suite runs in one PHP process with 1G memory (`phpunit.xml`);
  requests keep 256M.
- Database behaviour is tested on the test-only tables in
  `tests/Fixtures/migrations`, so a test does not depend on a business table.
- Architecture tests (`tests/Architecture`) fail the suite when code breaks a
  rule:
    - Pest's `php`, `security` and `laravel` presets: no debug leftovers, no weak
      hashes, and Laravel naming (commands end in `Command`, and so on);
      `Jobs/Middleware` and `Http/Requests/Concerns` (traits) are outside it
    - actions, services and models never depend on the HTTP layer
    - controllers never talk to the database directly
    - `Lifecycle` and `RequestContext` never depend on a business domain
    - `env()` only in `config/`
    - only the maintenance command may use the override
      When a new domain or rule is added, add its line there.

## Naming

| Kind            | Pattern                           | Example                                            |
| --------------- | --------------------------------- | -------------------------------------------------- |
| action          | verb + noun                       | `IssueInvoice`                                     |
| controller      | noun + `Controller`               | `InvoiceController`                                |
| form request    | action name + `Request`           | `IssueInvoiceRequest`                              |
| policy          | model + `Policy`                  | `InvoicePolicy`                                    |
| status enum     | model + `Status`                  | `InvoiceStatus`                                    |
| job             | what it does                      | `SendInvoiceSms`                                   |
| event           | what happened, past tense         | `InvoiceIssued`                                    |
| artisan command | `<area>:<verb>`, class `…Command` | `audit:geoip-update`, `UpdateGeoIpDatabaseCommand` |
| migration       | Laravel default                   | `create_invoices_table`                            |

## Security rules to keep (Phase 11F, V7.88)

- The CSP (`docker/nginx/snippets/security-headers.conf`) runs only the app's own
  script files: no inline script, no script or font from another site.
- The `auth` rate limit (`FortifyServiceProvider`) counts tries per address,
  whatever email is named, and guesses of the current password.
- A message whose sending would tell that an account exists goes out after the
  answer (`User::sendPasswordResetNotification`).
- A shared catalogue is written only with `platform.catalogue.manage`
  (`LifecycleSchema::requirePermission`).
