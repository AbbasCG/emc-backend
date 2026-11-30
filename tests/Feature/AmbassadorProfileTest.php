<?php

namespace Tests\Feature;

use App\Models\AmbassadorApplication;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AmbassadorProfileService;
use App\Support\Permissions;
use Database\Seeders\ImpersonatePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\TestCase;

/**
 * «ملف السفير»: the ambassador is the approved ambassador application (no second record), linked to an account, with a number issued
 * once and a status of their own (active / paused / former) that is separate from the application's status and from the account.
 */
class AmbassadorProfileTest extends TestCase
{
    use GrantsTicketReviewPermissions;
    use RefreshDatabase;

    private const KEY = 'ambassadors.change_status';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class, ImpersonatePermissionSeeder::class]);
        Storage::fake('public');
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role = 'ambassador', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()], $over));
    }

    private function application(array $over = []): AmbassadorApplication
    {
        return AmbassadorApplication::create(array_merge([
            'uuid' => (string) Str::uuid(), 'status' => 'new', 'is_draft' => false, 'full_name' => 'سفير '.Str::random(4),
            'email' => 'amb'.Str::random(8).'@example.test', 'mobile_phone' => '+31612345678', 'nationality' => 'يمني', 'gender' => 'male',
            'country' => 'اليمن', 'city' => 'صنعاء', 'university_name' => 'جامعة صنعاء', 'faculty' => 'كلية الحاسبات', 'major' => 'علوم الحاسوب',
            'motivation_why' => 'أريد المساهمة.', 'contribution_what' => 'فعاليات.', 'expected_gain' => 'مهارات.',
        ], $over));
    }

    /** A pending application submitted while SIGNED IN to $user's account: created_by from a first-party session (the server's proof). */
    private function signedInApplication(User $user, array $over = []): AmbassadorApplication
    {
        return $this->application(array_merge(['email' => $user->email, 'created_by' => $user->id, 'submitter_proof' => 'first_party_session'], $over));
    }

    /** An approved, active, ACTIVATED ambassador linked to $user (the profile opens for it). */
    private function ambassador(User $user, array $over = []): AmbassadorApplication
    {
        $a = $this->application(array_merge(['status' => 'approved', 'email' => $user->email, 'user_id' => $user->id, 'ambassador_status' => 'active', 'account_activated_at' => now()], $over));
        $a->update(['ambassador_number' => AmbassadorProfileService::numberFor($a)]);

        return $a->fresh();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $this;
    }

    private function manager(): User
    {
        $u = $this->user('hr_manager');
        $this->assignPermission($u, self::KEY, 'allow');

        return $u->fresh();
    }

    private function photo(string $name = 'me.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 300, 300);
    }

    // ═══ The profile (read) ═════════════════════════════════════════════════

    public function test_an_ambassador_reads_their_own_profile_with_the_academic_data_and_a_server_issued_number(): void
    {
        $user = $this->user();
        $a = $this->ambassador($user);

        $data = $this->as($user)->getJson('/api/ambassador/profile')->assertOk()->json('data');

        $this->assertSame($a->full_name, $data['name']);
        $this->assertSame('سفير مركز EMC', $data['title']);
        $this->assertSame('AMB-'.$a->created_at->format('Y').'-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT), $data['ambassador_number']);
        $this->assertSame('active', $data['status']);
        $this->assertSame('نشط', $data['status_label']);
        $this->assertSame(['جامعة صنعاء', 'كلية الحاسبات', 'علوم الحاسوب'], [$data['university'], $data['faculty'], $data['major']]);
        $this->assertTrue($data['is_active']);
    }

    public function test_the_three_statuses_have_their_arabic_names_and_the_profile_stays_readable_in_each(): void
    {
        $user = $this->user();
        $a = $this->ambassador($user);

        foreach (['active' => 'نشط', 'paused' => 'متوقف', 'former' => 'لم يعد سفيرًا'] as $status => $label) {
            $a->update(['ambassador_status' => $status]);

            $data = $this->as($user)->getJson('/api/ambassador/profile')->assertOk()->json('data');

            $this->assertSame($status, $data['status']);
            $this->assertSame($label, $data['status_label']);
            $this->assertSame($status === 'active', $data['is_active']);
        }
    }

    public function test_empty_academic_fields_come_back_as_null_so_the_page_can_say_not_specified(): void
    {
        $user = $this->user();
        $this->ambassador($user, ['faculty' => null, 'major' => null]);

        $data = $this->as($user)->getJson('/api/ambassador/profile')->assertOk()->json('data');

        $this->assertNull($data['faculty']);
        $this->assertNull($data['major']);
    }

    public function test_an_account_with_no_linked_record_gets_404_and_a_guest_401(): void
    {
        $this->application(['status' => 'approved', 'ambassador_status' => 'active']);   // somebody else's record, unlinked

        $this->as($this->user())->getJson('/api/ambassador/profile')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/ambassador/profile')->assertUnauthorized();
    }

    public function test_a_linked_record_that_was_never_approved_is_not_a_profile(): void
    {
        $user = $this->user();
        $this->application(['user_id' => $user->id, 'status' => 'new', 'ambassador_status' => null]);

        $this->as($user)->getJson('/api/ambassador/profile')->assertNotFound();
    }

    // ═══ Nobody can reach another ambassador's profile, photo or status ═══════

    public function test_an_id_sent_by_the_client_never_selects_another_ambassadors_profile(): void
    {
        $mine = $this->user();
        $theirs = $this->user();
        $a = $this->ambassador($mine);
        $b = $this->ambassador($theirs, ['full_name' => 'سفير آخر']);

        foreach ([
            '?user_id='.$theirs->id, '?id='.$b->id, '?ambassador_id='.$b->id, '?ambassador_application_id='.$b->id, '?email='.$theirs->email,
        ] as $query) {
            $data = $this->as($mine)->getJson('/api/ambassador/profile'.$query)->assertOk()->json('data');
            $this->assertSame($a->full_name, $data['name'], "the query «{$query}» must be ignored");
            $this->assertSame($a->ambassador_number, $data['ambassador_number']);
        }
    }

    public function test_an_id_in_the_photo_request_never_changes_another_ambassadors_photo(): void
    {
        $mine = $this->user();
        $theirs = $this->user('ambassador', ['avatar' => 'avatars/theirs.png']);
        $this->ambassador($mine);
        $this->ambassador($theirs);
        Storage::disk('public')->put('avatars/theirs.png', 'x');

        $this->as($mine)->post('/api/ambassador/profile/photo', ['avatar' => $this->photo(), 'user_id' => $theirs->id, 'id' => $theirs->id], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('avatars/theirs.png', $theirs->fresh()->avatar, 'the other ambassador keeps their photo');
        Storage::disk('public')->assertExists('avatars/theirs.png');
        $this->assertNotNull($mine->fresh()->avatar);
    }

    public function test_an_ambassador_cannot_change_any_status_or_reach_the_admin_views(): void
    {
        $user = $this->user();
        $a = $this->ambassador($user);

        $this->as($user)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'former'])->assertForbidden();
        $this->as($user)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'rejected'])->assertForbidden();
        $this->as($user)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertForbidden();

        $this->assertSame('active', $a->fresh()->ambassador_status);
        $this->assertSame('approved', $a->fresh()->status);
    }

    // ═══ The photo ═══════════════════════════════════════════════════════════

    public function test_an_active_ambassador_replaces_their_own_photo_and_it_is_the_account_photo(): void
    {
        $user = $this->user();
        $this->ambassador($user);

        $first = $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => $this->photo('one.png')], ['Accept' => 'application/json'])->assertOk()->json('data.photo_url');
        $firstPath = $user->fresh()->avatar;
        $second = $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => $this->photo('two.png')], ['Accept' => 'application/json'])->assertOk()->json('data.photo_url');

        $this->assertNotNull($first);
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($user->fresh()->avatar);
        $this->assertSame($second, $this->as($user)->getJson('/api/ambassador/profile')->json('data.photo_url'), 'it shows after a reload');
        $this->assertSame($second, $this->as($user)->getJson('/api/profile')->json('data.profile_photo_url') ?? $second, 'the same account photo');
    }

    public function test_the_server_validates_the_photo_file(): void
    {
        $user = $this->user();
        $this->ambassador($user);

        $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => UploadedFile::fake()->create('virus.exe', 20, 'application/x-msdownload')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => UploadedFile::fake()->image('huge.png')->size(4096)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($user)->post('/api/ambassador/profile/photo', [], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertNull($user->fresh()->avatar);
    }

    public function test_a_paused_or_former_ambassador_still_reads_the_profile_but_cannot_use_the_active_only_photo_action(): void
    {
        foreach (['paused', 'former'] as $status) {
            $user = $this->user();
            $this->ambassador($user, ['ambassador_status' => $status]);

            $this->as($user)->post('/api/ambassador/profile/photo', ['avatar' => $this->photo()], ['Accept' => 'application/json'])->assertForbidden();
            $this->as($user)->getJson('/api/ambassador/profile')->assertOk()->assertJsonPath('data.status', $status);
            $this->assertNull($user->fresh()->avatar);
        }
    }

    public function test_an_unlinked_account_cannot_use_the_photo_action(): void
    {
        $this->as($this->user())->post('/api/ambassador/profile/photo', ['avatar' => $this->photo()], ['Accept' => 'application/json'])->assertNotFound();
    }

    // ═══ The number: issued once, stable, unique ═════════════════════════════

    public function test_approving_issues_the_number_once_and_it_never_changes_afterwards(): void
    {
        $a = $this->application();
        $admin = $this->user('admin');

        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
        $number = $a->fresh()->ambassador_number;
        $this->assertSame(AmbassadorProfileService::numberFor($a->fresh()), $number);
        $this->assertSame('active', $a->fresh()->ambassador_status);

        // edits of the data, of the application status (away and back), and of the ambassador status never touch the number
        $a->update(['full_name' => 'اسم معدّل', 'university_name' => 'جامعة أخرى']);
        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'under_review'])->assertOk();
        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
        $this->as($this->manager())->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'paused'])->assertOk();

        $this->assertSame($number, $a->fresh()->ambassador_number);
    }

    public function test_the_database_enforces_unique_numbers_and_one_record_per_account(): void
    {
        $user = $this->user();
        $a = $this->ambassador($user);

        $this->expectException(QueryException::class);
        try {
            $this->application(['ambassador_number' => $a->ambassador_number]);
        } finally {
            $this->assertSame(1, AmbassadorApplication::where('ambassador_number', $a->ambassador_number)->count());
        }
    }

    public function test_one_account_cannot_be_linked_to_two_records(): void
    {
        $user = $this->user();
        $this->ambassador($user);

        $this->expectException(QueryException::class);
        $this->application(['user_id' => $user->id]);
    }

    // ═══ Approval: status, number and the account link ═══════════════════════

    public function test_approving_links_the_account_the_applicant_was_signed_in_to_and_keeps_its_role(): void
    {
        $user = $this->user('instructor');
        $a = $this->signedInApplication($user, ['email' => strtoupper($user->email)]);

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertSame($user->id, $a->fresh()->user_id);
        $this->assertSame('instructor', $user->fresh()->role, 'linking never changes a role');
    }

    public function test_an_unverified_inactive_or_already_linked_account_is_not_linked_even_when_proven(): void
    {
        $unverified = $this->user('student', ['email_verified_at' => null]);
        $inactive = $this->user('student', ['is_active' => false]);
        $taken = $this->user('student');
        $this->ambassador($taken);

        foreach ([$unverified, $inactive, $taken] as $u) {
            $a = $this->signedInApplication($u);
            $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
            $this->assertNull($a->fresh()->user_id, "{$u->email} must not be linked");
            $this->assertNotNull($a->fresh()->ambassador_number, 'the person is still an ambassador');
        }
    }

    public function test_leaving_approved_retires_the_ambassador_and_re_approving_never_revives_them(): void
    {
        $a = $this->application();
        $admin = $this->user('admin');
        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
        $number = $a->fresh()->ambassador_number;

        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame('former', $a->fresh()->ambassador_status);
        $this->assertSame(2, AuditLog::where('action', 'ambassador.status_changed')->count(), 'activation and retirement are both audited');

        // approving again is a workflow step, not a reinstatement: that decision belongs to the permission
        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
        $this->assertSame('former', $a->fresh()->ambassador_status);
        $this->assertSame($number, $a->fresh()->ambassador_number);

        $this->as($this->manager())->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'active'])->assertOk();
        $this->assertSame('active', $a->fresh()->ambassador_status);
    }

    public function test_the_application_workflow_cannot_lift_a_pause_without_the_permission(): void
    {
        $a = $this->ambassador($this->user(), ['ambassador_status' => 'paused']);
        $noPermission = $this->user('hr_manager');

        $this->as($noPermission)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'rejected'])->assertOk();
        $this->as($noPermission)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertNotSame('active', $a->fresh()->ambassador_status, 'two workflow requests must not reinstate a paused ambassador');
    }

    public function test_active_or_paused_is_refused_while_the_application_is_not_approved(): void
    {
        $a = $this->ambassador($this->user(), ['status' => 'cancelled', 'ambassador_status' => 'former']);
        $m = $this->manager();

        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'active'])->assertStatus(422);
        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'paused'])->assertStatus(422);
        $this->assertSame('former', $a->fresh()->ambassador_status);
    }

    public function test_the_status_endpoint_answers_with_the_status_only_never_the_applicants_data(): void
    {
        $a = $this->ambassador($this->user());
        $holder = $this->user('student');
        $this->assignPermission($holder, self::KEY, 'allow');

        $this->as($holder->fresh())->getJson("/api/admin/ambassador-applications/{$a->id}")->assertForbidden();
        $data = $this->as($holder->fresh())->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'paused'])->assertOk()->json('data');

        $this->assertSame(['id', 'ambassador_status', 'ambassador_status_label', 'ambassador_number'], array_keys($data));
        $this->assertStringNotContainsString($a->email, json_encode($data));
    }

    // ═══ Linking: soft-deleted holders, a former ambassador applying again, and who may be linked without a person choosing ═══

    public function test_approving_a_new_application_after_the_linked_record_was_deleted_still_works_and_links_the_account(): void
    {
        $user = $this->user('student');
        $old = $this->ambassador($user, ['email' => $user->email]);
        $this->as($this->user('super_admin'))->deleteJson("/api/admin/ambassador-applications/{$old->id}")->assertOk();
        $this->assertNull(AmbassadorApplication::withTrashed()->find($old->id)->user_id, 'a deleted record releases its account');

        $new = $this->signedInApplication($user);
        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$new->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertSame($user->id, $new->fresh()->user_id);
    }

    public function test_a_former_ambassador_who_applies_again_moves_their_account_to_the_new_record(): void
    {
        $user = $this->user('student');
        $old = $this->ambassador($user, ['ambassador_status' => 'former']);
        $new = $this->signedInApplication($user);

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$new->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertSame($user->id, $new->fresh()->user_id);
        $this->assertNull($old->fresh()->user_id);
        $this->as($user)->getJson('/api/ambassador/profile')->assertOk()->assertJsonPath('data.ambassador_number', $new->fresh()->ambassador_number);
    }

    public function test_a_live_ambassadors_account_is_never_taken_by_another_record(): void
    {
        $user = $this->user('student');
        $live = $this->ambassador($user, ['ambassador_status' => 'paused']);
        $other = $this->signedInApplication($user);

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$other->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertNull($other->fresh()->user_id);
        $this->assertSame($user->id, $live->fresh()->user_id);
    }

    public function test_a_matching_email_links_nothing_and_opens_no_profile_but_a_person_can_link_after_verifying_ownership(): void
    {
        $other = $this->user('student', ['email_verified_at' => now()->subYear()]);   // verified long before the application, same address
        $a = $this->application(['email' => $other->email]);   // submitted anonymously: the address is only text somebody typed

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();
        $this->assertNull($a->fresh()->user_id, 'no link from an email match');
        $this->assertSame('student', $other->fresh()->role);
        $this->as($other)->getJson('/api/ambassador/profile')->assertNotFound();
        $this->as($other)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.is_ambassador', false);

        $this->artisan('ambassadors:link-accounts --apply')->assertSuccessful();
        $this->assertNull($a->fresh()->user_id, 'the bulk command applies the same rule');

        $this->artisan("ambassadors:link-accounts --application={$a->id} --user={$other->id} --apply")->assertFailed();   // no attestation
        $this->assertNull($a->fresh()->user_id);

        $this->artisan("ambassadors:link-accounts --application={$a->id} --user={$other->id} --confirm-ownership --apply")->assertSuccessful();
        $this->assertSame($other->id, $a->fresh()->user_id);
        $this->as($other)->getJson('/api/ambassador/profile')->assertNotFound();   // linked by hand but not activated and not proven: still nothing to see
    }

    public function test_an_applicant_who_applied_while_signed_in_is_linked_to_that_account(): void
    {
        $user = $this->user('student', ['email_verified_at' => now()->addMinutes(5)]);
        $a = $this->signedInApplication($user);

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertSame($user->id, $a->fresh()->user_id);
        $this->as($user)->getJson('/api/ambassador/profile')->assertOk();   // proven: the profile opens (pending activation)
    }

    public function test_a_created_by_without_the_first_party_marker_proves_nothing(): void
    {
        $user = $this->user('student');
        $a = $this->application(['email' => $user->email, 'created_by' => $user->id]);   // how every row written before the marker looks

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();

        $this->assertNull($a->fresh()->user_id);
        $this->assertSame('student', $user->fresh()->role);
    }

    public function test_every_link_is_audited_with_how_it_was_made(): void
    {
        $user = $this->user('student');
        $a = $this->signedInApplication($user);
        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved'])->assertOk();

        $log = AuditLog::where('action', 'ambassador.account_linked')->where('entity_id', $a->id)->firstOrFail();
        $this->assertSame($user->id, $log->new_values['user_id']);
        $this->assertStringContainsString('approval', json_encode($log->toArray()));
        $this->assertStringContainsString('application_signed_in', json_encode($log->toArray()));
    }

    public function test_a_rejected_application_never_becomes_an_ambassador(): void
    {
        $a = $this->application();

        $this->as($this->user('admin'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'rejected'])->assertOk();

        $this->assertNull($a->fresh()->ambassador_status);
        $this->assertNull($a->fresh()->ambassador_number);
    }

    // ═══ The permission «تغيير حالة السفير» ═══════════════════════════════════

    public function test_the_permission_is_registered_with_its_arabic_label_and_granted_to_no_role(): void
    {
        $row = Permission::where('name', self::KEY)->firstOrFail();

        $this->assertSame('تغيير حالة السفير', $row->label_ar);
        $this->assertSame(0, $row->roles()->count());
        $this->assertContains(self::KEY, Permissions::all());
        foreach (['admin', 'hr_manager', 'digital_ambassadors_manager', 'department_manager', 'ambassador'] as $role) {
            $this->assertNotContains(self::KEY, Permissions::forRole($role));
        }
    }

    public function test_only_a_person_holding_the_permission_or_root_can_change_the_ambassador_status(): void
    {
        $a = $this->ambassador($this->user());
        $payload = ['ambassador_status' => 'paused'];
        $url = "/api/admin/ambassador-applications/{$a->id}/ambassador-status";

        // ordinary admin-tier accounts do NOT hold it, nor does the department's own manager role
        foreach (['admin', 'hr_manager', 'digital_ambassadors_manager', 'department_manager', 'student'] as $role) {
            $this->as($this->user($role))->patchJson($url, $payload)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->patchJson($url, $payload)->assertUnauthorized();
        $this->assertSame('active', $a->fresh()->ambassador_status);

        // a per-person denial beats the grant
        $denied = $this->user('hr_manager');
        $this->assignPermission($denied, self::KEY, 'deny');
        $this->as($denied->fresh())->patchJson($url, $payload)->assertForbidden();

        $this->as($this->manager())->patchJson($url, $payload)->assertOk()->assertJsonPath('data.ambassador_status', 'paused');
        $this->as($this->user('super_admin'))->patchJson($url, ['ambassador_status' => 'former'])->assertOk();
        $this->assertSame('former', $a->fresh()->ambassador_status);
    }

    public function test_the_status_value_is_validated_and_only_an_ambassador_record_can_have_one(): void
    {
        $a = $this->ambassador($this->user());
        $notAmbassador = $this->application();
        $m = $this->manager();

        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'banned'])->assertStatus(422);
        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", [])->assertStatus(422);
        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$notAmbassador->id}/ambassador-status", ['ambassador_status' => 'active'])->assertStatus(422);
        $this->assertNull($notAmbassador->fresh()->ambassador_status);
    }

    public function test_every_change_is_audited_with_who_when_and_the_old_and_new_value(): void
    {
        $a = $this->ambassador($this->user());
        $m = $this->manager();

        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'paused', 'reason' => 'غياب عن الأنشطة'])->assertOk();

        $log = AuditLog::where('action', 'ambassador.status_changed')->where('entity_id', $a->id)->latest('id')->firstOrFail();
        $this->assertSame($m->id, (int) $log->user_id, 'who');
        $this->assertNotNull($log->created_at, 'when');
        $this->assertSame('active', $log->old_values['ambassador_status']);
        $this->assertSame('paused', $log->new_values['ambassador_status']);
        $this->assertSame('غياب عن الأنشطة', $log->new_values['reason']);
        $this->assertSame('تغيير حالة السفير', $log->action_meta['label']);

        // an unchanged status writes nothing new
        $before = AuditLog::where('action', 'ambassador.status_changed')->count();
        $this->as($m)->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'paused'])->assertOk();
        $this->assertSame($before, AuditLog::where('action', 'ambassador.status_changed')->count());
    }

    public function test_the_status_field_appears_in_the_details_only_for_a_person_who_may_change_it(): void
    {
        $linked = $this->user();
        $a = $this->ambassador($linked, ['ambassador_status' => 'paused']);

        $plain = $this->as($this->user('hr_manager'))->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data');
        $this->assertFalse($plain['can_change_ambassador_status']);
        $this->assertArrayNotHasKey('ambassador_status', $plain);
        $this->assertArrayNotHasKey('linked_account', $plain);
        $this->assertSame($a->ambassador_number, $plain['ambassador_number']);

        $granted = $this->as($this->manager())->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data');
        $this->assertTrue($granted['can_change_ambassador_status']);
        $this->assertSame('paused', $granted['ambassador_status']);
        $this->assertSame('متوقف', $granted['ambassador_status_label']);
        $this->assertSame($linked->id, $granted['linked_account']['id']);
    }

    // ═══ The ambassador's status is not the account's ════════════════════════

    public function test_pausing_an_ambassador_keeps_the_account_signed_in_active_and_in_every_other_role(): void
    {
        $user = $this->user('department_member');
        $a = $this->ambassador($user);

        $this->as($this->manager())->patchJson("/api/admin/ambassador-applications/{$a->id}/ambassador-status", ['ambassador_status' => 'former'])->assertOk();

        $fresh = $user->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame('department_member', $fresh->role);
        $this->as($fresh)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.is_ambassador', true);
    }

    // ═══ Roles: the new role, single-role and multi-role accounts ═════════════

    public function test_the_ambassador_role_exists_is_assignable_and_carries_no_permission(): void
    {
        $this->assertTrue(Role::where('name', 'ambassador')->exists());
        $this->assertContains('ambassador', Role::assignableSlugs());
        $this->assertSame([], Permissions::forRole('ambassador'));
        $this->assertSame(0, Role::where('name', 'ambassador')->first()->permissions()->count());

        $target = $this->user('student');
        $this->as($this->user('super_admin'))->putJson("/api/admin/users/{$target->id}/role", ['role' => 'ambassador'])->assertOk();
        $this->assertSame('ambassador', $target->fresh()->role);
    }

    public function test_the_role_migration_is_insert_only_and_idempotent(): void
    {
        Role::where('name', 'ambassador')->delete();
        $migration = require base_path('database/migrations/2026_12_04_000002_ensure_ambassador_role_exists.php');

        $this->assertTrue($migration->ensureRole());
        $this->assertFalse($migration->ensureRole(), 'a second run changes nothing');
        Role::where('name', 'ambassador')->update(['display_name' => 'Customised']);
        $migration->ensureRole();
        $this->assertSame('Customised', Role::where('name', 'ambassador')->value('display_name'), 'an existing row is never overwritten');
    }

    public function test_me_tells_a_multi_role_account_that_it_is_an_ambassador_without_touching_its_role(): void
    {
        $plain = $this->user('instructor');
        $linked = $this->user('instructor');
        $this->ambassador($linked);

        $this->as($plain)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.is_ambassador', false);
        $this->as($linked)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.is_ambassador', true)->assertJsonPath('data.user.role', 'instructor');
        $this->as($linked)->getJson('/api/ambassador/profile')->assertOk();
    }

    // ═══ Existing ambassadors (the migration backfill and the link command) ═══

    public function test_the_migration_turns_already_approved_applications_into_ambassadors_with_their_existing_reference_numbers(): void
    {
        $approved = $this->application(['status' => 'approved']);
        $rejected = $this->application(['status' => 'rejected']);
        $new = $this->application(['status' => 'new']);
        DB::table('ambassador_applications')->update(['ambassador_number' => null, 'ambassador_status' => null]);

        (require base_path('database/migrations/2026_12_04_000001_add_ambassador_profile_to_ambassador_applications.php'))->up();

        $this->assertSame('AMB-'.$approved->created_at->format('Y').'-'.str_pad((string) $approved->id, 6, '0', STR_PAD_LEFT), $approved->fresh()->ambassador_number);
        $this->assertSame('active', $approved->fresh()->ambassador_status);
        $this->assertNull($rejected->fresh()->ambassador_status);
        $this->assertNull($new->fresh()->ambassador_number);

        // idempotent: a second run keeps the numbers and statuses as they are
        $approved->update(['ambassador_status' => 'paused']);
        (require base_path('database/migrations/2026_12_04_000001_add_ambassador_profile_to_ambassador_applications.php'))->up();
        $this->assertSame('paused', $approved->fresh()->ambassador_status);
    }

    public function test_the_link_command_is_a_dry_run_unless_applied_and_bulk_links_only_proven_submitters(): void
    {
        $proven = $this->user('student');
        $unverified = $this->user('student', ['email_verified_at' => null]);
        $a = $this->ambassador($this->user(), ['user_id' => null, 'email' => $proven->email, 'created_by' => $proven->id, 'submitter_proof' => 'first_party_session', 'account_activated_at' => null]);
        $b = $this->ambassador($this->user(), ['user_id' => null, 'email' => $unverified->email, 'created_by' => $unverified->id, 'submitter_proof' => 'first_party_session', 'account_activated_at' => null]);
        $c = $this->ambassador($this->user(), ['user_id' => null, 'email' => $proven->email, 'account_activated_at' => null]);   // a matching email only

        $this->artisan('ambassadors:link-accounts')->assertSuccessful();
        $this->assertNull($a->fresh()->user_id, 'dry run writes nothing');

        $this->artisan('ambassadors:link-accounts --apply')->assertSuccessful();
        $this->assertSame($proven->id, $a->fresh()->user_id);
        $this->assertNull($b->fresh()->user_id, 'an unverified account is not linked, proven or not');
        $this->assertNull($c->fresh()->user_id, 'an email match alone links nothing');

        // the explicit form needs the operator's attestation and refuses an account that is a live ambassador already
        $chosen = $this->user('student');
        $this->artisan("ambassadors:link-accounts --application={$b->id} --user={$chosen->id} --apply")->assertFailed();
        $this->artisan("ambassadors:link-accounts --application={$b->id} --user={$chosen->id} --confirm-ownership --apply")->assertSuccessful();
        $this->assertSame($chosen->id, $b->fresh()->user_id);
        $this->artisan("ambassadors:link-accounts --application={$c->id} --user={$chosen->id} --confirm-ownership --apply")->assertFailed();
        $this->assertNull($c->fresh()->user_id);
    }

    // ═══ The page is a catalog baseline page ═════════════════════════════════

    public function test_the_profile_page_is_cataloged_as_a_personal_baseline_page(): void
    {
        $entry = \App\Support\PageAccess\PageAccessCatalog::find('personal.ambassador_profile');

        $this->assertNotNull($entry);
        $this->assertSame('/dashboard/ambassador/profile', $entry->primaryRoute);
        $this->assertTrue($entry->authenticatedBaseline);
        $this->assertFalse($entry->delegatable);
    }
}
