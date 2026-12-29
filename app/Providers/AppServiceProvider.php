<?php

namespace App\Providers;

use App\Auth\TenantScopedUserProvider;
use App\Filament\FieldInfo;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingAddon;
use App\Models\BookingDocument;
use App\Models\BookingTraveler;
use App\Models\BookingWaitlist;
use App\Models\CommunicationLog;
use App\Models\Company;
use App\Models\CompanyInvoice;
use App\Models\CompanyPayment;
use App\Models\CompanySubscription;
use App\Models\Customer;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Models\FixedDeparture;
use App\Models\GiftVoucher;
use App\Models\GroupDiscountTier;
use App\Models\IncludeExclude;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lead;
use App\Models\Package;
use App\Models\PackageIncludeExclude;
use App\Models\PackageService;
use App\Models\Payment;
use App\Models\PlatformEmailTemplate;
use App\Models\PromoCode;
use App\Models\SaasLead;
use App\Models\Service;
use App\Models\Subscriber;
use App\Models\SubscriptionPlan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use App\Notifications\PasswordResetRequested;
use App\Policies\ActivityPolicy;
use App\Policies\BookingAddonPolicy;
use App\Policies\BookingDocumentPolicy;
use App\Policies\BookingPolicy;
use App\Policies\BookingTravelerPolicy;
use App\Policies\BookingWaitlistPolicy;
use App\Policies\CommunicationLogPolicy;
use App\Policies\CompanyBillingPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\EmailCampaignPolicy;
use App\Policies\EmailTemplatePolicy;
use App\Policies\InvoiceItemPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\LeadPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PlatformEmailTemplatePolicy;
use App\Policies\PlatformMarketingPolicy;
use App\Policies\RolePolicy;
use App\Policies\SubscriberPolicy;
use App\Policies\SubscriptionPlanPolicy;
use App\Policies\SuperAdminPolicy;
use App\Policies\TenantCatalogPolicy;
use App\Policies\TenantPaymentMethodPolicy;
use App\Policies\TenantPolicy;
use App\Policies\TenantUserPolicy;
use App\Services\Mail\CommunicationLogger;
use App\Support\AgencySubdomain;
use App\Support\Money;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Closure;
use Filament\Auth\Notifications\ResetPassword as FilamentResetPasswordNotification;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\TextColumn;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Spatie\Activitylog\Support\CauserResolver;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CommunicationLogger::class);

        $this->app->scoped(TenantContext::class, fn (): TenantContext => new TenantContext);
        $this->app->scoped(AgencySubdomain::class, fn (): AgencySubdomain => new AgencySubdomain);

        // Filament resolves its "Forgot password" notification from the container on every panel —
        // swap in the template-driven version (see PasswordResetRequested).
        $this->app->bind(
            FilamentResetPasswordNotification::class,
            fn ($app, array $parameters): PasswordResetRequested => new PasswordResetRequested($parameters['token']),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FieldInfo::register();

        $this->logOutgoingMail();

        // The two columns behind every phone number (see App\Models\Concerns\HasPhoneNumbers).
        Blueprint::macro('phone', function (string $prefix): void {
            /** @var Blueprint $this */
            $this->string("{$prefix}_dial_code", 5)->nullable();
            $this->string("{$prefix}_number", 15)->nullable();
        });

        // A role permission is not enough: the agency's plan must include the module too.
        Gate::before(function (mixed $user, string $ability, array $arguments = []): ?Response {
            if (! $user instanceof TenantUser && ! $user instanceof Customer) {
                return null;
            }

            $feature = PlanFeatures::featureFor($arguments[0] ?? null, $ability);

            return $feature === null || PlanFeatures::allows($user->tenant, $feature)
                ? null
                : Response::deny(PlanFeatures::message($feature));
        });

        Gate::policy(TenantUser::class, TenantUserPolicy::class);
        Gate::policy(SuperAdmin::class, SuperAdminPolicy::class);
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Lead::class, LeadPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(BookingDocument::class, BookingDocumentPolicy::class);
        Gate::policy(BookingAddon::class, BookingAddonPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(InvoiceItem::class, InvoiceItemPolicy::class);
        Gate::policy(BookingTraveler::class, BookingTravelerPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Package::class, TenantCatalogPolicy::class);
        Gate::policy(IncludeExclude::class, TenantCatalogPolicy::class);
        Gate::policy(FixedDeparture::class, TenantCatalogPolicy::class);
        Gate::policy(GroupDiscountTier::class, TenantCatalogPolicy::class);
        Gate::policy(Service::class, TenantCatalogPolicy::class);
        Gate::policy(PackageIncludeExclude::class, TenantCatalogPolicy::class);
        Gate::policy(PackageService::class, TenantCatalogPolicy::class);
        Gate::policy(PromoCode::class, TenantCatalogPolicy::class);
        Gate::policy(GiftVoucher::class, TenantCatalogPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(TenantPaymentMethod::class, TenantPaymentMethodPolicy::class);
        Gate::policy(SubscriptionPlan::class, SubscriptionPlanPolicy::class);
        Gate::policy(Company::class, CompanyBillingPolicy::class);
        Gate::policy(CompanySubscription::class, CompanyBillingPolicy::class);
        Gate::policy(CompanyInvoice::class, CompanyBillingPolicy::class);
        Gate::policy(CompanyPayment::class, CompanyBillingPolicy::class);
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(EmailTemplate::class, EmailTemplatePolicy::class);
        Gate::policy(EmailCampaign::class, EmailCampaignPolicy::class);
        Gate::policy(PlatformEmailTemplate::class, PlatformEmailTemplatePolicy::class);
        Gate::policy(SaasLead::class, PlatformMarketingPolicy::class);
        Gate::policy(BookingWaitlist::class, BookingWaitlistPolicy::class);
        Gate::policy(Subscriber::class, SubscriberPolicy::class);
        Gate::policy(CommunicationLog::class, CommunicationLogPolicy::class);

        // Every panel's rich text editors share one fixed-height, scrolling layout.
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.rich-editor-styles')->render());
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.booking-styles')->render());

        // Money columns/entries (stored in cents) show the currency code, e.g. "AUD 100.00" —
        // Filament's own ->money() prints symbols that don't say which dollar or rupee it is.
        TextColumn::macro('currencyAmount', function (string|Closure $currency): TextColumn {
            /** @var TextColumn $this */
            return $this->formatStateUsing(fn (TextColumn $column, mixed $state): string => Money::format($state, (string) $column->evaluate($currency)));
        });
        TextEntry::macro('currencyAmount', function (string|Closure $currency): TextEntry {
            /** @var TextEntry $this */
            return $this->formatStateUsing(fn (TextEntry $component, mixed $state): string => Money::format($state, (string) $component->evaluate($currency)));
        });

        // Public API (routes/api.php) — unauthenticated, so limits are per client IP. Submissions
        // (inquiries, waitlist joins) create CRM records and get a much tighter budget than reads.
        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('public-api-submissions', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perDay(50)->by($request->ip()),
        ]);

        // Every emailed setup/reset link (AccountSetupLinks, the portal's own "Forgot password")
        // lands on Filament's reset page. Choosing a password there proves the user owns the
        // address, so it verifies their email and activates a pending customer account.
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user instanceof Customer) {
                $event->user->markAccountActivated();
            } elseif ($event->user instanceof TenantUser && $event->user->email_verified_at === null) {
                $event->user->forceFill(['email_verified_at' => now()])->save();
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof SuperAdmin) {
                activity('platform')
                    ->causedBy($event->user)
                    ->performedOn($event->user)
                    ->event('login')
                    ->log("{$event->user->name} signed in to the admin panel");
            }

            if ($event->user instanceof Customer) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        Auth::provider('tenant_scoped', function ($app, array $config): TenantScopedUserProvider {
            return new TenantScopedUserProvider($app['hash'], $config['model']);
        });

        // The package's default causer resolution always checks the
        // config('auth.defaults.guard') guard ('tenant' here), so an action
        // performed on the super_admin or customer guard would otherwise be
        // logged with no causer at all. Check all three guards instead.
        // An explicit ->causedBy($model) passes that model in, and it wins.
        app(CauserResolver::class)->resolveUsing(
            fn (Model|int|string|null $explicitCauser = null): ?Model => $explicitCauser instanceof Model
                ? $explicitCauser
                : (Auth::guard('super_admin')->user()
                    ?? Auth::guard('tenant')->user()
                    ?? Auth::guard('customer')->user())
        );
    }

    /**
     * The communication log. TenantMailer records what it sends; the password-reset email is sent
     * by Filament itself (queued), so it is recorded from the notification events instead.
     */
    private function logOutgoingMail(): void
    {
        Event::listen(MessageSending::class, fn (MessageSending $event) => app(CommunicationLogger::class)->capture($event));

        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            if ($event->notification instanceof PasswordResetRequested) {
                app(CommunicationLogger::class)->begin();
            }
        });

        $record = function (NotificationSent|NotificationFailed $event): void {
            if (! $event->notification instanceof PasswordResetRequested) {
                return;
            }

            $error = $event instanceof NotificationFailed ? ($event->data['exception'] ?? new RuntimeException('The email could not be sent.')) : null;

            app(CommunicationLogger::class)->record($event->notifiable->tenant_id ?? null, $event->notifiable, $event->notification, $error);
        };

        Event::listen(NotificationSent::class, $record);
        Event::listen(NotificationFailed::class, $record);
    }
}
