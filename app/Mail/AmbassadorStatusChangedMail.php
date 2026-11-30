<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The ONE message an applicant gets when their ambassador application changes status. For an APPROVAL it comes in three variants,
 * so the approval never produces a second, different message:
 *
 *   pending_link        accepted, and no account of theirs could be linked yet: register / verify the email they applied with
 *   pending_activation  accepted, an account is linked, and a person still has to confirm the activation
 *   activated           the profile is on: «تم تفعيل ملفك» (said ONLY after the account was really activated)
 *
 * Every other status, and an approval sent without a variant, keeps its original text.
 */
class AmbassadorStatusChangedMail extends Mailable
{
    use SerializesModels;

    public const VARIANT_PENDING_LINK = 'pending_link';
    public const VARIANT_PENDING_ACTIVATION = 'pending_activation';
    public const VARIANT_ACTIVATED = 'activated';

    public function __construct(
        public readonly string  $applicantName,
        public readonly string  $newStatus,
        public readonly ?string $reason,
        public readonly mixed   $interviewAt,
        public readonly ?string $variant = null,
        public readonly ?string $ambassadorNumber = null,
        public readonly ?string $actionUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->variant) {
            self::VARIANT_ACTIVATED => 'تم تفعيل ملفك كسفير — منصة EMC',
            self::VARIANT_PENDING_LINK, self::VARIANT_PENDING_ACTIVATION => 'تمت الموافقة على طلبك كسفير للتحول الرقمي — منصة EMC',
            default => 'تحديث حالة طلبك كسفير للتحول الرقمي — منصة EMC',
        });
    }

    public function content(): Content
    {
        $statusLabels = [
            'new'                  => 'جديد',
            'under_review'         => 'قيد المراجعة',
            'interview_scheduled'  => 'تمت جدولة مقابلة',
            'approved'             => 'تمت الموافقة',
            'rejected'             => 'مرفوض',
            'waitlisted'           => 'على قائمة الانتظار',
            'cancelled'            => 'ملغى',
        ];

        return new Content(
            view: 'emails.ambassador-status-changed',
            with: [
                'applicantName' => $this->applicantName,
                'newStatus'     => $this->newStatus,
                'statusLabel'   => $statusLabels[$this->newStatus] ?? $this->newStatus,
                'reason'        => $this->reason,
                'interviewAt'   => $this->interviewAt
                    ? (is_string($this->interviewAt) ? $this->interviewAt : $this->interviewAt->format('Y-m-d H:i'))
                    : null,
                'variant'          => $this->variant,
                'ambassadorNumber' => $this->ambassadorNumber,
                'actionUrl'        => $this->actionUrl,
            ],
        );
    }
}
