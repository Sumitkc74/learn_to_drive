<?php

namespace App\Support;

use App\Models\ContentReviewEvent;
use App\Models\DrivingSchool;
use App\Models\LearningContentImport;
use App\Models\PremiumPayment;
use App\Models\SchoolLessonPayment;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Privacy boundary for the one-click demo admin.
 *
 * DemoReadOnly already blocks every mutating request; this class is the
 * read side. Dashboard counts/lists, global search and the users list
 * are scoped to the visitor's own demo copy (visitorUsers() below);
 * the remaining admin lists still show real records with identity
 * masked, so a demo admin never sees a real person's name, email or
 * phone anywhere.
 * Masking happens in the controller, before the view is rendered, so
 * personal details never reach the HTML at all (not CSS-hidden).
 *
 * Pseudonyms are keyed only by the record id ("User #42"), which the
 * demo admin can already see in the ID column, so rows stay tellable
 * apart without revealing identity. Masked models are mutated in
 * memory only and must never be saved.
 */
class DemoPrivacy
{
    public static function isDemoAdmin(?Authenticatable $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User
            && (bool) ($user->is_demo ?? false)
            && $user->role === 'Admin';
    }

    /**
     * Visitor-copy scoping: a demo admin's aggregates and lists are
     * computed from their own demo session (the five role accounts
     * and the cloned school), never from real records. A legacy demo
     * admin without a session scopes to itself only, so it still
     * cannot aggregate real data. Callers must check isDemoAdmin()
     * first; these queries are meaningless for a real admin.
     */
    public static function sessionId(): ?int
    {
        $user = auth()->user();

        return self::isDemoAdmin($user) ? $user->demo_session_id : null;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<User> */
    public static function visitorUsers()
    {
        $sessionId = self::sessionId();
        if ($sessionId !== null) {
            return User::where('demo_session_id', $sessionId);
        }

        return User::whereKey(auth()->id() ?? 0);
    }

    /** Subquery of visitor-copy user ids, for whereIn() on other tables. */
    public static function visitorUserIds()
    {
        return self::visitorUsers()->select('users.id');
    }

    /** @return \Illuminate\Database\Eloquent\Builder<DrivingSchool> */
    public static function visitorSchools()
    {
        $sessionId = self::sessionId();
        if ($sessionId === null) {
            // Never fall back to demo_session_id IS NULL: those are
            // the real listed schools.
            return DrivingSchool::whereRaw('1 = 0');
        }

        return DrivingSchool::where('demo_session_id', $sessionId);
    }

    public static function isVisitorUser(?User $user): bool
    {
        if (! $user || ! self::isDemoAdmin()) {
            return false;
        }
        $sessionId = self::sessionId();

        return $sessionId !== null
            ? $user->demo_session_id === $sessionId
            : $user->id === auth()->id();
    }

    public static function maskName(?int $id = null): string
    {
        return $id ? 'User #'.$id : 'Masked user';
    }

    public static function maskEmail(?int $id = null): string
    {
        return $id ? 'user-'.$id.'@masked.invalid' : 'masked@masked.invalid';
    }

    public static function maskPhone(): string
    {
        return '••••••••••';
    }

    /**
     * Replace a user's identifying attributes in memory (never saved),
     * including a loaded creator relation. Returns the same model so
     * callers can map over collections.
     */
    public static function maskUser(?User $user): ?User
    {
        if (! $user) {
            return $user;
        }

        $user->forceFill([
            'name' => self::maskName($user->id),
            'email' => self::maskEmail($user->id),
            'phoneNumber' => $user->phoneNumber ? self::maskPhone() : $user->phoneNumber,
            'suspension_reason' => $user->suspension_reason ? 'Hidden in demo view.' : $user->suspension_reason,
            'profileImage' => '',
        ]);
        // A real profile photo identifies a person even with the name
        // masked; drop any loaded media so avatar_url falls back to
        // the generic placeholder.
        $user->setRelation('media', collect());
        if ($user->relationLoaded('creator')) {
            self::maskUser($user->getRelation('creator'));
        }

        return $user;
    }

    /** @param iterable<User|null> $users */
    public static function maskUsers(iterable $users): void
    {
        foreach ($users as $user) {
            self::maskUser($user);
        }
    }

    /**
     * Premium payment row: the payer, the wallet/bank sender identity,
     * provider references and every free-text note are private. Amount,
     * gateway, status and dates stay so the table still reads as a
     * payment history. Clearing the screenshot path also removes the
     * "View proof" link (the route itself already refuses demo admins).
     */
    public static function maskPremiumPayment(PremiumPayment $payment): PremiumPayment
    {
        if ($payment->relationLoaded('user')) {
            self::maskUser($payment->getRelation('user'));
        }
        $hidden = fn ($value) => $value ? 'Hidden in demo view.' : $value;
        $payment->forceFill([
            'provider_id' => $hidden($payment->provider_id),
            'transaction_id' => $hidden($payment->transaction_id),
            'manual_sender' => $payment->manual_sender ? self::maskPhone() : $payment->manual_sender,
            'manual_sender_name' => $payment->manual_sender_name ? 'Masked sender' : $payment->manual_sender_name,
            'manual_screenshot_path' => null,
            'manual_note' => $hidden($payment->manual_note),
            'review_note' => $hidden($payment->review_note),
            'refund_reason' => $hidden($payment->refund_reason),
            'excluded_from_revenue_reason' => $hidden($payment->excluded_from_revenue_reason),
        ]);

        return $payment;
    }

    /**
     * Support ticket: requester identity and the person's own words
     * (subject, message and any replies, which may quote them) are
     * private. Type, status, resolution and dates stay.
     *
     * @param  iterable<\App\Models\SupportReply>  $replies
     */
    public static function maskSupportTicket(SupportTicket $ticket, iterable $replies = []): SupportTicket
    {
        if ($ticket->relationLoaded('user')) {
            self::maskUser($ticket->getRelation('user'));
        }
        $ticket->forceFill([
            'subject' => 'Subject hidden in demo view.',
            'message' => 'Message hidden in demo view.',
            'requester_email' => $ticket->requester_email ? self::maskEmail() : $ticket->requester_email,
        ]);
        foreach ($replies as $reply) {
            $reply->forceFill(['message' => 'Message hidden in demo view.']);
        }

        return $ticket;
    }

    /**
     * School edit page: the school's own name/address are listing
     * content, but its contact email/phone, the owner account and the
     * rates-decline identity/reason are private. Masking before render
     * keeps them out of the edit form's input values too.
     */
    public static function maskDrivingSchool(DrivingSchool $school): DrivingSchool
    {
        $school->forceFill([
            'email' => $school->email ? self::maskEmail() : $school->email,
            'phone' => $school->phone ? self::maskPhone() : $school->phone,
            'rates_declined_reason' => $school->rates_declined_reason ? 'Hidden in demo view.' : $school->rates_declined_reason,
        ]);
        if ($school->relationLoaded('memberships')) {
            foreach ($school->getRelation('memberships') as $membership) {
                if ($membership->relationLoaded('user')) {
                    self::maskUser($membership->getRelation('user'));
                }
            }
        }
        if ($school->relationLoaded('ratesDeclinedBy')) {
            self::maskUser($school->getRelation('ratesDeclinedBy'));
        }

        return $school;
    }

    /**
     * School lesson payment row: the learner and every provider-side
     * reference (transaction/provider/refund ids, checkout URL and
     * merchant account) are private, on the payment and on each
     * duplicate attempt. School name, amount, gateway and status
     * stay so the list still reads as a payment history.
     */
    public static function maskSchoolLessonPayment(SchoolLessonPayment $payment): SchoolLessonPayment
    {
        if ($payment->relationLoaded('booking')) {
            $booking = $payment->getRelation('booking');
            if ($booking && $booking->relationLoaded('learner')) {
                self::maskUser($booking->getRelation('learner'));
            }
        }
        $hidden = fn ($value) => $value ? 'Hidden in demo view.' : $value;
        $references = fn ($row) => [
            'provider_id' => $hidden($row->provider_id),
            'transaction_id' => $hidden($row->transaction_id),
            'refund_reference' => $hidden($row->refund_reference),
            'checkout_url' => $row->checkout_url ? null : $row->checkout_url,
            'merchant' => $hidden($row->merchant),
        ];
        $payment->forceFill($references($payment) + [
            'excluded_from_revenue_reason' => $hidden($payment->excluded_from_revenue_reason),
        ]);
        if ($payment->relationLoaded('attempts')) {
            foreach ($payment->getRelation('attempts') as $attempt) {
                $attempt->forceFill($references($attempt));
            }
        }

        return $payment;
    }

    /**
     * Learning-content import: who added it, who reviewed it and the
     * reviewer's own notes are private. Title, source, status and
     * dates are listing content and stay. The assignee is resolved
     * by id in the screening partial, so it is masked there.
     */
    public static function maskLearningContentImport(LearningContentImport $resource): LearningContentImport
    {
        if ($resource->relationLoaded('creator')) {
            self::maskUser($resource->getRelation('creator'));
        }
        if ($resource->relationLoaded('reviewer')) {
            self::maskUser($resource->getRelation('reviewer'));
        }
        $resource->forceFill([
            'review_notes' => $resource->review_notes ? 'Hidden in demo view.' : $resource->review_notes,
        ]);

        return $resource;
    }

    /**
     * Question review-history event: the actor and their free-text
     * note are private; the state transition and date stay.
     */
    public static function maskContentReviewEvent(ContentReviewEvent $event): ContentReviewEvent
    {
        if ($event->relationLoaded('actor')) {
            self::maskUser($event->getRelation('actor'));
        }
        $event->forceFill([
            'note' => $event->note ? 'Hidden in demo view.' : $event->note,
        ]);

        return $event;
    }

    /**
     * Scrub email addresses, phone-like numbers, and keys/tokens out
     * of free text (AI error strings, audit labels) that may embed
     * them.
     */
    public static function scrubText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $text = AiFailureReason::scrubSecrets($text);

        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', 'masked@masked.invalid', $text);
        // Nepali mobile numbers (98/97… 10 digits, optional +977) and
        // any other long digit run that looks like a phone number.
        $text = preg_replace('/(?:\+?977[\s\-]?)?\b9[678]\d{8}\b/', self::maskPhone(), $text);
        $text = preg_replace('/\b\d{10,}\b/', self::maskPhone(), $text);

        return $text;
    }

    /**
     * Audit subject labels for User records are the person's name;
     * other labels (question text, school name) are content, but are
     * still scrubbed for embedded emails/phones.
     */
    public static function maskSubjectLabel(?string $subjectType, ?int $subjectId, ?string $label): ?string
    {
        if ($subjectType === 'User' || $subjectType === User::class) {
            return self::maskName($subjectId);
        }

        return self::scrubText($label);
    }
}
