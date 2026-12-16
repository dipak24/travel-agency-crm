<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\BookingWaitlist;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Models\Service;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use Spatie\Permission\Models\Role;

/**
 * Modules a subscription plan can switch on or off (admin Billing → Plans → Features). A plan
 * whose `features` column is null predates the toggles and allows everything; a tenant with no
 * subscription at all is also allowed everything — enforcing billing status is a separate concern.
 */
class PlanFeatures
{
    public const CUSTOMER_PORTAL = 'customer_portal';

    public const PUBLIC_API = 'public_api';

    public const ONLINE_PAYMENTS = 'online_payments';

    public const ONLINE_BOOKING = 'online_booking';

    public const EMAIL_CAMPAIGNS = 'email_campaigns';

    public const CAMPAIGN_TEMPLATES = 'campaign_templates';

    public const SUBSCRIBERS = 'subscribers';

    public const REVIEWS = 'reviews';

    public const MANUAL_PAYMENTS = 'manual_payments';

    public const AUDIT_LOG = 'audit_log';

    public const STAFF = 'staff';

    public const STAFF_ROLES = 'staff_roles';

    public const WAITLISTS = 'waitlists';

    public const SERVICES = 'services';

    public const BOOKING_REMINDERS = 'booking_reminders';

    public const GIFT_VOUCHERS = 'gift_vouchers';

    public const PROMO_CODES = 'promo_codes';

    public const REPORTS = 'reports';

    /**
     * @var array<string, array{label: string, description: string}>
     */
    public const ALL = [
        self::CUSTOMER_PORTAL => ['label' => 'Customer portal', 'description' => 'Customers can sign in to view bookings, invoices and documents.'],
        self::PUBLIC_API => ['label' => 'Public website API', 'description' => 'Packages, departures, inquiries and waitlist over /api/v1.'],
        self::ONLINE_PAYMENTS => ['label' => 'Online payments', 'description' => 'PayPal / HBL card checkout. "Pay later" stays available.'],
        self::ONLINE_BOOKING => ['label' => 'Online booking', 'description' => 'Travellers book trips and join group departures from the agency\'s public pages.'],
        self::EMAIL_CAMPAIGNS => ['label' => 'Campaigns', 'description' => 'Mass email to customers, leads, subscribers or staff.'],
        self::CAMPAIGN_TEMPLATES => ['label' => 'Campaign Templates', 'description' => 'Writing the emails campaigns send. Needs Campaigns. Transactional emails stay available.'],
        self::SUBSCRIBERS => ['label' => 'Subscribers', 'description' => 'The newsletter list, its import and export, and the website subscribe form.'],
        self::REVIEWS => ['label' => 'Reviews', 'description' => 'Review site links and invitations to customers.'],
        self::MANUAL_PAYMENTS => ['label' => 'Manual Payments', 'description' => 'Bank and QR payment details shared with customers. Recording payments stays available.'],
        self::AUDIT_LOG => ['label' => 'Audit Logs', 'description' => 'Viewing who changed what. Changes are recorded either way.'],
        self::STAFF => ['label' => 'Staff', 'description' => 'Adding and managing staff accounts. Existing staff can still sign in.'],
        self::STAFF_ROLES => ['label' => 'Staff Roles & Permissions', 'description' => 'Editing what each staff role can do. Needs Staff.'],
        self::WAITLISTS => ['label' => 'Waitlists', 'description' => 'Waitlists for full group departures.'],
        self::SERVICES => ['label' => 'Services', 'description' => 'The add-on service list and picking add-ons on packages and bookings.'],
        self::BOOKING_REMINDERS => ['label' => 'Booking Reminders', 'description' => 'Automatic document, traveller detail and balance reminders.'],
        self::GIFT_VOUCHERS => ['label' => 'Gift vouchers', 'description' => 'Selling and redeeming gift vouchers.'],
        self::PROMO_CODES => ['label' => 'Promo codes', 'description' => 'Managing discount codes.'],
        self::REPORTS => ['label' => 'Reports', 'description' => 'The tenant Reports page.'],
    ];

    /**
     * Module => the module it cannot work without.
     */
    public const PARENTS = [
        self::CAMPAIGN_TEMPLATES => self::EMAIL_CAMPAIGNS,
        self::STAFF_ROLES => self::STAFF,
    ];

    /**
     * The module that guards each model's policy abilities for staff and customers. Email templates
     * are handled in featureFor(), because only campaign templates belong to a module.
     */
    private const MODELS = [
        TenantUser::class => self::STAFF,
        Role::class => self::STAFF_ROLES,
        Activity::class => self::AUDIT_LOG,
        Subscriber::class => self::SUBSCRIBERS,
        Service::class => self::SERVICES,
        BookingWaitlist::class => self::WAITLISTS,
        EmailCampaign::class => self::EMAIL_CAMPAIGNS,
        TenantPaymentMethod::class => self::MANUAL_PAYMENTS,
    ];

    /**
     * Labels that read as one thing in message(): "Customer portal is …", not "are …".
     */
    private const SINGULAR = [self::CUSTOMER_PORTAL, self::PUBLIC_API, self::ONLINE_BOOKING];

    public static function allows(?Tenant $tenant, string $feature): bool
    {
        if ($tenant === null) {
            return true;
        }

        $features = $tenant->activeSubscription?->plan?->features;

        if (! is_array($features)) {
            return true;
        }

        $parent = self::PARENTS[$feature] ?? null;

        return (bool) ($features[$feature] ?? true) && ($parent === null || static::allows($tenant, $parent));
    }

    /**
     * For code that only has the agency's id (console commands, queued work, public links).
     */
    public static function allowsTenantId(int $tenantId, string $feature): bool
    {
        return static::allows(Tenant::query()->withTrashed()->find($tenantId), $feature);
    }

    /**
     * For staff panel and portal resources/pages: the logged-in staff member's or customer's agency.
     */
    public static function allowsCurrentTenant(string $feature): bool
    {
        $user = auth('tenant')->user() ?? auth('customer')->user();

        return static::allows($user?->tenant, $feature);
    }

    public static function message(string $feature): string
    {
        $verb = in_array($feature, self::SINGULAR, true) ? 'is' : 'are';

        return self::ALL[$feature]['label']." {$verb} not available in your current subscription plan. Please contact your administrator to enable this feature.";
    }

    /**
     * Switches off every module whose parent module is off.
     *
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    public static function withDependencies(array $features): array
    {
        foreach (self::PARENTS as $child => $parent) {
            if (! ($features[$parent] ?? true)) {
                $features[$child] = false;
            }
        }

        return $features;
    }

    /**
     * The module a policy check on a model (or model class) needs, if any.
     */
    public static function featureFor(mixed $subject, string $ability): ?string
    {
        if ($subject instanceof EmailTemplate) {
            return $subject->category === EmailTemplate::CATEGORY_MARKETING ? self::CAMPAIGN_TEMPLATES : null;
        }

        $class = is_object($subject) ? $subject::class : $subject;

        // Only campaign templates are ever created in the panel; transactional ones are seeded.
        if ($class === EmailTemplate::class) {
            return $ability === 'create' ? self::CAMPAIGN_TEMPLATES : null;
        }

        return is_string($class) ? (self::MODELS[$class] ?? null) : null;
    }
}
