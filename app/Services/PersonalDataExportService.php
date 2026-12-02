<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «تصدير بياناتي»: a copy of the personal data we hold about the signed-in person (AVG/GDPR art. 15 and 20: access and portability),
 * in a structured, machine-readable form.
 *
 * Every table is read through an explicit column list: nothing internal (notes written by staff about the person, other people's data,
 * file paths, tokens, payment-provider secrets) can leak because a column was added later. The list of what is included is also a
 * statement in the privacy policy.
 */
final class PersonalDataExportService
{
    private const ACTIVITY_LIMIT = 1000;

    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $id = $user->id;

        $registrationIds = $this->pluck('registrations', 'id', ['user_id' => $id]);
        $orderIds = $this->pluck('orders', 'id', ['user_id' => $id]);

        return [
            'format'       => 'emc-personal-data/1',
            'generated_at' => now()->toIso8601String(),
            'note'         => 'نسخة من بياناتك الشخصية لدى EMC. السجلات المالية تُحفظ سبع سنوات وفق القانون الهولندي حتى بعد حذف الحساب.',

            'account' => $this->row('users', ['id' => $id], [
                'id', 'name', 'email', 'email_verified_at', 'role', 'phone', 'phone_country_code', 'country', 'country_code', 'city',
                'gender', 'how_did_you_hear_about_us', 'created_at', 'last_login_at', 'terms_accepted_at', 'terms_version', 'age_confirmed_at',
            ]),

            'registrations' => $this->rows('registrations', ['user_id' => $id], [
                'id', 'course_id', 'track_id', 'workshop_id', 'learning_path_id', 'full_name', 'email', 'phone', 'city', 'country', 'status', 'created_at',
            ]),

            'orders' => $this->rows('orders', ['user_id' => $id], [
                'id', 'order_number', 'type', 'course_id', 'learning_path_id', 'subtotal', 'tax_amount', 'discount_amount', 'total', 'currency',
                'status', 'payment_provider', 'coupon_code_snapshot', 'paid_at', 'created_at',
            ]),

            'invoices' => $this->rows('invoices', ['user_id' => $id], ['id', 'order_id', 'invoice_number', 'issued_at']),

            'payments' => $this->paymentRows($orderIds, $registrationIds),

            'financial_transactions' => $this->rows('financial_transactions', ['user_id' => $id], [
                'id', 'type', 'amount', 'currency', 'status', 'occurred_at',
            ]),

            'manual_payments' => $this->rows('manual_payments', ['student_id' => $id], [
                'id', 'purchasable_type', 'purchasable_id', 'expected_amount', 'paid_amount', 'currency', 'payment_method', 'status', 'payment_date', 'created_at',
            ]),

            'learning_path_enrollments' => $this->rows('learning_path_enrollments', ['user_id' => $id], ['id', 'learning_path_id', 'status', 'enrolled_at', 'completed_at']),

            'certificates' => $this->rows('certificates', ['user_id' => $id], [
                'id', 'title', 'certificate_type', 'recipient_name', 'certificate_code', 'verification_code', 'status', 'issued_at', 'expires_at',
            ]),

            'evaluations' => $this->rows('evaluations', ['user_id' => $id], ['id', 'course_id', 'workshop_id', 'rating', 'comment', 'created_at']),

            'assignment_submissions' => $this->rows('assignment_submissions', ['user_id' => $id], [
                'id', 'assignment_id', 'text_answer', 'status', 'score', 'feedback', 'submitted_at', 'reviewed_at',
            ]),

            'support_tickets' => $this->rows('support_tickets', ['user_id' => $id], [
                'id', 'ticket_number', 'type', 'subject', 'message', 'status', 'created_at', 'resolved_at',
            ]),

            'notification_preferences' => $this->rows('notification_preferences', ['user_id' => $id], ['channel', 'type', 'enabled']),

            // «بيانات نشاطك»: what the platform recorded about what this account did (most recent first)
            'activity' => $this->activity($id),
        ];
    }

    /** @param list<string> $columns */
    private function row(string $table, array $where, array $columns): ?array
    {
        $rows = $this->rows($table, $where, $columns, 1);

        return $rows[0] ?? null;
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, array $where, array $columns, ?int $limit = null): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $existing = array_values(array_filter($columns, fn (string $c) => Schema::hasColumn($table, $c)));
        $query = DB::table($table)->where($where)->select($existing)->orderBy($existing[0] ?? 'id');
        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return list<int|string> */
    private function pluck(string $table, string $column, array $where): array
    {
        return Schema::hasTable($table) ? DB::table($table)->where($where)->pluck($column)->all() : [];
    }

    /** @return list<array<string, mixed>> */
    private function paymentRows(array $orderIds, array $registrationIds): array
    {
        if (! Schema::hasTable('payments') || ($orderIds === [] && $registrationIds === [])) {
            return [];
        }

        $columns = array_values(array_filter(
            ['id', 'order_id', 'registration_id', 'amount', 'discount_amount', 'provider', 'payment_method', 'status', 'confirmed_at', 'created_at'],
            fn (string $c) => Schema::hasColumn('payments', $c),
        ));

        return DB::table('payments')
            ->where(function ($q) use ($orderIds, $registrationIds) {
                $q->whereIn('order_id', $orderIds)->orWhereIn('registration_id', $registrationIds);
            })
            ->select($columns)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return list<array<string, mixed>> */
    private function activity(int $userId): array
    {
        if (! Schema::hasTable('activity_logs')) {
            return [];
        }

        $columns = array_values(array_filter(
            ['id', 'action', 'entity_type', 'entity_id', 'ip_address', 'user_agent', 'created_at'],
            fn (string $c) => Schema::hasColumn('activity_logs', $c),
        ));

        return DB::table('activity_logs')->where('user_id', $userId)->select($columns)
            ->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get()->map(fn ($r) => (array) $r)->all();
    }
}
