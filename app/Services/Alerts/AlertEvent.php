<?php

declare(strict_types=1);

namespace App\Services\Alerts;

/**
 * The things a tenant can be alerted about. Adding an event means adding it here and
 * calling AlertDispatcher::dispatch() where it happens.
 */
final class AlertEvent
{
    public const USAGE_LIMIT = 'usage.limit_reached';

    public const INVOICE_OVERDUE = 'billing.invoice_overdue';

    public const FORM_SUBMISSION = 'forms.submission_received';

    public const DOCUMENT_REVIEW_DUE = 'documents.review_due';

    public const CREDITS_LOW = 'credits.low_balance';

    public const JOB_APPLICATION = 'hrms.application_received';

    public const FINANCE_PAYMENT = 'finance.payment_received';

    public const FINANCE_INVOICE_OVERDUE = 'finance.invoice_overdue';

    public const DONATION_RECEIVED = 'donations.gift_received';

    public const PLEDGE_CHARGE_FAILED = 'donations.pledge_charge_failed';

    public const MEMBERSHIP_RENEWAL = 'memberships.renewal_invoiced';

    public const MEMBERSHIP_APPLICATION = 'memberships.application_received';

    public const CREDENTIAL_EXPIRING = 'hrms.credential_expiring';

    public const HOMECARE_REVIEW_DUE = 'homecare.review_due';

    public const HOMECARE_OPEN_VISIT = 'homecare.open_visit';

    public const HOMECARE_VISIT_ATTENTION = 'homecare.visit_attention';

    public const HOMECARE_VISIT_LATE = 'homecare.visit_late';

    public const HOMECARE_VISIT_MISSED = 'homecare.visit_missed';

    public const HOMECARE_VISIT_NOT_CLOSED = 'homecare.visit_not_closed';

    public const HOMECARE_VISIT_INCIDENT = 'homecare.visit_incident';

    public const HOMECARE_VISIT_REVIEW = 'homecare.visit_review';

    /** A till shift was closed with cash over or short by more than the organisation's threshold. */
    public const POS_SHIFT_DIFFERENCE = 'pos.shift_difference';

    /** A till shift has been open for more than 16 hours. */
    public const POS_SHIFT_OPEN_LONG = 'pos.shift_open_long';

    /** A mobile money prompt at the till has waited more than 10 minutes. */
    public const POS_MOMO_PENDING = 'pos.momo_pending';

    /** @return array<string, array{label: string, description: string}> */
    public static function all(): array
    {
        return [
            self::USAGE_LIMIT => ['label' => 'Usage limit reached', 'description' => 'Your organisation reaches a usage limit, such as storage or active users.'],
            self::INVOICE_OVERDUE => ['label' => 'Invoice overdue', 'description' => 'An invoice for your subscription is past its due date.'],
            self::FORM_SUBMISSION => ['label' => 'Form submission received', 'description' => 'Someone submits one of your forms.'],
            self::DOCUMENT_REVIEW_DUE => ['label' => 'Document review or expiry due', 'description' => 'A controlled document needs review or is about to expire.'],
            self::CREDITS_LOW => ['label' => 'Credit balance low', 'description' => 'Your SMS, email or AI credits are running out.'],
            self::JOB_APPLICATION => ['label' => 'Job application received', 'description' => 'Someone applies for a job on your careers page.'],
            self::FINANCE_PAYMENT => ['label' => 'Customer payment received', 'description' => 'A customer pays one of your Finance invoices.'],
            self::FINANCE_INVOICE_OVERDUE => ['label' => 'Customer invoice overdue', 'description' => 'An invoice you issued to a customer is past its due date.'],
            self::DONATION_RECEIVED => ['label' => 'Donation received', 'description' => 'A donation is recorded or arrives.'],
            self::PLEDGE_CHARGE_FAILED => ['label' => 'Automatic pledge charge failed', 'description' => 'A donor\'s saved card could not be charged for a pledge instalment.'],
            self::MEMBERSHIP_RENEWAL => ['label' => 'Membership renewal invoiced', 'description' => 'A member is close to the end of their paid period and a renewal invoice was raised.'],
            self::MEMBERSHIP_APPLICATION => ['label' => 'New membership application', 'description' => 'Someone applied to join through your public membership page.'],
            self::HOMECARE_REVIEW_DUE => ['label' => 'Client review due', 'description' => 'A client\'s care plan or assessment is due for review within 14 days, or is overdue.'],
            self::HOMECARE_OPEN_VISIT => ['label' => 'Visit still unassigned', 'description' => 'A home care visit starting within 48 hours has no caregiver.'],
            self::HOMECARE_VISIT_ATTENTION => ['label' => 'Assigned visit needs attention', 'description' => 'A caregiver on an upcoming visit is no longer eligible, for example because a credential lapsed or leave was approved.'],
            self::HOMECARE_VISIT_LATE => ['label' => 'Visit not started', 'description' => 'A caregiver has not checked in a few minutes after a visit was due to start.'],
            self::HOMECARE_VISIT_MISSED => ['label' => 'Visit missed', 'description' => 'A caregiver has still not checked in a long while after a visit was due to start.'],
            self::HOMECARE_VISIT_NOT_CLOSED => ['label' => 'Visit not checked out', 'description' => 'A caregiver checked in but did not check out after the visit was due to end.'],
            self::HOMECARE_VISIT_INCIDENT => ['label' => 'Incident reported on a visit', 'description' => 'A caregiver flagged an incident during a home care visit.'],
            self::HOMECARE_VISIT_REVIEW => ['label' => 'Visit work needs a look', 'description' => 'Work a caregiver recorded could not be applied to a visit and is waiting for a coordinator.'],
            self::POS_SHIFT_DIFFERENCE => ['label' => 'Till cash over or short', 'description' => 'A Point of Sale shift was closed with the counted cash different from what was expected by more than your limit.'],
            self::POS_SHIFT_OPEN_LONG => ['label' => 'Till shift left open', 'description' => 'A Point of Sale shift has been open for more than 16 hours.'],
            self::POS_MOMO_PENDING => ['label' => 'Mobile money payment waiting', 'description' => 'A mobile money prompt sent from a till has not been approved or declined after 10 minutes.'],
            self::CREDENTIAL_EXPIRING => ['label' => 'Staff credential expiring', 'description' => 'A licence, clearance, screening or training record is within 60 days of expiry, or has expired.'],
        ];
    }

    public static function exists(string $event): bool
    {
        return array_key_exists($event, self::all());
    }

    /** @return list<string> */
    public static function channels(): array
    {
        return ['mail', 'sms', 'database'];
    }
}
